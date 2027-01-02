<?php

declare(strict_types=1);

/*
 * This file is part of the zenstruck/foundry package.
 *
 * (c) Kevin Bond <kevinbond@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Zenstruck\Foundry\Tests\Integration\Faker;

use PHPUnit\Framework\Attributes\RequiresPhpunit;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

use function Zenstruck\Foundry\faker;

/**
 * @requires PHPUnit >=11.0.0
 */
#[RequiresPhpunit('>=11.0.0')]
final class FakerUniqueKernelTest extends KernelTestCase
{
    use Factories, ResetDatabase;

    #[Test]
    public function unique_does_not_return_the_same_value_after_the_kernel_is_rebooted(): void
    {
        self::assertSame('foo', faker()->unique()->randomElement(['foo']));

        self::bootKernel();

        $this->expectException(\OverflowException::class);

        faker()->unique()->randomElement(['foo']);
    }
}
