<?php declare(strict_types=1);

namespace TaxmodSales\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodSales\Core\BookingPlan;
use TaxmodSales\Core\Sale;
use TaxmodSales\Core\Sales;
use TaxmodSales\Core\SalesError;

final class SalesTest extends TestCase
{
    private const S = ['nodes' => ['sale' => 1, 'sold_item' => 2, 'material' => 3],
        'fields' => ['label' => 10, 'sale_number' => 11, 'sale_platform' => 12, 'sale_buyer' => 13, 'sale_date' => 14, 'sale_items' => 15,
            'item_count' => 16, 'item_material' => 17, 'item_lot' => 18]];

    /** @return list<Sale> */
    private static function sales(): array
    {
        return Sales::of(static fn (string $role): int => self::S['fields'][$role] ?? throw SalesError::fromModel('no role ' . $role), [
            100 => [11 => ['02-1'], 12 => ['Ebay'], 13 => ['ph'], 14 => ['2025-09-24 00:00:00'], 15 => ['200']],
            101 => [11 => ['02-2'], 12 => ['eBay'], 13 => ['gu'], 14 => ['2026-10-22 00:00:00'], 15 => ['201', '202']],
        ], [
            200 => [10 => ['greaseweazle 4.1, USB Floppy Disk Controller, Auf...'], 16 => ['1']],
            201 => [10 => ['greaseweazle 4.1, USB Floppy Disk Controller, Auf…'], 16 => ['2'], 17 => ['500']],
            202 => [10 => ['Joystick Tester'], 16 => ['1'], 17 => ['501'], 18 => ['900']],
        ]);
    }

    public function testASaleWaitsForMaterialThenForItsBooking(): void
    {
        [$newest, $oldest] = self::sales();

        self::assertSame(101, $newest->id);
        self::assertSame(Sale::TO_BOOK, $newest->state());
        self::assertSame(Sale::TO_ASSIGN, $oldest->state());
        self::assertSame('2025-09-24', $oldest->day());
        self::assertSame([Sale::TO_ASSIGN => 1, Sale::TO_BOOK => 1, Sale::BOOKED => 0], Sales::counts(self::sales()));
    }

    public function testTheSameArticleIsFoundDespiteACutTitle(): void
    {
        $sales = self::sales();

        self::assertSame([], Sales::sameArticle($sales, $sales[1]->items[0]), 'the other one has a material already');
        self::assertSame([200], Sales::sameArticle($sales, $sales[0]->items[0]));
    }

    public function testTheBulkAssignTakesTheItemsWithoutMaterialOfTheTickedSales(): void
    {
        $sales = self::sales();

        self::assertSame([200], Sales::unassignedOf($sales, [100, 101]), 'items with a material stay out');
        self::assertSame([], Sales::unassignedOf($sales, [101]));
        self::assertSame([], Sales::unassignedOf($sales, []));
    }

    public function testTheBulkUnassignTakesOnlyAssignedItemsNotBooked(): void
    {
        $sales = self::sales();

        self::assertSame([201], Sales::assignedOf($sales, [100, 101]), 'the booked item keeps its material');
        self::assertSame([], Sales::assignedOf($sales, [100]));
        self::assertSame([], Sales::assignedOf($sales, []));
    }

    public function testTheBulkAssignRefusesASaleWithTwoArticlesWithoutMaterial(): void
    {
        $sales = Sales::of(static fn (string $role): int => self::S['fields'][$role], [
            100 => [11 => ['02-1'], 15 => ['200', '201', '202']],
        ], [
            200 => [10 => ['8-Bit Isa Reiser Karte'], 16 => ['1']],
            201 => [10 => ['8-Bit Isa Reiser Karte …'], 16 => ['1']],
            202 => [10 => ['16-Bit Isa Reiser Karte'], 16 => ['1']],
        ]);

        $this->expectException(SalesError::class);
        Sales::unassignedOf($sales, [100]);
    }

    public function testTheSameArticleTwiceInOneSaleTakesOneMaterial(): void
    {
        $sales = Sales::of(static fn (string $role): int => self::S['fields'][$role], [
            100 => [11 => ['02-1'], 15 => ['200', '201']],
        ], [
            200 => [10 => ['8-Bit Isa Reiser Karte'], 16 => ['1']],
            201 => [10 => ['8-Bit Isa Reiser Karte …'], 16 => ['1']],
        ]);

        self::assertSame([200, 201], Sales::unassignedOf($sales, [100]));
    }

    public function testEachItemLeavesTheOldestLotThatHoldsItOrIsRecordedFirst(): void
    {
        $sale = self::sales()[0];

        self::assertSame([['item' => 201, 'material' => 500, 'count' => 2.0, 'lot' => 41]],
            BookingPlan::of($sale, [500 => [['lot' => 40, 'rest' => 1.0], ['lot' => 41, 'rest' => 5.0]]]), 'the booked item stays out');
        self::assertSame([['item' => 201, 'material' => 500, 'count' => 2.0, 'lot' => null]], BookingPlan::of($sale, []), 'no stock: record it first');
    }

    public function testFromTheDayStefanSaidASaleWithoutStockIsRefusedOlderOnesAreRecorded(): void
    {
        $sale = self::sales()[0];
        $plan = BookingPlan::of($sale, [500 => [['lot' => 40, 'rest' => 1.0]]]);

        BookingPlan::requireStock($sale, $plan, '2999-01-01');
        self::assertNull($plan[1]['lot'], 'an older sale still records what is missing');

        try {
            BookingPlan::requireStock($sale, $plan, '2000-01-01');
            self::fail('a sale from that day on without stock is refused');
        } catch (\TaxmodSales\Core\SalesError $error) {
            self::assertSame('no_stock_to_sell', $error->reason);
        }

        BookingPlan::requireStock($sale, BookingPlan::of($sale, [500 => [['lot' => 41, 'rest' => 5.0]]]), '2000-01-01');
        self::addToAssertionCount(1);
    }

    public function testPiecesNoLotHoldsAloneLeaveSeveralLotsAndOnlyTheRestIsRecorded(): void
    {
        $sale = self::sales()[0];

        self::assertSame([
            ['item' => 201, 'material' => 500, 'count' => 1.0, 'lot' => 40],
            ['item' => 201, 'material' => 500, 'count' => 1.0, 'lot' => 41],
        ], BookingPlan::of($sale, [500 => [['lot' => 40, 'rest' => 1.0], ['lot' => 41, 'rest' => 1.0]]]), 'two lots of 1 (E27)');
        self::assertSame([
            ['item' => 201, 'material' => 500, 'count' => 1.0, 'lot' => 40],
            ['item' => 201, 'material' => 500, 'count' => 1.0, 'lot' => null],
        ], BookingPlan::of($sale, [500 => [['lot' => 40, 'rest' => 1.0]]]), 'only the missing piece is recorded');
    }

    public function testASaleWithoutMaterialIsNotBooked(): void
    {
        $this->expectException(SalesError::class);
        BookingPlan::of(self::sales()[1], []);
    }

    public function testEveryRoleTheSalesReadIsDeclared(): void
    {
        self::assertSame(array_keys(self::S['nodes']), Sales::ROLES['nodes']);
        self::assertSame(array_keys(self::S['fields']), Sales::ROLES['fields']);
    }
}
