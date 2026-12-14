<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit;

use App\Import\Service\ProductCodeReservation;
use PHPUnit\Framework\TestCase;

final class ProductCodeReservationTest extends TestCase
{
    public function testGeneratorReturningTheSameCodeTwiceYieldsTwoDistinctCodes(): void
    {
        $queue = ['PRD-AAAA0001', 'PRD-AAAA0001', 'PRD-AAAA0002'];
        $reservation = new ProductCodeReservation();
        $generate = static function () use (&$queue): string {
            return array_shift($queue) ?? 'PRD-FALLBACK';
        };

        self::assertSame('PRD-AAAA0001', $reservation->allocate($generate));
        self::assertSame('PRD-AAAA0002', $reservation->allocate($generate), 'Le doublon est écarté.');
    }

    public function testGeneratedCodeEqualToAFileCodeIsSkippedIgnoringCase(): void
    {
        $queue = ['prd-1234abcd', 'PRD-FFFF0000'];
        $reservation = new ProductCodeReservation(['PRD-1234ABCD']);

        $code = $reservation->allocate(static function () use (&$queue): string {
            return array_shift($queue) ?? 'PRD-FALLBACK';
        });

        self::assertSame('PRD-FFFF0000', $code);
    }

    public function testKeyIgnoresCaseAndAccents(): void
    {
        self::assertSame(ProductCodeReservation::key('Café'), ProductCodeReservation::key('CAFE'));
        self::assertSame('cafe', ProductCodeReservation::key("Cafe\u{0301}"));
    }

    public function testAGeneratorThatNeverFindsAFreeCodeGivesUp(): void
    {
        $reservation = new ProductCodeReservation(['X']);

        $this->expectException(\RuntimeException::class);
        $reservation->allocate(static fn (): string => 'x');
    }
}
