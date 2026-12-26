<?php declare(strict_types=1);

namespace TaxmodSales\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodSales\Core\DeliveryNote;
use TaxmodSales\Core\Sale;
use TaxmodSales\Core\SoldItem;

final class DeliveryNoteTest extends TestCase
{
    #[Test]
    public function the_note_names_the_items_by_their_material_and_fills_the_placeholders(): void
    {
        $sale = new Sale(7, '12-345', 'eBay', 'Max Muster', '2026-12-20', [new SoldItem(1, 'Voltage Blaster kit', 1.0, 88028, null), new SoldItem(2, 'Spare fuse', 2.0, null, null)]);
        $note = DeliveryNote::of($sale, ['sender' => "Stefan's WebBlog\n\nStreet 1", 'text' => 'Thank you, {buyer}! Order {number} of {date}.', 'link' => 'https://example.org/?s={number}'],
            [88028 => 'Voltage Blaster'], '23.12.2026', static fn (string $link): string => '<svg data-link="' . $link . '"></svg>');

        self::assertSame('eBay 12-345', $note['title']);
        self::assertSame(["Stefan's WebBlog", 'Street 1'], $note['sender']);
        self::assertSame([['1', 'Voltage Blaster'], ['2', 'Spare fuse']], $note['items']);
        self::assertSame(['Thank you, Max Muster! Order 12-345 of 23.12.2026.'], $note['text']);
        self::assertSame('https://example.org/?s=12-345', $note['link']);
        self::assertStringContainsString('12-345', $note['qr']);
    }

    #[Test]
    public function without_a_web_link_there_is_no_qr_code(): void
    {
        $sale = new Sale(7, '1', 'eBay', 'B', '2026-12-20', []);

        self::assertSame('', DeliveryNote::of($sale, ['sender' => '', 'text' => '', 'link' => 'javascript:alert(1)'], [], '1.1.2027', static fn (): string => '<svg></svg>')['qr']);
    }

    #[Test]
    public function a_quantity_says_its_unit_where_the_stock_names_one(): void
    {
        $sale = new Sale(7, '1', 'eBay', 'B', '2026-12-20', [new SoldItem(1, 'Cable', 1.5, 501, null), new SoldItem(2, 'Spare fuse', 2.0, null, null)]);
        $note = DeliveryNote::of($sale, ['sender' => '', 'text' => '', 'link' => ''], [501 => 'Cable'], '1.1.2027', null, null, [501 => 'm']);

        self::assertSame([['1,5 m', 'Cable'], ['2', 'Spare fuse']], $note['items']);
    }
}
