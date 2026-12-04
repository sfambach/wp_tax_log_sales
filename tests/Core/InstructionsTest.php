<?php declare(strict_types=1);

namespace TaxmodSales\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodSales\Core\Instructions;
use TaxmodSales\Core\Sale;
use TaxmodSales\Core\SoldItem;

/** D-1690 (Idealbild P2): the insert's QR code leads to the instructions of what was sold, found through the model. */
final class InstructionsTest extends TestCase
{
    private const REVISION_POST = 'https://www.fambach.net/?p=1';
    private const PROJECT_POST = 'https://www.fambach.net/?p=2';
    private const DRAFT = 'https://www.fambach.net/?p=3';

    public function testTheRevisionsOwnPostGoesBeforeTheProjects(): void
    {
        $found = self::of(posts: [30 => [self::REVISION_POST], 50 => [self::PROJECT_POST]]);

        self::assertSame([1 => [self::REVISION_POST]], $found);
    }

    public function testWithoutOneAtTheRevisionTheProjectsPostIsTaken(): void
    {
        $found = self::of(posts: [50 => [self::PROJECT_POST]]);

        self::assertSame([1 => [self::PROJECT_POST]], $found);
    }

    public function testADraftNeverReachesTheBuyer(): void
    {
        $found = self::of(posts: [30 => [self::DRAFT], 50 => [self::PROJECT_POST, self::DRAFT]]);

        self::assertSame([1 => [self::PROJECT_POST]], $found);
    }

    public function testAnOldSaleWithoutMaterialUsesTheProjectItNames(): void
    {
        $found = Instructions::of([], [7 => 50], [], [], [], [50 => [self::PROJECT_POST]], self::published(...));

        self::assertSame([7 => [self::PROJECT_POST]], $found);
    }

    public function testNothingFoundLeavesTheItemOut(): void
    {
        self::assertSame([], self::of(posts: []));
    }

    public function testTheSalesAnswerByTheirNumber(): void
    {
        $sales = [
            new Sale(100, '12-345', 'eBay', 'buyer', '2026-12-01', [new SoldItem(1, 'ISA card', 1.0, 20, null), new SoldItem(2, 'Cable', 1.0, null, null)]),
            new Sale(101, '12-999', 'eBay', 'other', '2026-12-01', [new SoldItem(3, 'Other', 1.0, null, null)]),
        ];

        self::assertSame(
            ['12-345' => [['item' => 'ISA card', 'addresses' => [self::PROJECT_POST]]]],
            Instructions::bySale($sales, ['12-345'], [1 => [self::PROJECT_POST], 3 => [self::REVISION_POST]])
        );
    }

    /** @param array<int, list<string>> $posts */
    private static function of(array $posts): array
    {
        // Item 1 is material 20, built from revision 30 of board 40 in project 50.
        return Instructions::of([1 => 20], [], [20 => 30], [30 => 40], [40 => 50], $posts, self::published(...));
    }

    private static function published(string $address): bool
    {
        return $address !== self::DRAFT;
    }
}
