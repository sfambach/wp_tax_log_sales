<?php declare(strict_types=1);

namespace TaxmodSales\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodSales\Core\Stage;

final class StageOverdueTest extends TestCase
{
    public function testCountsSalesNotHandedOverAndNotDelivered(): void
    {
        $late = Stage::overdue([
            1 => [Stage::SOLD, '2026-12-20'],
            2 => [Stage::PACK, '2026-12-22'],
            3 => [Stage::TRANSIT, '2026-12-01'],
            4 => [Stage::HANDOVER, '2026-12-15'],
            5 => [Stage::LABEL, 'unknown'],
        ], '2026-12-24');

        // A sale stored as «Übergeben» (before 28.12.2026) stands in «Packen»: its parcel is not with the carrier yet.
        self::assertSame(['handover' => 2, 'delivery' => 1], $late);
    }

    public function testTakesTheDeadlinesGiven(): void
    {
        $late = Stage::overdue([1 => [Stage::SOLD, '2026-12-22'], 2 => [Stage::TRANSIT, '2026-12-16']], '2026-12-24', 1, 7);

        self::assertSame(['handover' => 1, 'delivery' => 1], $late);
    }

    public function testNamesTheLateSalesTheTileCounts(): void
    {
        $ids = Stage::lateIds([
            7 => [Stage::SOLD, '2026-12-20'],
            8 => [Stage::PROVIDE, '2026-12-23'],
            9 => [Stage::TRANSIT, '2026-12-01'],
        ], '2026-12-24');

        self::assertSame([7, 9], $ids);
    }
}
