<?php declare(strict_types=1);

namespace TaxmodSales\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodSales\Core\Profit;

final class ProfitTest extends TestCase
{
    public function testTotalLessFeesPostageAndPurchase(): void
    {
        $profit = Profit::of(['sale_total' => 24.90, 'sale_fees' => 3.10, 'sale_postage' => 4.95],
            [['count' => 2.0, 'price' => 10.0, 'cost' => 2.5]]);

        self::assertSame([], $profit->missing);
        self::assertSame(11.85, $profit->amount());
    }

    public function testWithoutTotalItemPricesAndShippingIn(): void
    {
        $profit = Profit::of(['sale_shipping_in' => 2.90, 'sale_fees' => 1.0, 'sale_refund' => 0.5],
            [['count' => 1.0, 'price' => 4.90, 'cost' => 1.0], ['count' => 3.0, 'price' => 1.0, 'cost' => 0.1]]);

        self::assertSame(8.0, $profit->amount());
    }

    public function testMissingFeesAndCostAreNamed(): void
    {
        $profit = Profit::of(['sale_total' => 10.0], [['count' => 1.0, 'price' => null, 'cost' => null]]);

        self::assertSame([Profit::FEES, Profit::COST], $profit->missing);
        self::assertSame(10.0, $profit->amount());
    }

    public function testNoRevenueNoNumber(): void
    {
        $profit = Profit::of([], [['count' => 1.0, 'price' => null, 'cost' => 1.0]]);

        self::assertNull($profit->amount());
        self::assertContains(Profit::REVENUE, $profit->missing);
    }

    public function testPackagingCountsAtItsPrice(): void
    {
        $profit = Profit::of(['sale_total' => 10.0, 'sale_fees' => 1.0], [['count' => 1.0, 'price' => null, 'cost' => 2.0]],
            [['count' => 2.0, 'cost' => 0.25]]);

        self::assertSame([], $profit->missing);
        self::assertSame(6.5, $profit->amount());
    }

    public function testNoPackagingIsNamedOnlyWhenModelled(): void
    {
        $items = [['count' => 1.0, 'price' => null, 'cost' => 2.0]];

        self::assertSame([Profit::PACKING], Profit::of(['sale_total' => 10.0, 'sale_fees' => 1.0], $items, [])->missing);
        self::assertSame([Profit::PACKING], Profit::of(['sale_total' => 10.0, 'sale_fees' => 1.0], $items, [['count' => 1.0, 'cost' => null]])->missing);
        self::assertSame([], Profit::of(['sale_total' => 10.0, 'sale_fees' => 1.0], $items)->missing);
    }
}
