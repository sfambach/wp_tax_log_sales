<?php declare(strict_types=1);

namespace TaxmodSales\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodSales\Core\BookingPlan;
use TaxmodSales\Core\Packing;
use TaxmodSales\Core\PackingLine;
use TaxmodSales\Core\Sale;
use TaxmodSales\Core\Sales;
use TaxmodSales\Core\SoldItem;
use TaxmodSales\Core\Stage;

/** D-1618: a sale's packaging leaves with its goods issue; the last packaging used for the same material is proposed. */
final class PackingTest extends TestCase
{
    private const BAG = 700;
    private const ENVELOPE = 701;

    public function testThePackagingLeavesWithTheItemsAsLinesWithoutItem(): void
    {
        $sale = self::sale(1, 500, [new PackingLine(80, self::ENVELOPE, 1.0), new PackingLine(81, self::BAG, 2.0)]);

        self::assertSame([
            ['item' => 10, 'material' => 500, 'count' => 1.0, 'lot' => 40],
            ['item' => 0, 'material' => self::ENVELOPE, 'count' => 1.0, 'lot' => 50],
            ['item' => 0, 'material' => self::BAG, 'count' => 2.0, 'lot' => null],
        ], BookingPlan::of($sale, [500 => [['lot' => 40, 'rest' => 3.0]], self::ENVELOPE => [['lot' => 50, 'rest' => 10.0]], self::BAG => [['lot' => 51, 'rest' => 1.0]]]));
    }

    public function testABookedSaleTakesNoPackagingAgain(): void
    {
        $booked = new Sale(1, '1', 'eBay', 'x', '2026-12-01', [new SoldItem(10, 'A', 1.0, 500, 40)], Stage::PACK, true, [new PackingLine(80, self::ENVELOPE, 1.0)]);

        self::assertSame([], BookingPlan::of($booked, []));
    }

    public function testTheLastPackagingOfTheSameMaterialIsProposed(): void
    {
        $sales = [
            self::sale(3, 500, []),
            self::sale(2, 600, [new PackingLine(82, self::BAG, 1.0)]),
            self::sale(1, 500, [new PackingLine(80, self::ENVELOPE, 1.0)]),
        ];

        self::assertSame(self::ENVELOPE, Packing::suggest($sales, $sales[0])[0]->material);
        self::assertSame([], Packing::suggest($sales, self::sale(4, 999, [])));
    }

    /** Since D-1690 the file also brings the instruction roles the manufacturing does not set already. */
    public function testTheBundledRolesAreTheDeclaredPackingRoles(): void
    {
        $bundled = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/roles-live.json'), true);
        $instructions = ['item_project', 'posts', 'post_address'];
        // INF-074: the offers' text is the inherited «Beschreibung», the same id on every site, so it is bundled too; the
        // other offer roles come with the model change and are set as the module's structure option.
        $offers = ['offer_text', 'block_text'];
        self::assertSame([], array_diff($offers, \TaxmodSales\Core\Offers::ROLES['fields']));
        $instructions = [...$instructions, ...$offers];

        foreach (Sales::PACKING_ROLES as $group => $keys) {
            self::assertSame($keys, array_values(array_diff(array_keys($bundled[$group]), $instructions)), $group);
        }

        self::assertSame([], array_diff($instructions, Sales::INSTRUCTION_ROLES['fields'], $offers));
        self::assertSame($instructions, array_values(array_intersect(array_keys($bundled['fields']), $instructions)));
        self::assertSame([], array_values(array_diff(array_keys($bundled['fields']), Sales::PACKING_ROLES['fields'], $instructions)), 'nothing bundled that is not declared');
    }

    /** @param list<PackingLine> $packing */
    private static function sale(int $id, int $material, array $packing): Sale
    {
        return new Sale($id, (string) $id, 'eBay', 'x', '2026-12-0' . $id, [new SoldItem($id * 10, 'A', 1.0, $material, null)], Stage::PACK, true, $packing);
    }
}
