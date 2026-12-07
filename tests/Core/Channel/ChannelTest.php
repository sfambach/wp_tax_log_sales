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

    /** Stefan 07.12.: the buyer chooses Großbrief or tracking; the shipping policy is named per offer. */
    public function testOfferCarriesTrackedPostageAndShippingPolicyToTheChannel(): void
    {
        $f      = ['label' => 1, 'offer_postage' => 5, 'offer_postage_tracked' => 13, 'offer_shipping_policy' => 14];
        $offer  = Offers::of(static fn (string $role): int => $f[$role] ?? 0, [10 => [1 => ['A'], 14 => [' Platine ']]], [10 => [5 => 1.8, 13 => 2.9]])[0];
        self::assertSame([1.8, 2.9, 'Platine'], [$offer->postage, $offer->postageTracked, $offer->shippingPolicy]);

        $args = (new ChannelOffer(5, 'T', 'x', 1, 9.9, 1.8, [], '', 2.9, 'Platine'))->toArgs();
        self::assertSame([1.8, 2.9, 'Platine'], [$args['postage'], $args['postage_tracked'], $args['shipping_policy']]);
        self::assertNull((new ChannelOffer(5, 'T', 'x', 1, 9.9, 2.9, [], ''))->toArgs()['postage_tracked']);
        self::assertSame([], ManualChannel::named('AmiBay')->shippingPolicies());
    }
}
