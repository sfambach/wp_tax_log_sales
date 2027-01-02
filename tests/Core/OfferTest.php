<?php declare(strict_types=1);

namespace TaxmodSales\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodSales\Core\Offer;
use TaxmodSales\Core\Offers;
use TaxmodSales\Core\OfferText;

/** INF-074: offers from the model, their text from his standard texts (his rules 2026-12-04). */
final class OfferTest extends TestCase
{
    private const F = ['label' => 1, 'offer_material' => 2, 'offer_count' => 3, 'offer_price' => 4, 'offer_postage' => 5, 'offer_text' => 6,
        'offer_category' => 7, 'offer_ebay_offer' => 8, 'offer_listing' => 9, 'block_text' => 10, 'block_position' => 11, 'block_usage' => 12,
        'offer_channel' => 13, 'offer_main' => 14, 'offer_cap' => 15, 'offer_shown' => 16];

    private static function field(): \Closure
    {
        return static fn (string $role): int => self::F[$role] ?? 0;
    }

    public function testStateFollowsWhatEbayAnswered(): void
    {
        $offers = Offers::of(self::field(), [
            10 => [1 => ['Draft'], 2 => ['88028']],
            11 => [1 => ['Prepared'], 8 => ['9001']],
            12 => [1 => ['Listed'], 8 => ['9002'], 9 => ['206300000001']],
        ], [10 => [3 => 5.0, 4 => 2.0, 5 => 2.9]]);

        self::assertSame([12, 11, 10], array_map(static fn (Offer $o): int => $o->id, $offers));
        self::assertSame([Offer::LISTED, Offer::PREPARED, Offer::DRAFT], array_map(static fn (Offer $o): string => $o->state(), $offers));
        self::assertSame(88028, $offers[2]->material);
        self::assertSame(2.9, $offers[2]->postage);
        self::assertSame(['text'], $offers[2]->missing());
        self::assertSame('https://www.ebay.de/itm/206300000001', $offers[0]->listingAddress());
        self::assertSame([Offer::DRAFT => 1, Offer::PREPARED => 1, Offer::LISTED => 1], Offers::counts($offers));
    }

    public function testPlatformRowTakesAllButChannelPriceAndStateFromItsOffer(): void
    {
        // Stefan 28.12. (Mehrfachangebot): offer 20 on eBay, row 21 on Tindie with its own price, row 22 on AmiBay, at most 1.
        $offers = Offers::of(self::field(), [
            20 => [1 => ['ISA RAM'], 2 => ['500'], 6 => ['Text'], 13 => ['1'], 9 => ['2063']],
            21 => [1 => ['old title'], 13 => ['2'], 14 => ['20'], 8 => ['manual']],
            22 => [1 => ['ISA RAM'], 13 => ['3'], 14 => ['20'], 8 => ['manual'], 9 => ['https://www.amibay.com/x']],
            23 => [1 => ['nested'], 14 => ['21']],
        ], [20 => [3 => 4.0, 4 => 24.9, 5 => 2.35], 21 => [4 => 27.9], 22 => [15 => 1.0, 16 => 1.0]]);
        $by = [];

        foreach ($offers as $offer) {
            $by[$offer->id] = $offer;
        }

        self::assertNull($by[20]->main);
        self::assertSame(20, $by[21]->main);
        self::assertSame('ISA RAM', $by[21]->title);
        self::assertSame(500, $by[21]->material);
        self::assertSame(4.0, $by[21]->count);
        self::assertSame('Text', $by[21]->text);
        self::assertSame(27.9, $by[21]->price);
        self::assertTrue($by[21]->ownPrice);
        self::assertSame(24.9, $by[22]->price);
        self::assertFalse($by[22]->ownPrice);
        self::assertSame(1.0, $by[22]->cap);
        self::assertSame(Offer::PREPARED, $by[21]->state());
        self::assertSame(Offer::LISTED, $by[22]->state());
        self::assertSame(3, $by[22]->company);
        // A row of a row stands as an offer of its own.
        self::assertNull($by[23]->main);
        self::assertSame(20, $by[22]->head());

        $groups = Offers::groups($offers);
        self::assertSame([23, 20], array_keys($groups));
        self::assertSame([20, 21, 22], array_map(static fn (Offer $o): int => $o->id, $groups[20]));
    }

    public function testBlocksInTheirOrderEmptyOnesLeftOut(): void
    {
        self::assertSame(['a', 'b', 'c'], Offers::blocks(self::field(), [
            5 => [10 => ['c']],
            6 => [10 => ['b'], 11 => ['20']],
            7 => [10 => ['a'], 11 => ['10']],
            8 => [10 => ['  ']],
        ]));
    }

    public function testBlocksServeTheirUseOrAllWithoutOne(): void
    {
        $blocks = [
            5 => [10 => ['all'], 11 => ['10']],
            6 => [10 => ['kit'], 11 => ['20'], 12 => ['Angebot Bausatz']],
            7 => [10 => ['built'], 11 => ['30'], 12 => [' angebot  bestückt ']],
        ];

        self::assertSame(['all', 'kit'], Offers::blocks(self::field(), $blocks, [Offers::USE_OFFER, Offers::USE_KIT]));
        self::assertSame(['all', 'built'], Offers::blocks(self::field(), $blocks, [Offers::USE_OFFER, Offers::USE_BUILT]));
        self::assertSame(['all'], Offers::blocks(self::field(), $blocks, [Offers::USE_OFFER]));
        self::assertSame(['all', 'kit', 'built'], Offers::blocks(self::field(), $blocks));
    }

    public function testBlockRowsKeepNameAndEmptyOnesInOrder(): void
    {
        $rows = Offers::blockRows(self::field(), [
            5 => [10 => ['c'], 3 => ['Schluss']],
            7 => [10 => ["a\nb"], 11 => ['10'], 3 => ['Einleitung']],
            8 => [10 => ['  ']],
        ], 3);

        self::assertSame([7, 5, 8], array_column($rows, 'id'));
        self::assertSame(['Einleitung', 'Schluss', ''], array_column($rows, 'name'));
        self::assertSame("a\nb", $rows[0]['text']);
        self::assertSame('10', $rows[0]['position']);
    }

    public function testTextFollowsOnlyWhileUntouched(): void
    {
        self::assertTrue(OfferText::follows("A\nB", "A\r\nB ", null));
        self::assertTrue(OfferText::follows("A\nB", "A\nB", "A\r\nB"));
        self::assertFalse(OfferText::follows("A\nB mine", "A\nB", null));
        self::assertFalse(OfferText::follows("A\nB", "A\nB", "A\nC"));
        self::assertFalse(OfferText::follows('', '', null));
    }

    public function testSellerItemsLinkOrItsLineFallsAway(): void
    {
        $block = "Schau gern auch in [meine anderen Angebote]({meine_angebote}).\nViel Spaß!";
        $with  = OfferText::values('T', '', '', '', 1, 4.0, 2.9, 2.0, 0.5, null, '', '', '', [], 'https://www.ebay.de/sch/i.html?_ssn=x');

        self::assertSame("Schau gern auch in [meine anderen Angebote](https://www.ebay.de/sch/i.html?_ssn=x).\nViel Spaß!", OfferText::compose([$block], $with));
        self::assertSame('Viel Spaß!', OfferText::compose([$block], OfferText::values('T', '', '', '', 1, 4.0, 2.9, 2.0, 0.5)));
        self::assertSame('Siehe [url=https://www.ebay.de/x]hier[/url] **', \TaxmodSales\Core\Channel\BBCode::of('Siehe [hier](https://www.ebay.de/x) **'));
    }

    public function testOneShippingMethodNamesItsPostageSeveralLetTheBuyerChoose(): void
    {
        $block = "{?ein_versand}Versand zu dir: {porto}.\n{?mehr_versand}Dazu kommt der Versand, je nachdem was du wählst.";
        $at    = static fn (int $n): string => OfferText::compose([$block], OfferText::values('T', '', '', '', 1, 4.0, 2.9, 2.0, 0.5, null, '', '', '', [], '', $n));

        self::assertSame('Versand zu dir: 2,90 €.', $at(0));
        self::assertSame('Versand zu dir: 2,90 €.', $at(1));
        self::assertSame('Dazu kommt der Versand, je nachdem was du wählst.', $at(2));
    }

    public function testALineWithoutItsValueFallsAway(): void
    {
        $text = OfferText::compose(["**{titel}**\n\n{beschreibung}", "Projekt «{projekt}».\nAuf GitHub «{github}».", 'Fest'], ['titel' => 'Voltage Blaster', 'beschreibung' => '', 'projekt' => 'Voltage Blaster', 'github' => '']);

        self::assertSame("**Voltage Blaster**\n\nProjekt «Voltage Blaster».\n\nFest", $text);
    }

    public function testCostsAndProfitInEuro(): void
    {
        $v = OfferText::values('VB', '', 'VB', 'https://github.com/necroware/voltage-blaster', 5.0, 2.0, 2.9, 0.72, 0.15);

        self::assertSame('0,80 €', $v['material']);
        self::assertSame('0,20 €', $v['verpackung']);
        self::assertSame('1,00 €', $v['gewinn']);
        self::assertSame('2,90 €', $v['porto']);
        self::assertSame('necroware/voltage-blaster', $v['github']);
        self::assertSame('5', $v['anzahl']);
        self::assertSame('', OfferText::values('VB', '', '', '', 0.0, null, null, null, null)['gewinn']);
    }

    public function testRepositoryIsANameNeverAnAddress(): void
    {
        self::assertSame('necroware/voltage-blaster', OfferText::repository('necroware/voltage-blaster'));
        self::assertSame('a/b', OfferText::repository('https://github.com/a/b.git'));
        self::assertSame('', OfferText::repository('https://www.fambach.net/x'));
    }

    public function testExcerptHasNoTagsNoShortcodesNoAddresses(): void
    {
        self::assertSame('Erzeugt −5 V aus −12 V. Mehr …', OfferText::excerpt('<p>Erzeugt −5 V [caption]x[/caption] aus −12 V. Mehr https://x.y/z unter www.fambach.net</p>', 7));
    }

    public function testDefaultsHoldHisRules(): void
    {
        $all = implode("\n", array_map(static fn (array $b): string => $b[1], OfferText::defaults()));

        self::assertStringContainsString('{gewinn}', $all);
        self::assertStringContainsString('{github}', $all);
        self::assertStringContainsString('selbst aufgebaut, sie funktioniert', $all);
        self::assertStringContainsString('Bastelprojekt', $all);
        self::assertStringNotContainsString('http', $all);
    }

    public function testABareBoardIsNotOfferedAsBuilt(): void
    {
        $blocks = array_map(static fn (array $b): string => $b[1], OfferText::defaults());
        $bare   = OfferText::compose($blocks, OfferText::values('Mega-Shield 1.2', '', '', '', 1.0, 4.9, 1.8, 1.0, 0.5, null, '', '', OfferText::BARE));
        $built  = OfferText::compose($blocks, OfferText::values('VB', '', '', '', 1.0, 9.9, 1.8, 2.0, 0.5, 0.2, 'Lötzinn', '', OfferText::BUILT, ['U1 (MAX232)', 'JP1 (Jumper)']));
        $bought = OfferText::compose($blocks, OfferText::values('Kabel', '', '', '', 1.0, 3.9, 1.8, 1.0, 0.5));

        self::assertStringNotContainsString('sie funktioniert', $bare);
        self::assertStringContainsString('Ich habe die Platine selbst einmal für mich aufgebaut und getestet.', $bare);
        self::assertStringContainsString('Leere Platine, unbestückt', $bare);
        self::assertStringContainsString('Lötkolben', $bare);
        self::assertStringContainsString('selbst aufgebaut, sie funktioniert', $built);
        self::assertStringNotContainsString('Lötkolben', $built);
        self::assertStringNotContainsString('Leere Platine', $built);
        self::assertStringNotContainsString('einmal für mich', $built);
        self::assertStringContainsString('**Nicht im Lieferumfang:** U1 (MAX232), JP1 (Jumper).', $built);
        self::assertStringNotContainsString('Nicht im Lieferumfang', $bare);
        self::assertStringNotContainsString('selbst aufgebaut', $bought);
        self::assertStringNotContainsString('Bastelprojekt', $bought);
        self::assertStringNotContainsString('{?', $bare . $built . $bought);
    }

    public function testSuggestedPriceIsCostPackingMarkupUpToNinety(): void
    {
        self::assertSame(2.90, OfferText::suggestedPrice(0.72, 0.50, 1.00));
        self::assertSame(3.90, OfferText::suggestedPrice(1.58, 0.50, 1.00));
        self::assertSame(1.90, OfferText::suggestedPrice(0.40, 0.50, 1.00));
        self::assertSame(3.90, OfferText::suggestedPrice(1.41, 0.50, 1.00));
        self::assertNull(OfferText::suggestedPrice(null, 0.50, 1.00));
    }

    public function testCostLinesRoundUpToTenCents(): void
    {
        // Stefan 02.01.2027, ESP-RS232: 0,65 € material → 0,70 €, 0,50 € packing, 3,20 € price → 2,00 € profit.
        $v = OfferText::values('ESP', '', '', '', 19.0, 3.2, 1.25, 0.65, 0.5);

        self::assertSame('0,70 €', $v['material']);
        self::assertSame('0,50 €', $v['verpackung']);
        self::assertSame('2,00 €', $v['gewinn']);
        self::assertSame('1,25 €', $v['porto']);
        self::assertSame(0.7, OfferText::tenth(0.7));
        self::assertSame(0.1, OfferText::tenth(0.01));
        self::assertNull(OfferText::tenth(null));
    }

    public function testConsumablesAreALineAndLowerTheProfit(): void
    {
        $v = OfferText::values('VB', '', '', '', 1.0, 5.9, 2.9, 2.0, 0.15, 1.5, 'Lötzinn, Strom');

        self::assertSame('1,50 €', $v['verbrauch']);
        self::assertSame('Lötzinn, Strom', $v['verbrauch_inhalt']);
        self::assertSame('2,20 €', $v['gewinn']);
        self::assertSame('', OfferText::values('VB', '', '', '', 1.0, 5.9, 2.9, 2.0, 0.15)['verbrauch']);
        self::assertSame(4.90, OfferText::suggestedPrice(2.0, 0.15, 1.0, 1.5));
    }

    /** Stefan 07.12.: {versandarten} names the methods offered with today's postage; without any, its line falls away. */
    public function testShippingMethodsAreAPlaceholder(): void
    {
        $line = OfferText::methods([['name' => 'Großbrief', 'cost' => 1.8], ['name' => 'DPD', 'cost' => null]]);
        self::assertSame('Großbrief 1,80 € · DPD', $line);
        $block = "Versand: {versandarten}.\nBei mehreren Artikeln fasse ich zusammen.";
        self::assertSame("Versand: Großbrief 1,80 € · DPD.\nBei mehreren Artikeln fasse ich zusammen.", OfferText::compose([$block], OfferText::values('T', '', '', '', 1, 9.0, 1.8, null, null, null, '', $line)));
        self::assertSame('Bei mehreren Artikeln fasse ich zusammen.', OfferText::compose([$block], OfferText::values('T', '', '', '', 1, 9.0, 1.8, null, null)));
    }
}
