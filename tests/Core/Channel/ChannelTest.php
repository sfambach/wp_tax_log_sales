<?php declare(strict_types=1);

namespace TaxmodSales\Tests\Core\Channel;

use PHPUnit\Framework\TestCase;
use TaxmodSales\Core\Channel\Allocation;
use TaxmodSales\Core\Channel\BBCode;
use TaxmodSales\Core\Channel\ChannelError;
use TaxmodSales\Core\Channel\ChannelOffer;
use TaxmodSales\Core\Channel\ManualChannel;
use TaxmodSales\Core\Channel\PostageScale;
use TaxmodSales\Core\Offers;

/** Shop S2: channels, contingents, the postage scale. */
final class ChannelTest extends TestCase
{
    public function testOffersWithoutContingentShareWhatIsFree(): void
    {
        // One piece, eBay and AmiBay offer it: both show 1 (Mehrfachangebot).
        self::assertSame([1 => 1, 2 => 1], Allocation::of(1.0, 0.0, 0.0, [1 => null, 2 => null]));
        // The first binding purchase takes it: both drop to 0.
        self::assertSame([1 => 0, 2 => 0], Allocation::of(1.0, 1.0, 0.0, [1 => null, 2 => null]));
    }

    public function testPlatformSharesNeverAddUpToMoreThanIsFree(): void
    {
        // Stefan 28.12.: 4 boards, eBay (interface), Tindie and AmiBay by hand at most 1 each: eBay shows the 2 left.
        $rows = [
            ['id' => 1, 'automatic' => true, 'out' => true, 'cap' => null],
            ['id' => 2, 'automatic' => false, 'out' => true, 'cap' => 1.0],
            ['id' => 3, 'automatic' => false, 'out' => true, 'cap' => 1.0],
        ];
        self::assertSame([2 => 1, 3 => 1, 1 => 2], Allocation::shares(4.0, $rows));
        // eBay sold 2: it shows 0 and ends; the platforms by hand keep their piece, nothing is sold twice.
        self::assertSame([2 => 1, 3 => 1, 1 => 0], Allocation::shares(2.0, $rows));
        // One left: the older platform by hand keeps it, the other shows 0 (task «entfernen»).
        self::assertSame([2 => 1, 3 => 0, 1 => 0], Allocation::shares(1.0, $rows));
        // A platform by hand not yet prepared keeps nothing; it would show what the others leave.
        $rows[2]['out'] = false;
        self::assertSame([2 => 1, 1 => 3, 3 => 1], Allocation::shares(4.0, $rows));
        // A highest quantity holds for a platform with an interface too.
        self::assertSame([1 => 2], Allocation::shares(4.0, [['id' => 1, 'automatic' => true, 'out' => true, 'cap' => 2.0]]));
    }

    public function testContingentIsTheReservationAtMostWhatIsFree(): void
    {
        // 5 in stock, offer 1 has 3 reserved, 1 reserved for an order: offer 2 shares the 1 left.
        self::assertSame([1 => 3, 2 => 1], Allocation::of(5.0, 0.0, 1.0, [1 => 3.0, 2 => null]));
        // Two sold, not booked yet: the contingent cannot show more than is there.
        self::assertSame([1 => 3, 2 => 0], Allocation::of(5.0, 2.0, 1.0, [1 => 3.0, 2 => null]));
        self::assertSame([1 => 1], Allocation::of(1.0, 0.0, 0.0, [1 => 3.0]));
    }

    public function testWholePiecesNeverBelowZero(): void
    {
        self::assertSame([7 => 2], Allocation::of(2.9, 0.0, 0.0, [7 => null]));
        self::assertSame([7 => 0], Allocation::of(1.0, 0.0, 5.0, [7 => null]));
    }

    public function testPostageScale(): void
    {
        $scale = new PostageScale(2.90, 0.30, 5.90);

        self::assertSame(0.0, $scale->forArticles(0));
        self::assertSame(2.90, $scale->forArticles(1));
        self::assertSame(3.20, $scale->forArticles(2));
        self::assertSame(5.60, $scale->forArticles(10));
        self::assertSame(5.90, $scale->forArticles(11));
        self::assertSame(5.90, $scale->forArticles(40));
        self::assertSame(3.50, (new PostageScale(2.90, 0.30, 0.0))->forArticles(3), 'no cap');
    }

    public function testBBCode(): void
    {
        self::assertSame("[b]Hallo[/b] → [b]Hallo[/b]\nzweite Zeile\n\n[list]\n[*]eins\n[*][b]zwei[/b]\n[/list]",
            BBCode::of("**Hallo** → **Hallo**\nzweite Zeile\n\n- eins\n- **zwei**\n"));
    }

    public function testManualChannelGivesTasksNotCalls(): void
    {
        $amibay = ManualChannel::named(' AmiBay ');

        self::assertSame('amibay', $amibay->key());
        self::assertSame('AmiBay', $amibay->label());
        self::assertFalse($amibay->automatic());
        self::assertSame(ManualChannel::REF, $amibay->prepare(new ChannelOffer(5, 'T', 'x', 1, 9.9, 2.9, [], ''))['ref']);
        self::assertSame('https://www.amibay.com/threads/1', $amibay->publish(ManualChannel::REF, ' https://www.amibay.com/threads/1 '));
        self::assertSame('https://www.amibay.com/threads/1', $amibay->listingAddress('https://www.amibay.com/threads/1'));
        self::assertSame('', $amibay->listingAddress('12345'));
        self::assertSame('kleinanzeigen-de', ManualChannel::named('Kleinanzeigen.de')->key());

        $this->expectException(ChannelError::class);
        $amibay->publish(ManualChannel::REF, ' ');
    }

    public function testOfferNamesItsChannelCompany(): void
    {
        $f      = ['label' => 1, 'offer_material' => 2, 'offer_count' => 3, 'offer_price' => 4, 'offer_postage' => 5, 'offer_text' => 6,
            'offer_category' => 7, 'offer_ebay_offer' => 8, 'offer_listing' => 9, 'offer_channel' => 12];
        $offers = Offers::of(static fn (string $role): int => $f[$role] ?? 0, [10 => [1 => ['A'], 12 => ['4711']], 11 => [1 => ['B'], 8 => ['manual']]], []);

        self::assertSame(null, $offers[0]->company);
        self::assertTrue($offers[0]->isOut());
        self::assertSame(4711, $offers[1]->company);
        self::assertFalse($offers[1]->isOut());
    }

    /** Stefan 07.12.: the methods chosen at the offer go to the channel; the rules preselect them in the shipping module. */
    public function testOfferCarriesItsShippingMethodsToTheChannel(): void
    {
        $f     = ['label' => 1, 'offer_methods' => 13];
        $offer = Offers::of(static fn (string $role): int => $f[$role] ?? 0, [10 => [1 => ['A'], 13 => ['301', '302']]], [])[0];
        self::assertSame([301, 302], $offer->methods);

        $shipping = [['name' => 'Großbrief', 'service' => 'DE_DeutschePostBrief', 'carrier' => 'DeutschePost', 'cost' => 1.8]];
        self::assertSame($shipping, (new ChannelOffer(5, 'T', 'x', 1, 9.9, 1.8, [], '', $shipping))->toArgs()['shipping']);
        self::assertSame([], (new ChannelOffer(5, 'T', 'x', 1, 9.9, 2.9, [], ''))->toArgs()['shipping']);
    }
}
