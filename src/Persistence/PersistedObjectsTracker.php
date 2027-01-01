<?php

/*
 * This file is part of the zenstruck/foundry package.
 *
 * (c) Kevin Bond <kevinbond@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Zenstruck\Foundry\Persistence;

use Zenstruck\Foundry\Configuration;
use Zenstruck\Foundry\Object\PropertyLocator;
use Zenstruck\Foundry\Persistence\Event\AfterPersist;

/**
 * @internal
 */
final class PersistedObjectsTracker
{
    /**
     * This buffer of objects needs to be static to be kept between two kernel.reset events.
     *
     * @var \WeakMap<object, array<string, mixed>> keys: objects, values: value ids
     */
    private static \WeakMap $trackedObjects;

    public function __construct()
    {
        self::$trackedObjects ??= new \WeakMap();
    }

    public function refresh(): void
    {
        self::resetObjectsAsLazyGhosts();
    }

    /**
     * @param AfterPersist<object> $event
     */
    public function afterPersistHook(AfterPersist $event): void
    {
        if ($event->factory instanceof PersistentProxyObjectFactory || !$event->factory->isAutorefreshEnabled()) {
            return;
        }

        $this->add($event->object);
    }

    public function add(object ...$objects): void
    {
        foreach ($objects as $object) {
            // ie: in-memory objects in a kernel without their persistence strategy
            if (!Configuration::instance()->persistence()->hasPersistenceFor($object)) {
                continue;
            }

            // a flush could occur once the object is reset as an uninitialized lazy ghost:
            // its object manager must not compute a changeset from it
            Configuration::instance()->persistence()->registerPreFlushGhostInitializer($object::class);

            if (self::$trackedObjects->offsetExists($object) && self::$trackedObjects[$object]) {
                self::resetObjectAsLazyGhost($object, self::$trackedObjects[$object]);

                continue;
            }

            self::$trackedObjects[$object] = Configuration::instance()->persistence()->getIdentifierValues($object);
        }
    }

    public static function reset(): void
    {
        self::$trackedObjects = new \WeakMap();
    }

    public static function countObjects(): int
    {
        return \count(self::$trackedObjects);
    }

    /**
     * @return list<object>
     */
    public static function trackedObjects(): array
    {
        self::$trackedObjects ??= new \WeakMap();

        // a snapshot is mandatory: initializing a ghost mutates the WeakMap being iterated
        $objects = [];
        foreach (self::$trackedObjects as $object => $id) {
            if (!$id) {
                continue;
            }

            $objects[] = $object;
        }

        return $objects;
    }

    private static function resetObjectsAsLazyGhosts(): void
    {
        if (!Configuration::isBooted()) {
            return;
        }

        foreach (self::$trackedObjects as $object => $id) {
            if (!$id) {
                continue;
            }

            self::resetObjectAsLazyGhost($object, $id);
        }
    }

    /**
     * @param array<string, mixed> $id
     */
    private static function resetObjectAsLazyGhost(object $object, array $id): void
    {
        $reflector = new \ReflectionClass($object);

        if ($reflector->isUninitializedLazyObject($object)) {
            return;
        }

        // resetAsLazyGhost() destroys the object's state: capture it so it can be
        // restored if the database row no longer exists when the ghost initializes
        $snapshot = (array) $object;
        $identifiers = self::identifiers($object, \array_keys($id));
        $reflector->resetAsLazyGhost($object, static function($object) use ($snapshot, $id, $identifiers) {
            // prevent some weird recursion in some edge cases, caused by kernel.reset
            unset(self::$trackedObjects[$object]);

            // autorefresh() considers that an object without identifier no longer exists
            foreach ($identifiers as [$property]) {
                \Closure::bind(static function() use ($object, $property) { unset($object->{$property->name}); }, null, $property->class)();
            }

            Configuration::instance()->persistence()->autorefresh($object, $id, $snapshot);

            self::$trackedObjects[$object] = $id;
        });

        // Doctrine reads the identifier without initializing the object: without it, the object looks like a new one
        foreach ($identifiers as [$property, $value]) {
            $property->setRawValueWithoutLazyInitialization($object, $value);
        }
    }

    /**
     * @param list<string> $fields
     *
     * @return list<array{\ReflectionProperty, mixed}>
     */
    private static function identifiers(object $object, array $fields): array
    {
        $identifiers = [];

        foreach ($fields as $field) {
            $property = PropertyLocator::find($object, $field);

            // a readonly identifier is left out: once it is set, Doctrine fails to refresh the object
            // @see https://github.com/doctrine/orm/issues/9505
            if (!$property || $property->isReadOnly() || $property->hasHooks() || !$property->isInitialized($object)) {
                continue;
            }

            $identifiers[] = [$property, $property->getValue($object)];
        }

        return $identifiers;
    }
}
