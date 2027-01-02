<?php declare(strict_types=1);

namespace TaxmodSales\WordPress;

use Taxmod\Core\Exception\ModelDoorRefused;
use Taxmod\Core\Role\RoleMap;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\ModelDoor;
use TaxmodSales\Core\Channel\Allocation;
use TaxmodSales\Core\Channel\Channel;
use TaxmodSales\Core\Channel\ChannelError;
use TaxmodSales\Core\Channel\ChannelOffer;
use TaxmodSales\Core\Channel\PostageScale;
use TaxmodSales\Core\Offer;
use TaxmodSales\Core\Offers;
use TaxmodSales\Core\OfferText;
use TaxmodSales\Core\Sales;
use TaxmodSales\Core\SalesError;
use TaxmodSales\WordPress\Channel\Channels;

/**
 * The offers (INF-074, D-976, D-977): create one for a material and fill it from his standard texts, keep it, and take it
 * through its channel — prepare, list, end, take back (D-1611). The process is the sales module's (D-1632); the channel is a
 * strategy (Shop S2, {@see Channel}): eBay and others answer through their own plugins, channels without an interface give
 * tasks. The quantity on offer follows the stock and the contingents ({@see self::reconcile()}).
 */
final class OfferService
{
    /** D-1723: the stock's «verkaufsbereit» per material. */
    public const READY_FOR_SALE = 'taxmod_stock_ready_for_sale';

    /** The eBay module's listing filters (wp_tax_api_ebay, `TaxEbay\WordPress\Listings`); asked through {@see Channels} since Shop S2. */
    public const READY = 'taxmod_ebay_listing_ready';
    public const CHECK = 'taxmod_ebay_listing_check';
    public const PREPARE = 'taxmod_ebay_listing_prepare';
    public const PUBLISH = 'taxmod_ebay_listing_publish';
    public const END = 'taxmod_ebay_listing_end';
    public const DELETE = 'taxmod_ebay_listing_delete';

    /** The defaults of a new offer: postage of a board with tracking (D-984) and his packing estimate (2026-12-04). */
    public const DEFAULTS = 'taxmod_sales_offer_defaults';
    /** The company record of eBay, the offers' channel when none is chosen (Stefan 28.12.). */
    private const EBAY_COMPANY = 'taxmod_sales_ebay_company';
    /** D-1425: the frozen calculation of a built board at the stock; Fertigung: what the consumables cover (Stefan 06.12.). */
    private const COST_BREAKDOWN = 'taxmod_stock_cost_breakdown';
    private const SELLER_ITEMS = 'taxmod_ebay_seller_items';
    private const CONSUMABLES = 'taxmod_manufacturing_consumables';
    /** D-1728: the stock's purchase price per piece in euro of lots (lot value, else its purchase's price). */
    private const LOT_PRICES = 'taxmod_stock_lot_prices';
    private const POSTAGE = 2.90;
    private const PACKING = 0.15;
    private const MARKUP = 1.00;
    /** Shop-Konzept «Versandstaffel»: +0,30 € per further article, at most 5,90 €. */
    private const POSTAGE_STEP = 0.30;
    private const POSTAGE_CAP = 5.90;

    /** Stock module 2026-12 (Shop S1): what is reserved of a material over all subjects. */
    public const RESERVED_OF = 'taxmod_stock_reserved_of';
    public const RESERVATIONS_OF = 'taxmod_stock_reservations_of';

    /** @var list<Offer>|null */
    private ?array $offers = null;

    public function roles(): RoleMap
    {
        return ModelDoor::roles();
    }

    /** Whether the model has the offers and their blocks. */
    public function canOffer(): bool
    {
        return $this->missing() === [];
    }

    /** @return list<string> e.g. «fields.offer_price» */
    public function missing(): array
    {
        $s   = $this->roles();
        $out = [];

        foreach (Offers::ROLES as $group => $keys) {
            foreach ($keys as $key) {
                if ($s->find($group, $key) === null) {
                    $out[] = $group . '.' . $key;
                }
            }
        }

        return $out;
    }

    /** '' when the default channel (eBay) can list, else why not. */
    public function channelNotReady(): string
    {
        $channel = Channels::get(Channels::DEFAULT);

        return $channel === null ? SalesError::noChannel()->getMessage() : $channel->notReady();
    }

    /** The offer's channel: the company named at it, none = eBay (Shop S2). */
    public function channelOf(Offer $offer): Channel
    {
        $name    = $offer->company === null ? '' : $this->companyName($offer);
        $channel = $offer->company !== null && $name === '' ? null : Channels::forCompany($name);

        if ($channel === null) {
            throw SalesError::unknownChannel($name !== '' ? $name : '#' . (int) $offer->company);
        }

        return $channel;
    }

    /** The channel company's name as the modeller shows the offer's reference (companies carry it in «Name», not «label»). */
    private function companyName(Offer $offer): string
    {
        $relation = (int) $this->roles()->field('offer_channel');
        $words    = $this->ask(fn (): array => ModelDoor::shared()->fieldWords([$offer->id], [$relation]));

        return trim((string) ($words[$relation][$offer->id] ?? ''));
    }

    /**
     * Stefan 28.12. («eBay als Kanal vorbelegt»): the company record that stands for eBay — kept once found, found as the channel
     * of an offer the channels read as eBay. 0 while no offer names it yet (then the field stays empty, which means eBay too).
     */
    private function ebayCompany(): int
    {
        $kept = (int) get_option(self::EBAY_COMPANY, 0);

        if ($kept > 0) {
            return $kept;
        }

        foreach ($this->offers() as $offer) {
            if ($offer->company !== null && Channels::forCompany($this->companyName($offer))?->key() === Channels::DEFAULT) {
                update_option(self::EBAY_COMPANY, (int) $offer->company, false);

                return (int) $offer->company;
            }
        }

        return 0;
    }

    /** '' when the offer's channel can take it now, else why not. */
    public function notReadyFor(Offer $offer): string
    {
        try {
            return $this->channelOf($offer)->notReady();
        } catch (SalesError $error) {
            return $error->getMessage();
        }
    }

    /** @return array{postage: float, packing: float, markup: float, postage_step: float, postage_cap: float} */
    public static function defaults(): array
    {
        $stored = get_option(self::DEFAULTS, []);
        $stored = is_array($stored) ? $stored : [];
        $num    = static fn (string $key, float $default): float => is_numeric($stored[$key] ?? null) ? (float) $stored[$key] : $default;

        return [
            'postage'      => $num('postage', self::POSTAGE),
            'packing'      => $num('packing', self::PACKING),
            'markup'       => $num('markup', self::MARKUP),
            'postage_step' => $num('postage_step', self::POSTAGE_STEP),
            'postage_cap'  => $num('postage_cap', self::POSTAGE_CAP),
        ];
    }

    public static function saveDefaults(float $postage, float $packing, float $markup, ?float $step = null, ?float $cap = null): void
    {
        $d = self::defaults();
        update_option(self::DEFAULTS, [
            'postage'      => max(0.0, $postage),
            'packing'      => max(0.0, $packing),
            'markup'       => max(0.0, $markup),
            'postage_step' => max(0.0, $step ?? $d['postage_step']),
            'postage_cap'  => max(0.0, $cap ?? $d['postage_cap']),
        ], false);
    }

    /** The postage scale (Shop S2): the offers' postage is its first step; eBay's combined shipping follows the rest. */
    public static function postageScale(): PostageScale
    {
        $d = self::defaults();

        return new PostageScale($d['postage'], $d['postage_step'], $d['postage_cap']);
    }

    /** @return list<Offer> */
    public function offers(): array
    {
        if ($this->offers !== null) {
            return $this->offers;
        }

        $this->guard();
        $s       = $this->roles();
        $records = $this->ask(fn (): array => ModelDoor::shared()->records($s->node('offer')));

        $numbers = array_values(array_filter([$s->field('offer_count'), $s->field('offer_price'), $s->field('offer_postage'), $this->field('offer_cap'), $this->field('offer_shown')]));

        return $this->offers = Offers::of($this->field(...), $records, $this->numbers($records, $numbers));
    }

    public function offer(int $id): Offer
    {
        foreach ($this->offers() as $offer) {
            if ($offer->id === $id) {
                return $offer;
            }
        }

        throw SalesError::noSuchOffer($id);
    }

    /** @return array<int, string> material → its label, for the list */
    public function materialLabels(array $offers): array
    {
        $ids    = array_values(array_unique(array_filter(array_map(static fn (Offer $o): ?int => $o->material, $offers))));
        $label  = $this->roles()->field('label');
        $out    = [];

        foreach ($this->valuesOf($ids) as $id => $values) {
            $out[$id] = (string) ($values[$label][0] ?? '#' . $id);
        }

        return $out;
    }

    /**
     * D-1723 «Bereit für den Shop»: the materials with stock «verkaufsbereit» (in a sales box or reserved for an offer,
     * computed by the stock) that no offer sells yet — material → pieces, with their labels. Without the stock's filter none.
     *
     * @param list<Offer> $offers
     * @return array{0: array<int, float>, 1: array<int, string>}
     */
    public function readyForShop(array $offers): array
    {
        $ready = has_filter(self::READY_FOR_SALE) ? apply_filters(self::READY_FOR_SALE, null, []) : null;

        if (! is_array($ready)) {
            return [[], []];
        }

        $sold  = array_flip(array_filter(array_map(static fn (Offer $o): ?int => $o->material, $offers)));
        $ready = array_filter(array_map('floatval', $ready), static fn (float $n, int $thing): bool => $n > 0.0 && ! isset($sold[$thing]), ARRAY_FILTER_USE_BOTH);
        $label = $this->roles()->field('label');
        $names = [];

        foreach ($this->valuesOf(array_keys($ready)) as $id => $values) {
            $names[$id] = (string) ($values[$label][0] ?? '#' . $id);
        }

        return [$ready, $names];
    }

    // ── Standard texts ──

    public function blockNode(): int
    {
        return $this->roles()->node('offer_block');
    }

    /**
     * @param list<string> $uses stage 2.0 items 66/68: what the text asks of the blocks' «Verwendung»; empty: every block
     * @return list<string>
     */
    public function blocks(array $uses = []): array
    {
        $this->guard();
        $s = $this->roles();

        return Offers::blocks($this->field(...), $this->ask(fn (): array => ModelDoor::shared()->records($s->node('offer_block'))), $uses);
    }

    /**
     * Stage 2.0 item 68 (provisional): an offer of a kit or set asks «Angebot Bausatz», one of a board built here «Angebot
     * bestückt», anything else only «Angebot»; blocks without a use serve all.
     *
     * @return list<string>
     */
    private function usesOf(int $material, string $kind): array
    {
        $kit = apply_filters('taxmod_stock_is_kit', null, $material) === true;

        return [Offers::USE_OFFER, ...($kit ? [Offers::USE_KIT] : ($kind === OfferText::BUILT ? [Offers::USE_BUILT] : []))];
    }

    /**
     * The blocks for their own list (Stefan 22.12.: «Angebotsbausteine bearbeiten» opened the whole tree, not the texts).
     *
     * @return list<array{id: int, name: string, text: string, position: string}>
     */
    public function blockRows(): array
    {
        $this->guard();
        $s = $this->roles();

        return Offers::blockRows($this->field(...), $this->ask(fn (): array => ModelDoor::shared()->records($s->node('offer_block'))), $s->field('label'));
    }

    /** His approved texts as the first blocks, one act with one undo (D-1611); only while there are none. */
    public function seedBlocks(): int
    {
        if ($this->blocks() !== []) {
            return 0;
        }

        $s       = $this->roles();
        $changes = [];

        foreach (OfferText::defaults() as $i => [$name, $text]) {
            $changes[] = ['op' => 'create_record', 'ref' => 'b' . $i, 'node' => (string) $s->node('offer_block')];
            $changes[] = ['op' => 'set_values', 'record' => '@b' . $i, 'values' => [
                (string) $s->field('label')      => $name,
                (string) $s->field('block_text') => $text,
            ] + ($s->find('fields', 'block_position') === null ? [] : [(string) $s->field('block_position') => (string) (($i + 1) * 10)])];
        }

        $this->write($changes);

        return count(OfferText::defaults());
    }

    // ── The offer itself ──

    /**
     * A new offer for a material, filled: its name as title, what lies in stock as quantity, the default postage, and the text
     * from the standard texts. One act (D-1611: «Löschen» takes it back while it is a draft).
     */
    public function create(int $material): int
    {
        $this->guard();

        if ($material <= 0) {
            throw SalesError::nothingChosen();
        }

        $s      = $this->roles();
        $title  = (string) ($this->valuesOf([$material])[$material][$s->field('label')][0] ?? '');
        $count  = $this->inStock($material);
        $d      = self::defaults();
        $price  = $this->suggestedPrice($material);
        $methods = $this->field('offer_methods') > 0 ? $this->methodsFor($material) : [];
        $postage = self::cheapest($this->methodsOf($methods)) ?? $d['postage'];
        $text   = $this->compose($material, $title, $count, $price, $postage, $methods);

        $id = 0;
        ModelDoor::inAct(function () use ($s, $material, $title, $text, $count, $postage, $price, $methods, &$id): void {
            $answer = $this->write([
                ['op' => 'create_record', 'ref' => 'offer', 'node' => (string) $s->node('offer')],
                ['op' => 'set_values', 'record' => '@offer', 'values' => [
                    (string) $s->field('label')          => $title,
                    (string) $s->field('offer_material') => (string) $material,
                    (string) $s->field('offer_text')     => $text,
                ] + ($methods === [] ? [] : [(string) $this->field('offer_methods') => array_map('strval', $methods)])
                  + ($this->field('offer_channel') > 0 && $this->ebayCompany() > 0 ? [(string) $this->field('offer_channel') => (string) $this->ebayCompany()] : [])],
            ]);
            $id = (int) ($answer['refs']['offer'] ?? 0);

            if ($id > 0) {
                $this->putNumber($id, $s->field('offer_count'), $count, 'unit_piece');
                $this->putNumber($id, $s->field('offer_postage'), $postage, 'currency_default');

                if ($price !== null) {
                    $this->putNumber($id, $s->field('offer_price'), $price, 'currency_default');
                }
            }
        });
        $this->offers = null;
        $this->shares = null;

        return $id;
    }

    /**
     * 02.01.2027 (Stefan: «bei der ESP 8266 R232 hast du 2,90 als Versand wieder reingenommen»): a new offer with its price and
     * shipping methods given at once, and the text filled from them — so it never names the default postage or the suggested
     * price beside what the offer really has. One act with {@see create()}; «Löschen» takes it back while it is a draft.
     *
     * @param list<int> $methods records of «Versandarten»; empty keeps what the rules propose
     */
    public function createWith(int $material, ?float $price = null, array $methods = []): int
    {
        $id = 0;
        ModelDoor::inAct(function () use ($material, $price, $methods, &$id): void {
            $id = $this->create($material);

            if ($price !== null && $price > 0) {
                $this->putNumber($id, $this->roles()->field('offer_price'), $price, 'currency_default');
            }

            if ($methods !== [] && $this->field('offer_methods') > 0) {
                $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => [(string) $this->field('offer_methods') => array_map('strval', $methods)]]]);
            }

            $this->offers = null;
            $this->shares = null;
            $this->refill($id);
        });

        return $id;
    }

    /** Stefan 07.12. «nimm den EK»: the price a new offer of the material proposes (cost, packing, markup, consumables; ,90). */
    public function suggestedPrice(int $material): ?float
    {
        $d = self::defaults();

        return OfferText::suggestedPrice($this->unitCost($material), $d['packing'], $d['markup'], $this->consumables($material) ?? 0.0);
    }

    /**
     * Stefan 07.12. «Knopf mit EK-Preis übernehmen»: an offer without a price gets the proposed one ({@see suggestedPrice()}). The
     * text is left as he wrote it; «Text neu füllen» names the price. Taken back by typing another price (D-1611).
     */
    public function fillPrice(int $id): float
    {
        $this->guard();
        $id    = $this->offer($id)->head();
        $offer = $this->offer($id);

        if ($offer->material === null) {
            throw SalesError::offerIncomplete('material');
        }

        $price = $this->suggestedPrice($offer->material);

        if ($price === null) {
            throw SalesError::offerIncomplete('price');
        }

        ModelDoor::inAct(fn () => $this->putNumber($id, $this->roles()->field('offer_price'), $price, 'currency_default'));
        $this->offers = null;
        $this->shares = null;

        return $price;
    }

    /** Fills the text again from the standard texts and the offer's facts (price and postage as they stand now). */
    public function refill(int $id): void
    {
        $id    = $this->offer($id)->head();
        $offer = $this->offer($id);

        if ($offer->material === null) {
            throw SalesError::offerIncomplete('material');
        }

        // 02.01.2027: methods written past the offers page (the connector) leave the postage behind; it follows them first.
        $this->followMethods($id);
        $offer = $this->offer($id);
        $text  = $this->compose($offer->material, $offer->title, $offer->count, $offer->price, $offer->postage, $offer->methods);
        $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => [(string) $this->roles()->field('offer_text') => $text]]]);
        $this->offers = null;
        $this->shares = null;
    }

    /**
     * The modeller's own controls for the offer's fields, the material chosen with its record choice (D-1250), each under the
     * field's own name from the field catalogue (Stefan 05.12.: «man weiß nicht, woher die Werte kommen»).
     *
     * @return list<array{label: string, control: string, field: int}>
     */
    public function controls(int $id, string $formId): array
    {
        $s        = $this->roles();
        $door     = ModelDoor::shared();
        // Stefan 28.12.: an offer without a channel is an eBay offer (D-1487: none = eBay) — the form shows eBay in the field,
        // and saving the form keeps it; nothing is written before.
        $channel  = (int) $s->find('fields', 'offer_channel');
        $preset   = $channel > 0 && $this->offer($id)->company === null && ($ebay = $this->ebayCompany()) > 0 ? [$channel => (string) $ebay] : [];
        $controls = $door->controls($s->node('offer'), $this->editable(), 'offer_fields', $formId, $id, $preset);
        $names    = $this->ask(fn (): array => $door->fields($s->node('offer')));
        $rows     = [];

        foreach ($this->editable() as $field) {
            if (isset($controls[$field])) {
                $rows[] = ['label' => (string) ($names[$field]['name'] ?? ''), 'control' => (string) $controls[$field], 'field' => (int) $field];
            }

            // Stefan 28.12. (card «Automatisch, nur Anzeige»): the postage follows the methods chosen, shown, never typed.
            if ($field === $this->field('offer_methods') && $field > 0) {
                $rows[] = $this->postageRow($id);
            }
        }

        return $rows;
    }

    /**
     * Stefan 28.12.2026: whether the offer's text was written by hand — it differs from what the offer blocks give for the offer as
     * it stands. Only then does refilling ask first and is the text field shown open; an empty text is nobody's own.
     */
    public function ownText(Offer $offer): bool
    {
        if ($offer->material === null || trim($offer->text) === '') {
            return false;
        }

        $norm = static fn (string $t): string => trim(str_replace(["\r\n", "\r"], "\n", $t));

        return $norm($offer->text) !== $norm($this->compose($offer->material, $offer->title, $offer->count, $offer->price, $offer->postage, $offer->methods));
    }

    /** The field the offer's text is kept in — the preview beside the form follows what is typed into it (Stefan 28.12.). */
    public function textField(): string
    {
        return (string) $this->roles()->field('offer_text');
    }

    /** @param array<int|string, mixed> $submitted `$_POST['offer']` */
    public function save(int $id, array $submitted): void
    {
        $id     = $this->offer($id)->head();
        $before = $this->offer($id);
        $s      = $this->roles();
        $typed  = $this->ask(fn (): array => ModelDoor::shared()->typed($s->node('offer'), $submitted));
        $keep   = array_intersect_key($typed, array_flip($this->editable()));
        $field  = $s->field('offer_text');
        // Stefan 28.12.: a text untouched by hand follows a new price, postage or quantity; a text changed by hand stays.
        $sent   = isset($keep[$field]) && ! is_array($keep[$field]) ? (string) $keep[$field] : null;
        $follow = $before->material !== null && OfferText::follows($before->text, $this->compose($before->material, $before->title, $before->count, $before->price, $before->postage, $before->methods), $sent);

        // Prüftor 28.12.: the new values and the text that follows them are one act — one «Rückgängig» takes both back. The text
        // is composed from the offer as it reads after the first write, inside the same act (a number arrives as unit parts, which
        // only the modeller turns into the stored amount).
        ModelDoor::inAct(function () use ($id, $keep, $follow, $field): void {
            if ($keep !== []) {
                $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => array_map(static fn (mixed $v): mixed => is_array($v) ? $v : (string) $v, $keep)]]);
            }

            $this->offers = null;
            $this->shares = null;
            // Stefan 28.12. (card «Automatisch, nur Anzeige»): the postage follows the methods in the same act, before the text.
            $this->followMethods($id);

            if (! $follow) {
                return;
            }

            $after = $this->offer($id);
            $text  = $after->material === null ? '' : $this->compose($after->material, $after->title, $after->count, $after->price, $after->postage, $after->methods);

            if ($text !== '' && $text !== $after->text) {
                $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => [(string) $field => $text]]]);
                $this->offers = null;
                $this->shares = null;
            }
        });
    }

    /**
     * Stefan 28.12. (card «Automatisch, nur Anzeige»): the offer's postage is the cheapest of its shipping methods today, so it
     * cannot stand at 2,90 € beside a Großbrief at 1,80 €. Without a method that has a price it keeps what it has.
     */
    private function followMethods(int $id): void
    {
        $postage = $this->field('offer_methods') > 0 ? self::cheapest($this->methodsOf($this->offer($id)->methods)) : null;

        if ($postage !== null && $postage !== $this->offer($id)->postage) {
            $this->putNumber($id, $this->roles()->field('offer_postage'), $postage, 'currency_default');
            $this->offers = null;
            $this->shares = null;
        }
    }

    /** @return array{label: string, control: string, hint: string} the postage as it follows from the methods (shown only) */
    private function postageRow(int $id): array
    {
        $offer   = $this->offer($id);
        $cheapest = self::cheapest($this->methodsOf($offer->methods));
        $amount  = $cheapest ?? $offer->postage;
        $words   = $amount === null ? '—' : ListPage::money($amount);
        $source  = $cheapest !== null
            ? __('the cheapest shipping method chosen', 'taxmod-sales')
            : __('default: no shipping method chosen has a price', 'taxmod-sales');

        return [
            'label'   => __('Postage from', 'taxmod-sales'),
            'control' => '<span class="taxmod-sales-postage">' . esc_html($words) . '</span> <span class="description">(' . esc_html($source) . ')</span>',
            'hint'    => __('Follows the shipping methods: the cheapest one chosen, at today\'s price. Used for {porto} in the text and as the base of combined shipping.', 'taxmod-sales'),
        ];
    }

    /** Only a draft goes; a prepared or listed offer is taken back at eBay first (D-1611). */
    public function remove(int $id): void
    {
        $offer = $this->offer($id);

        if ($offer->state() !== Offer::DRAFT) {
            throw SalesError::offerState($offer->state());
        }

        if ($offer->main === null && count($this->members($id)) > 1) {
            throw SalesError::hasPlatforms();
        }

        $this->write([['op' => 'remove_record', 'record' => (string) $id]]);
        $this->offers = null;
        $this->shares = null;
    }

    /** @return list<string> the parts the offer's channel would refuse (eBay: addresses, D-1690) */
    public function offending(Offer $offer): array
    {
        try {
            return $this->channelOf($offer)->offending($offer->title . "\n" . $offer->text);
        } catch (SalesError) {
            return [];
        }
    }

    /** The text as the offer's channel takes it (a forum: BBCode to copy). */
    public function channelText(Offer $offer): string
    {
        return $this->channelOf($offer)->text($this->platformText($offer));
    }

    /**
     * Stefan 28.12. (Mehrfachangebot): the offer's text as one platform gets it. Blocks whose «Verwendung» names the platform
     * (e.g. «AmiBay»: «Wird auch auf anderen Plattformen angeboten») follow at the end, there only. The line with the link to his
     * other eBay offers ({meine_angebote}) stays on eBay; another platform gets the text without it.
     */
    public function platformText(Offer $offer): string
    {
        $channel = $this->channelOf($offer);
        $text    = $offer->text;
        $seller  = self::sellerItems();

        if ($channel->key() !== Channels::DEFAULT && $seller !== '') {
            $text = implode("\n", array_filter(explode("\n", $text), static fn (string $line): bool => ! str_contains($line, $seller)));
        }

        $own = $this->field('block_usage') > 0 ? $this->platformBlocks($channel->label()) : [];

        return $own === [] ? $text : rtrim($text) . "\n\n" . OfferText::compose($own, []);
    }

    /** @return list<string> the blocks meant for this platform alone (their «Verwendung» names it) */
    private function platformBlocks(string $platform): array
    {
        $norm = static fn (string $u): string => mb_strtolower(trim($u));
        $out  = [];

        foreach ($this->blockRows() as $row) {
            if (trim($row['text']) !== '' && in_array($norm($platform), array_map($norm, $row['usage']), true)) {
                $out[] = $row['text'];
            }
        }

        return $out;
    }

    // ── The channel (D-977, Shop S2) ──

    /** The offer at its channel, unpublished — or, while listed, brought up to date. By hand: the text and the task «einstellen». */
    public function prepare(int $id): void
    {
        $offer = $this->offer($id);

        if ($offer->missing() !== []) {
            throw SalesError::offerIncomplete(implode(', ', $offer->missing()));
        }

        $this->refuseUnpriced($offer->methods);

        $channel = $this->channelOf($offer);
        $answer  = $this->onChannel(fn (): array => $channel->prepare(new ChannelOffer(
            $offer->id,
            $offer->title,
            $this->platformText($offer),
            $this->showing($offer),
            (float) $offer->price,
            // 29.12.: the first method's price at the channel is the cheapest chosen today, not a stored postage that has not followed yet.
            self::cheapest($this->methodsOf($offer->methods)) ?? $offer->postage,
            $this->images((int) $offer->material),
            $offer->category,
            array_map(static fn (array $m): array => ['name' => $m['name'], 'service' => $m['service'], 'carrier' => $m['carrier'], 'cost' => (float) $m['cost']],
                array_values(array_filter($this->methodsOf($offer->methods), static fn (array $m): bool => $m['service'] !== ''))),
        )));
        $s        = $this->roles();
        $category = $s->find('fields', 'offer_category');
        $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => [
            (string) $s->field('offer_ebay_offer') => $answer['ref'],
        ] + ($category === null ? [] : [(string) $category => $answer['category']])]]);
        $this->offers = null;
        $this->shares = null;
        $this->retell($id);
    }

    /**
     * 01.01.2027: what the offer would hand its channel, read only — for the connector ability (Stefan: «du kannst es ruhig
     * einstellen»), so a blocker is named before anything goes to eBay.
     *
     * @return array<string, mixed>
     */
    public function channelCheck(int $id): array
    {
        $offer   = $this->offer($id);
        $methods = $this->methodsOf($offer->methods);

        return [
            'offer'     => $offer->id,
            'title'     => $offer->title,
            'state'     => $offer->state(),
            'missing'   => $offer->missing(),
            'not_ready' => $this->notReadyFor($offer),
            'quantity'  => $this->showing($offer),
            'price'     => $offer->price,
            'postage'   => self::cheapest($methods) ?? $offer->postage,
            'methods'   => array_map(static fn (array $m): array => ['name' => $m['name'], 'service' => $m['service'], 'cost' => $m['cost']], $methods),
            'images'    => $offer->material === null ? [] : $this->images((int) $offer->material),
            'ebay_offer' => $offer->ebayOffer,
            'listing'   => $offer->listingAddress(),
        ];
    }

    /** Goes live; by hand he enters where he posted it. */
    public function publish(int $id, string $entered = ''): string
    {
        $offer = $this->offer($id);

        if ($offer->state() !== Offer::PREPARED) {
            throw SalesError::offerState($offer->state());
        }

        $this->refuseUnpriced($offer->methods);

        $channel = $this->channelOf($offer);
        $listing = $this->onChannel(fn (): string => $channel->publish($offer->ebayOffer, $entered));
        $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => [(string) $this->roles()->field('offer_listing') => $listing]]]);

        if (! $channel->automatic() && $this->field('offer_shown') > 0) {
            $this->putNumber($id, $this->field('offer_shown'), (float) $this->showing($offer), 'unit_piece');
        }

        $this->offers = null;
        $this->shares = null;

        $this->retell($id);

        return $listing;
    }

    /**
     * Stefan 02.01.2027 (card «Übernehmen per eBay-Migration»): a listing he made by hand becomes this draft's listing — it keeps
     * running at the channel, from now on its quantity follows stock and quota like any listed offer.
     */
    public function adopt(int $id, string $listing): string
    {
        $offer   = $this->offer($id);
        $listing = trim($listing);

        if ($offer->state() !== Offer::DRAFT) {
            throw SalesError::offerState($offer->state());
        }

        if ($offer->missing() !== []) {
            throw SalesError::offerIncomplete(implode(', ', $offer->missing()));
        }

        $channel = $this->channelOf($offer);

        if (! $channel instanceof \TaxmodSales\WordPress\Channel\FilterChannel || $listing === '') {
            throw SalesError::fromChannel(__('Only a listing at a channel with an interface can be taken over, by its number.', 'taxmod-sales'));
        }

        $taken = $this->onChannel(fn (): array => $channel->adopt($listing, $offer->id));
        $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => [
            (string) $this->roles()->field('offer_ebay_offer') => $taken['ref'],
            (string) $this->roles()->field('offer_listing')    => $taken['listing'],
        ]]]);
        $this->offers = null;
        $this->shares = null;

        $quantity = $this->showing($this->offer($id));

        if ($quantity > 0) {
            $this->onChannel(fn (): bool => $channel->quantity($taken['ref'], $id, $quantity));
        }

        $this->retell($id);

        return $taken['listing'];
    }

    /** D-1611: the listing ends, the offer stays prepared and can go live again. By hand: «Entfernt». */
    public function end(int $id): void
    {
        $offer = $this->offer($id);

        if ($offer->state() !== Offer::LISTED) {
            throw SalesError::offerState($offer->state());
        }

        $channel = $this->channelOf($offer);
        $this->onChannel(fn () => $channel->end($offer->ebayOffer));
        $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => [(string) $this->roles()->field('offer_listing') => '']]]);
        $this->offers = null;
        $this->shares = null;
        $this->retell($id);
    }

    /** D-1611: a prepared offer taken back at its channel; the record is a draft again. */
    public function withdraw(int $id): void
    {
        $offer = $this->offer($id);

        if ($offer->state() !== Offer::PREPARED) {
            throw SalesError::offerState($offer->state());
        }

        $channel = $this->channelOf($offer);
        $this->onChannel(fn () => $channel->withdraw($offer->ebayOffer, $offer->id));
        $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => [(string) $this->roles()->field('offer_ebay_offer') => '']]]);
        $this->offers = null;
        $this->shares = null;
        $this->retell($id);
    }

    /**
     * Manual channels' open tasks (Shop S2): «einstellen» for a prepared offer, «entfernen» for a listed one with nothing left.
     *
     * @return list<array{offer: Offer, channel: Channel, task: string}>
     */
    public function tasks(): array
    {
        $out = [];

        foreach ($this->offers() as $offer) {
            if (! $offer->isOut()) {
                continue;
            }

            try {
                $channel = $this->channelOf($offer);
            } catch (SalesError) {
                continue;
            }

            if ($channel->automatic()) {
                continue;
            }

            if ($offer->state() === Offer::PREPARED) {
                if ($this->showing($offer) > 0) {
                    $out[] = ['offer' => $offer, 'channel' => $channel, 'task' => 'post'];
                }
            } elseif ($this->showing($offer) < 1) {
                $out[] = ['offer' => $offer, 'channel' => $channel, 'task' => 'remove'];
            } elseif ($offer->shown !== null && (int) floor($offer->shown) !== $this->showing($offer)) {
                // Stefan 28.12. (Mehrfachangebot): sold elsewhere — the platform without an interface still shows more.
                $out[] = ['offer' => $offer, 'channel' => $channel, 'task' => 'quantity'];
            }
        }

        return $out;
    }

    /**
     * The quantity check (Shop S2): every prepared or listed offer of the materials (all when null) shows what its contingent
     * or the free stock allows ({@see Allocation}); the channel is told; an offer with nothing left ends at a channel with an
     * interface, and gets the task «entfernen» by hand. One offer failing does not stop the others.
     *
     * @param list<int>|null $materials
     * @return array{changed: int, ended: int, failed: list<string>}
     */
    public function reconcile(?array $materials = null): array
    {
        $byMaterial = [];

        // Stefan 28.12. (Mehrfachangebot): an offer and its platform rows count as one — one quantity, one contingent (the head's).
        foreach (Offers::groups($this->offers()) as $head => $members) {
            $out = array_values(array_filter($members, static fn (Offer $o): bool => $o->isOut()));

            if ($out !== [] && $members[0]->material !== null && ($materials === null || in_array($members[0]->material, $materials, true))) {
                $byMaterial[$members[0]->material][$head] = $out;
            }
        }

        $result = ['changed' => 0, 'ended' => 0, 'failed' => []];

        if ($byMaterial === []) {
            return $result;
        }

        $ids        = array_keys($byMaterial);
        $stock      = $this->stockOf($ids);
        $open       = (new SalesService())->openQuantities($ids);
        $contingent = $this->contingents(array_merge(...array_map('array_keys', array_values($byMaterial))));

        foreach ($byMaterial as $material => $groups) {
            $heads = array_keys($groups);
            $mine  = array_sum(array_map(static fn (int $h): float => (float) ($contingent[$h] ?? 0), $heads));
            $want  = Allocation::of(
                $stock[$material]['stock'],
                $open[$material] ?? 0.0,
                max(0.0, $stock[$material]['reserved'] - $stock[$material]['for_sale'] - $mine),
                array_combine($heads, array_map(static fn (int $h): ?float => $contingent[$h] ?? null, $heads)),
            );

            foreach ($groups as $head => $members) {
                $quantity = $want[$head];

                if ($quantity === (int) floor($this->offer($head)->count)) {
                    continue;
                }

                try {
                    $this->putNumber($head, $this->roles()->field('offer_count'), (float) $quantity, 'unit_piece');
                    $this->offers = null;
                    $this->shares = null;
                    $result['changed']++;

                    foreach ($members as $member) {
                        $this->toPlatform($this->offer($member->id), $result);
                    }
                } catch (SalesError $error) {
                    $result['failed'][] = $this->offer($head)->title . ': ' . $error->getMessage();
                }
            }
        }

        $this->offers = null;
        $this->shares = null;

        return $result;
    }

    /**
     * One platform row told its new quantity: a channel with an interface sets it (or ends at zero); by hand nothing is sent —
     * {@see self::tasks()} names what to change there.
     *
     * @param array{changed: int, ended: int, failed: list<string>} $result
     */
    private function toPlatform(Offer $offer, array &$result): void
    {
        try {
            $channel = $this->channelOf($offer);

            if (! $channel->automatic()) {
                return;
            }

            $quantity = $this->showing($offer);

            if ($quantity > 0 || $offer->state() !== Offer::LISTED) {
                // A channel that cannot set the quantity alone is brought up to date as a whole («Aktualisieren»).
                if ($quantity > 0 && ! $this->onChannel(fn (): bool => $channel->quantity($offer->ebayOffer, $offer->id, $quantity))) {
                    $this->prepare($offer->id);
                }

                return;
            }

            $this->onChannel(fn () => $channel->end($offer->ebayOffer));
            $this->write([['op' => 'set_values', 'record' => (string) $offer->id, 'values' => [(string) $this->roles()->field('offer_listing') => '']]]);
            $this->offers = null;
            $this->shares = null;
            $result['ended']++;
        } catch (SalesError $error) {
            $result['failed'][] = $offer->title . ': ' . $error->getMessage();
        }
    }

    /** @var array<int, int>|null row → pieces shown, for the offers as read */
    private ?array $shares = null;

    /** The pieces a platform row shows ({@see Allocation::shares()}): its share of what its offer has free. */
    public function showing(Offer $offer): int
    {
        if ($this->shares === null || ! isset($this->shares[$offer->id])) {
            $this->shares = [];

            foreach (Offers::groups($this->offers()) as $members) {
                $rows = [];

                foreach ($members as $m) {
                    try {
                        $automatic = $this->channelOf($m)->automatic();
                    } catch (SalesError) {
                        $automatic = true;
                    }

                    $rows[] = ['id' => $m->id, 'automatic' => $automatic, 'out' => $m->isOut(), 'cap' => $m->cap];
                }

                $this->shares += Allocation::shares($members[0]->count, $rows);
            }
        }

        return $this->shares[$offer->id] ?? 0;
    }

    /**
     * A platform without an interface took or gave back its pieces (prepared, listed, ended, sold): the platforms with an
     * interface of the same offer are told what is left for them now. Failures are logged, the act itself stands.
     */
    private function retell(int $id): void
    {
        $this->offers = null;
        $this->shares = null;

        try {
            if ($this->channelOf($this->offer($id))->automatic()) {
                return;
            }
        } catch (SalesError) {
            return;
        }

        $result = ['changed' => 0, 'ended' => 0, 'failed' => []];

        foreach ($this->members($id) as $member) {
            if ($member->id !== $id && $member->isOut()) {
                $this->toPlatform($member, $result);
            }
        }

        if ($result['failed'] !== []) {
            error_log('Taxmod Sales: platforms of offer ' . $id . ': ' . implode(' | ', $result['failed']));
        }
    }

    /** The offer and its platform rows, the head first. @return list<Offer> */
    public function members(int $id): array
    {
        $head = $this->offer($id)->head();

        return Offers::groups($this->offers())[$head] ?? [$this->offer($id)];
    }

    /**
     * Stefan 28.12. (Mehrfachangebot, «+ Plattform»): a further platform for the offer — a row that shares material, quantity,
     * reservation and text, with a channel of its own. A platform without an interface shows at most one piece (his card
     * 28.12.); he can change it. One act; «Löschen» takes the row back while it is a draft.
     */
    public function addPlatform(int $id, array $submitted): int
    {
        $this->guard();
        $s     = $this->roles();
        $head  = $this->offer($this->offer($id)->head());
        $chan  = $this->field('offer_channel');
        $main  = $this->field('offer_main');

        if ($chan === 0 || $main === 0) {
            throw SalesError::noOfferModel();
        }

        $typed   = $this->ask(fn (): array => ModelDoor::shared()->typed($s->node('offer'), $submitted));
        $company = (int) (is_array($typed[$chan] ?? null) ? reset($typed[$chan]) : ($typed[$chan] ?? 0));

        if ($company <= 0) {
            throw SalesError::nothingChosen();
        }

        foreach ($this->members($head->id) as $member) {
            if (($member->company ?? $this->ebayCompany()) === $company) {
                throw SalesError::platformTwice();
            }
        }

        $id = 0;
        ModelDoor::inAct(function () use ($s, $head, $chan, $main, $company, &$id): void {
            $answer = $this->write([
                ['op' => 'create_record', 'ref' => 'row', 'node' => (string) $s->node('offer')],
                ['op' => 'set_values', 'record' => '@row', 'values' => [
                    (string) $s->field('label') => $head->title,
                    (string) $main              => (string) $head->id,
                    (string) $chan              => (string) $company,
                ]],
            ]);
            $id = (int) ($answer['refs']['row'] ?? 0);

            $this->offers = null;
            $this->shares = null;

            if ($id > 0 && $this->field('offer_cap') > 0 && ! $this->channelOf($this->offer($id))->automatic()) {
                $this->putNumber($id, $this->field('offer_cap'), 1.0, 'unit_piece');
            }
        });
        $this->offers = null;
        $this->shares = null;

        return $id;
    }

    /**
     * A platform row's own price and highest quantity (his card 28.12.), through the modeller's controls: an empty price means
     * the head's, an empty highest quantity all that is free.
     *
     * @param array<int|string, mixed> $submitted
     */
    public function savePlatform(int $id, array $submitted): void
    {
        $s     = $this->roles();
        $typed = $this->ask(fn (): array => ModelDoor::shared()->typed($s->node('offer'), $submitted));
        $keep  = array_intersect_key($typed, array_flip(array_filter([$this->offer($id)->main === null ? 0 : $s->field('offer_price'), $this->field('offer_cap')])));

        if ($keep === []) {
            return;
        }

        $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => array_map(static fn (mixed $v): mixed => is_array($v) ? $v : (string) $v, $keep)]]);
        $this->offers = null;
        $this->shares = null;
        $after        = $this->offer($id);

        // A new highest quantity reaches a platform with an interface at once; by hand the task «Menge anpassen» says it.
        if ($after->isOut()) {
            $result = ['changed' => 0, 'ended' => 0, 'failed' => []];
            $this->toPlatform($after, $result);

            if ($result['failed'] !== []) {
                throw SalesError::fromChannel(implode(' | ', $result['failed']));
            }
        }

        $this->retell($id);
    }

    /** The modeller's controls of a platform row: its own price (rows only) and its highest quantity. @return array<int, string> field → control */
    public function platformControls(Offer $offer, string $formId): array
    {
        $s      = $this->roles();
        $fields = array_values(array_filter([$offer->main === null ? 0 : $s->field('offer_price'), $this->field('offer_cap')]));

        $door   = ModelDoor::shared();
        // Earth r38: a row without a highest quantity yet (the eBay row) showed no unit; it is pieces, as for a new platform.
        $preset = [];
        $unit   = $s->find('values', 'unit_piece');

        if ($offer->cap === null && $this->field('offer_cap') > 0 && $unit !== null && $this->ask(fn (): array => $door->amountFields([$this->field('offer_cap')])) !== []) {
            $preset = [$this->field('offer_cap') => [0 => [(string) $this->ask(fn (): array => $door->unitValueFields())[1] => (string) $unit]]];
        }

        return $fields === [] ? [] : $this->ask(fn (): array => $door->controls($s->node('offer'), $fields, 'platform_fields', $formId, $offer->id, $preset));
    }

    /** The control of «Plattform» for a new row (empty). */
    public function newPlatformControl(string $formId): string
    {
        $chan = $this->field('offer_channel');

        return $chan === 0 ? '' : (string) ($this->ask(fn (): array => ModelDoor::shared()->controls($this->roles()->node('offer'), [$chan], 'platform_new', $formId))[$chan] ?? '');
    }

    /** Whether the model has the platform rows (fields «Hauptangebot» and «Höchstmenge»). */
    public function canPlatforms(): bool
    {
        return $this->field('offer_main') > 0 && $this->field('offer_channel') > 0;
    }

    /** By hand (task «Menge anpassen»): he set the quantity at the platform to what it should show. */
    public function quantitySet(int $id): void
    {
        $offer = $this->offer($id);

        if ($this->field('offer_shown') > 0) {
            $this->putNumber($id, $this->field('offer_shown'), (float) $this->showing($offer), 'unit_piece');
        }

        $this->offers = null;
        $this->shares = null;
    }

    /**
     * After a sale through a platform without an interface: what he listed there is gone with it (a classified ad, one piece). The
     * row goes back to «Vorbereitet» — the task «einstellen» comes again while something is free. Only the model is written: the
     * booking calls it inside its act; {@see self::tellPlatforms()} follows after the act.
     */
    public function soldOn(int $row): void
    {
        if ($row <= 0) {
            return;
        }

        $offer = $this->offer($row);

        if ($offer->state() !== Offer::LISTED || $this->channelOf($offer)->automatic()) {
            return;
        }

        // One piece listed there (the default): the ad is gone with it. More: the platform counted down itself.
        if ($offer->shown === null || $offer->shown <= 1.0) {
            $this->write([['op' => 'set_values', 'record' => (string) $row, 'values' => [(string) $this->roles()->field('offer_listing') => '']]]);
        } elseif ($this->field('offer_shown') > 0) {
            $this->putNumber($row, $this->field('offer_shown'), $offer->shown - 1.0, 'unit_piece');
        }

        $this->offers = null;
        $this->shares = null;
    }

    /** After a sale (or a change by hand) of a platform row: the platforms with an interface of its offer hear what is left. Never throws. */
    public function tellPlatforms(int $row): void
    {
        try {
            $this->retell($row);
        } catch (SalesError $error) {
            error_log('Taxmod Sales: platforms after sale: ' . $error->getMessage());
        }
    }

    /**
     * The offer a sale came through (Shop S1/S2, D-1720): same material, its channel the sale's platform (a name, or a company
     * record), prepared or listed. 0 when there is none — then the stock books the sale without an offer's contingent.
     */
    public function offerOfSale(\TaxmodSales\Core\Sale $sale): int
    {
        $row = $this->platformOfSale($sale);

        return $row === 0 ? 0 : $this->offer($row)->head();
    }

    /** The platform row a sale came through (same material, its channel the sale's platform, prepared or listed); 0 when none. */
    public function platformOfSale(\TaxmodSales\Core\Sale $sale): int
    {
        if (! $this->canOffer()) {
            return 0;
        }

        $platform = trim($sale->platform);

        if (ctype_digit($platform)) {
            $platform = (string) ($this->valuesOf([(int) $platform])[(int) $platform][$this->roles()->field('label')][0] ?? $platform);
        }

        $channel = Channels::forCompany($platform);

        if ($channel === null) {
            return 0;
        }

        $materials = array_values(array_filter(array_map(static fn ($item): ?int => $item->material, $sale->items)));

        foreach ($this->offers() as $offer) {
            if ($offer->isOut() && in_array($offer->material, $materials, true)) {
                try {
                    if ($this->channelOf($offer)->key() === $channel->key()) {
                        return $offer->id;
                    }
                } catch (SalesError) {
                    continue;
                }
            }
        }

        return 0;
    }

    /** Throttle of the quantity check while pages are drawn (Shop S2): a new sale reaches the other channels within this. */
    public const RECONCILED = 'taxmod_sales_reconciled';
    private const RECONCILE_EVERY = 15 * MINUTE_IN_SECONDS;

    /** The quantity check, at most every 15 minutes, while a sales page is drawn; never breaks the page. */
    public function reconcileSometimes(): void
    {
        if (get_transient(self::RECONCILED) !== false || ! $this->canOffer()) {
            return;
        }

        set_transient(self::RECONCILED, time(), self::RECONCILE_EVERY);

        try {
            $result = $this->reconcile();

            if ($result['failed'] !== []) {
                error_log('Taxmod Sales: quantity check: ' . implode(' | ', $result['failed']));
            }
        } catch (SalesError $error) {
            error_log('Taxmod Sales: quantity check failed: ' . $error->getMessage());
        }
    }

    /**
     * Stock of the materials: from the stock's `taxmod_stock_reserved_of` (stock, reserved over all subjects, the part reserved
     * for selling in general); without it, the lots' sum and nothing reserved (as before Shop S1).
     *
     * @param list<int> $materials
     * @return array<int, array{stock: float, reserved: float, for_sale: float}>
     */
    private function stockOf(array $materials): array
    {
        $read = has_filter(self::RESERVED_OF) ? apply_filters(self::RESERVED_OF, null, ['things' => $materials]) : null;
        $out  = [];

        foreach ($materials as $material) {
            $row = is_array($read) && is_array($read[$material] ?? null) ? $read[$material] : null;
            $out[$material] = $row === null
                ? ['stock' => $this->inStock($material), 'reserved' => 0.0, 'for_sale' => 0.0]
                : ['stock' => (float) ($row['stock'] ?? 0), 'reserved' => (float) ($row['reserved'] ?? 0), 'for_sale' => (float) ($row['for_sale'] ?? 0)];
        }

        return $out;
    }

    /**
     * The offers' contingents: their open reservations at the stock (subject = the offer, Shop S1). An offer without one is
     * absent (it shares the free stock).
     *
     * @param list<int> $offers
     * @return array<int, float>
     */
    private function contingents(array $offers): array
    {
        $read = has_filter(self::RESERVATIONS_OF) && $offers !== [] ? apply_filters(self::RESERVATIONS_OF, null, ['subjects' => $offers]) : null;
        $out  = [];

        foreach (is_array($read) ? $read : [] as $subject => $positions) {
            $sum = array_sum(array_map(static fn ($p): float => is_array($p) ? (float) ($p['quantity'] ?? 0) : 0.0, (array) $positions));

            if ($sum > 0) {
                $out[(int) $subject] = $sum;
            }
        }

        return $out;
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function onChannel(callable $work): mixed
    {
        try {
            return $work();
        } catch (ChannelError $error) {
            throw SalesError::fromChannel($error->getMessage());
        }
    }

    // ── Shop S3: the shop window's catalogue ──

    /**
     * Shop S3 (wp_tax_shop, filter `taxmod_shop_catalog`): what runs at a channel, as products for the public shop window.
     * Product = the revision the material was built from (else the material itself), variant = the material, buy links = its
     * listed offers. Only listed offers with a channel address; costs as the offer text names them — the material's landed
     * price and the consumables. Packing is never a line of its own (Stefan 01.12.); the shop folds it into the rest.
     *
     * @return list<array<string, mixed>> see wp_tax_shop README «Data contract»
     */
    public function shopCatalog(): array
    {
        if (! $this->canOffer()) {
            return [];
        }

        $byMaterial = [];

        foreach ($this->offers() as $offer) {
            if ($offer->state() !== Offer::LISTED || $offer->material === null) {
                continue;
            }

            try {
                $channel = $this->channelOf($offer);
            } catch (SalesError) {
                continue;
            }

            $url = $channel->listingAddress($offer->listing);

            if ($url !== '') {
                $byMaterial[$offer->material][] = [$offer, $channel->label(), $url];
            }
        }

        if ($byMaterial === []) {
            return [];
        }

        $s        = $this->roles();
        $label    = $s->field('label');
        $find     = static fn (string $key): ?int => $s->find('fields', $key);
        $chain    = $find('assembled_revision') !== null && $find('bare_board_revision') !== null && $find('board_revisions') !== null && $find('project_boards') !== null;
        $things   = $this->valuesOf(array_keys($byMaterial));
        $names    = $this->materialLabels(array_map(static fn (array $rows): Offer => $rows[0][0], $byMaterial));
        $products = [];

        foreach ($byMaterial as $material => $rows) {
            $revision = $chain ? (int) ($things[$material][$find('assembled_revision')][0] ?? $things[$material][$find('bare_board_revision')][0] ?? 0) : 0;
            $key      = $revision > 0 ? 'r' . $revision : 'm' . $material;

            if (! isset($products[$key])) {
                [$title, $post, $summary] = $revision > 0 ? $this->shopOrigin($revision) : ['', '', ''];
                $products[$key]           = [
                    'title'    => $title !== '' ? $title : ($names[$material] ?? '#' . $material),
                    'summary'  => $summary,
                    'post'     => $post,
                    'image'    => $this->images($material)[0] ?? '',
                    'variants' => [],
                    'admin'    => [],
                ];
            }

            $first     = $rows[0][0];
            $costs     = [];
            $unit      = $this->unitCost($material);
            $consumed  = $this->consumables($material);

            if ($unit !== null) {
                $costs[] = ['kind' => 'material', 'label' => __('Material', 'taxmod-sales'), 'amount' => round($unit, 2)];
            }

            if ($consumed !== null) {
                $costs[] = ['kind' => 'consumables', 'label' => __('Consumables', 'taxmod-sales'), 'amount' => round($consumed, 2)];
            }

            $products[$key]['variants'][] = [
                'id'        => $material,
                'title'     => $names[$material] ?? '#' . $material,
                'price'     => $first->price,
                'postage'   => $first->postage,
                'available' => (int) max(array_map(static fn (array $r): float => $r[0]->count, $rows)),
                'offers'    => array_map(static fn (array $r): array => ['channel' => $r[1], 'url' => $r[2], 'quantity' => (int) $r[0]->count], $rows),
                'costs'     => $costs,
            ];
            $products[$key]['admin'][] = ['label' => sprintf(__('Material %s', 'taxmod-sales'), $names[$material] ?? $material),
                'url' => add_query_arg(['page' => 'taxmod-stock', 'tab' => 'material', 'thing' => $material, 'view' => 'bestand'], admin_url('admin.php'))];

            foreach ($rows as [$offer]) {
                $products[$key]['admin'][] = ['label' => sprintf(__('Offer #%d', 'taxmod-sales'), $offer->id),
                    'url' => add_query_arg(['page' => 'taxmod-lager-modul', 'module' => \TaxmodSales\WordPress\Admin\OffersPage::SLUG, 'offer' => $offer->id], admin_url('admin.php'))];
            }
        }

        $out   = [];
        $slugs = [];

        foreach ($products as $product) {
            $slug = sanitize_title($product['title']);

            while ($slug === '' || isset($slugs[$slug])) {
                $slug .= '-' . (count($slugs) + 1);
            }

            $slugs[$slug] = true;
            $out[]        = ['slug' => $slug] + $product;
        }

        return $out;
    }

    /**
     * A revision's shop face: «Project Revision» as title, its first published post and the post's excerpt (D-1690 chain:
     * revision → board → project).
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function shopOrigin(int $revision): array
    {
        $s       = $this->roles();
        $find    = static fn (string $key): ?int => $s->find('fields', $key);
        $board   = $this->ownerOf($revision, (int) $find('board_revisions'));
        $project = $board > 0 ? $this->ownerOf($board, (int) $find('project_boards')) : 0;
        $levels  = array_values(array_filter([$revision, $board, $project]));
        $all     = $this->valuesOf($levels);
        $label   = $s->field('label');
        $name    = trim((string) ($all[$project][$label][0] ?? $all[$board][$label][0] ?? ''));
        $rev     = trim((string) ($all[$revision][$label][0] ?? ''));
        $title   = $name === '' ? $rev : ($rev === '' || str_contains($name, $rev) ? $name : $name . ' ' . $rev);
        $posts   = $find('posts');
        $address = $find('post_address');

        if ($posts !== null && $address !== null) {
            foreach ($levels as $level) {
                foreach ($all[$level][$posts] ?? [] as $medium) {
                    $url  = trim((string) ($this->valuesOf([(int) $medium])[(int) $medium][$address][0] ?? ''));
                    $post = $url === '' ? 0 : url_to_postid($url);

                    if ($post > 0 && get_post_status($post) === 'publish') {
                        $p = get_post($post);

                        return [$title, (string) get_permalink($post), OfferText::excerpt($p instanceof \WP_Post ? ($p->post_excerpt !== '' ? $p->post_excerpt : $p->post_content) : '')];
                    }
                }
            }
        }

        return [$title, '', ''];
    }

    // ── The facts of a text ──

    /** The text from the standard texts, filled with what the model knows of the material. */
    /** @param list<int> $methods */
    /** Stefan 28.12.: where his other offers are, from the eBay module (`taxmod_ebay_seller_items`); '' without it. */
    private static function sellerItems(): string
    {
        $address = has_filter(self::SELLER_ITEMS) ? apply_filters(self::SELLER_ITEMS, '') : '';

        return is_string($address) && str_starts_with($address, 'https://') ? $address : '';
    }

    private function compose(int $material, string $title, float $count, ?float $price, ?float $postage, array $methods = []): string
    {
        [$description, $project, $repository] = $this->origin($material);

        $kind = $this->kindOf($material);

        return OfferText::compose($this->blocks($this->usesOf($material, $kind)), OfferText::values($title, $description, $project, $repository, $count, $price, $postage, $this->unitCost($material), self::defaults()['packing'],
            $this->consumables($material), self::consumablesContents(), OfferText::methods($offered = $this->methodsOf($methods)), $kind, $this->notSupplied($material), self::sellerItems(), count($offered)));
    }

    /**
     * E14 (live 22.12., Angebot 140868 «Mega-Shield · 1.2», a bare board offered as «selbst aufgebaut»): a board built here
     * names its revision as «Bestückte Revision», a bare board as «Leerplatine von»; anything else is bought.
     */
    private function kindOf(int $material): string
    {
        $s      = $this->roles();
        $values = $this->valuesOf([$material])[$material] ?? [];

        foreach ([OfferText::BUILT => 'assembled_revision', OfferText::BARE => 'bare_board_revision'] as $kind => $key) {
            $field = $s->find('fields', $key);

            if ($field !== null && (int) ($values[$field][0] ?? 0) > 0) {
                return $kind;
            }
        }

        return '';
    }

    /**
     * E24 (e2e): the positions the boards of this material are delivered without (D-1653, from the Fertigung) — the parts
     * only, «JP1 (Jumper)», without the order the Fertigung names before them.
     *
     * @return list<string>
     */
    private function notSupplied(int $material): array
    {
        $answer = has_filter(SalesService::NOT_SUPPLIED) ? apply_filters(SalesService::NOT_SUPPLIED, null, ['materials' => [$material]]) : null;
        $out    = [];

        foreach (is_array($answer) ? (array) ($answer[$material] ?? []) : [] as $note) {
            // «Auftrag …: Nicht im Lieferumfang: JP1 (Jumper), U1 (6502)» — the parts stand after the last «: ».
            $parts = explode(': ', (string) $note);

            // Split between the positions only — a name may hold a comma itself («C1 (100 nF, X7R)»).
            foreach (preg_split('~(?<=\)), ~', (string) end($parts)) ?: [] as $part) {
                $out[] = trim($part);
            }
        }

        return array_values(array_unique(array_filter($out)));
    }

    // ── Shipping methods (Stefan 07.12.: rules preselect them, he ticks what he offers; the shipping module keeps them) ──

    /** The shipping module's methods for other modules: `taxmod_shipping_methods` and `taxmod_shipping_methods_for`. */
    public const SHIPPING_METHODS = 'taxmod_shipping_methods';
    public const SHIPPING_METHODS_FOR = 'taxmod_shipping_methods_for';

    /** @var array<int, array{name: string, service: string, carrier: string, cost: ?float}>|null */
    private ?array $methods = null;

    /** @return list<int> the methods the first holding shipping rule names for the material; [] without the shipping module */
    private function methodsFor(int $material): array
    {
        $found = has_filter(self::SHIPPING_METHODS_FOR) ? apply_filters(self::SHIPPING_METHODS_FOR, null, ['thing' => $material]) : null;

        return is_array($found) ? array_values(array_filter(array_map('intval', $found))) : [];
    }

    /**
     * @param list<int> $ids
     * @return list<array{name: string, service: string, carrier: string, cost: ?float}> cheapest first, today's prices
     */
    public function methodsOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        if ($this->methods === null) {
            $all           = has_filter(self::SHIPPING_METHODS) ? apply_filters(self::SHIPPING_METHODS, null, []) : null;
            $this->methods = [];

            foreach (is_array($all) ? $all : [] as $m) {
                if (is_array($m) && (int) ($m['id'] ?? 0) > 0) {
                    $this->methods[(int) $m['id']] = ['name' => (string) ($m['name'] ?? ''), 'service' => (string) ($m['service'] ?? ''), 'carrier' => (string) ($m['carrier'] ?? ''),
                        'cost' => isset($m['price']) && is_numeric($m['price']) ? (float) $m['price'] : null];
                }
            }
        }

        $out = array_values(array_intersect_key($this->methods, array_flip($ids)));
        usort($out, static fn (array $a, array $b): int => [$a['cost'] ?? PHP_FLOAT_MAX, $a['name']] <=> [$b['cost'] ?? PHP_FLOAT_MAX, $b['name']]);

        return $out;
    }

    /**
     * 29.12. (Angebot 147961): a chosen shipping method without a price stops «vorbereiten» and «einstellen» — it would reach the channel
     * as 0,00 €, free shipping nobody chose. A price entered as 0 is a price and goes as it is.
     *
     * @param list<int> $ids
     */
    private function refuseUnpriced(array $ids): void
    {
        $unpriced = array_column(array_filter($this->methodsOf($ids), static fn (array $m): bool => $m['service'] !== '' && $m['cost'] === null), 'name');

        if ($unpriced !== []) {
            throw SalesError::shippingWithoutPrice(implode(', ', $unpriced));
        }
    }

    /** @param list<array{cost: ?float}> $methods */
    private static function cheapest(array $methods): ?float
    {
        $costs = array_filter(array_column($methods, 'cost'), static fn (mixed $c): bool => $c !== null);

        return $costs === [] ? null : (float) min($costs);
    }

    /** Stefan 06.12.: the stock's frozen calculation of a built board (D-1425) — its flat consumables per piece; null: none. */
    private function consumables(int $material): ?float
    {
        $answer = has_filter(self::COST_BREAKDOWN) ? apply_filters(self::COST_BREAKDOWN, null, ['thing' => $material]) : null;
        $amount = is_array($answer) ? ($answer['consumables']['amount'] ?? null) : null;

        return is_numeric($amount) && (float) $amount > 0 ? (float) $amount : null;
    }

    /** What the consumables cover, as kept in Fertigung › Produktion; '' without the production module. */
    private static function consumablesContents(): string
    {
        $answer = has_filter(self::CONSUMABLES) ? apply_filters(self::CONSUMABLES, null) : null;

        return is_array($answer) && is_string($answer['contents'] ?? null) ? $answer['contents'] : '';
    }

    /**
     * Where the material comes from (D-1690 chain: revision → board → project) — the excerpt of the first published post, the
     * project's name and repository. Without the roles, or nothing found: ''.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function origin(int $material): array
    {
        $s    = $this->roles();
        $find = static fn (string $key): ?int => $s->find('fields', $key);

        foreach (Sales::INSTRUCTION_ROLES['fields'] as $key) {
            if ($find($key) === null) {
                return ['', '', ''];
            }
        }

        $values   = $this->valuesOf([$material])[$material] ?? [];
        $revision = (int) ($values[$find('assembled_revision')][0] ?? $values[$find('bare_board_revision')][0] ?? 0);
        $board    = $revision > 0 ? $this->ownerOf($revision, (int) $find('board_revisions')) : 0;
        $project  = $board > 0 ? $this->ownerOf($board, (int) $find('project_boards')) : 0;
        $levels   = array_values(array_filter([$revision, $board, $project]));
        $all      = $this->valuesOf($levels);
        $label    = $s->field('label');
        $repo     = $find('project_repository');
        $excerpt  = '';

        foreach ($levels as $level) {
            foreach ($all[$level][$find('posts')] ?? [] as $medium) {
                $address = trim((string) ($this->valuesOf([(int) $medium])[(int) $medium][$find('post_address')][0] ?? ''));
                $post    = $address === '' ? 0 : url_to_postid($address);

                if ($post > 0 && get_post_status($post) === 'publish') {
                    $p       = get_post($post);
                    $excerpt = OfferText::excerpt($p instanceof \WP_Post ? ($p->post_excerpt !== '' ? $p->post_excerpt : $p->post_content) : '');
                    break 2;
                }
            }
        }

        // Stefan 28.12.: without a published post the buyer still learns what it is — the short description of the project,
        // else of the board, the revision or the material (field «Beschreibung»), words only as for a post.
        $about = $find('description');

        if ($excerpt === '' && $about !== null) {
            foreach ([...array_map(static fn (int $level): array => $all[$level] ?? [], array_reverse($levels)), $values] as $record) {
                $text = trim((string) ($record[$about][0] ?? ''));

                if ($text !== '') {
                    $excerpt = OfferText::excerpt($text);
                    break;
                }
            }
        }

        return [
            $excerpt,
            $project > 0 ? (string) ($all[$project][$label][0] ?? '') : '',
            $project > 0 && $repo !== null ? (string) ($all[$project][$repo][0] ?? '') : '',
        ];
    }

    private function ownerOf(int $record, int $relation): int
    {
        $holders = $this->ask(fn (): array => ModelDoor::shared()->referrers([$record], $relation));
        sort($holders);

        return (int) ($holders[0] ?? 0);
    }

    /** What lies in stock of the material, from the stock module's lots (D-1260); 0 without it. */
    private function inStock(int $material): float
    {
        $lots = has_filter(SalesService::LOTS_OF) ? apply_filters(SalesService::LOTS_OF, null, ['materials' => [$material]]) : null;

        return is_array($lots) ? (float) array_sum(array_map('floatval', (array) ($lots[$material] ?? []))) : 0.0;
    }

    /**
     * The material's cost per piece (his rule: name the real costs), consumables not counted in. A built board: its frozen
     * calculation (D-1425) less its consumables. Else (Stefan 07.12. «nimm den EK») the mean purchase price in euro of its lots in
     * stock as the stock prices them — the lot's own value, else its purchase's price. Without that filter: the mean landed price
     * of the purchases. Null when none is known.
     */
    private function unitCost(int $material): ?float
    {
        $breakdown = has_filter(self::COST_BREAKDOWN) ? apply_filters(self::COST_BREAKDOWN, null, ['thing' => $material]) : null;

        if (is_array($breakdown) && is_numeric($breakdown['total'] ?? null) && (float) $breakdown['total'] > 0) {
            return max(0.0, (float) $breakdown['total'] - (float) ($breakdown['consumables']['amount'] ?? 0));
        }

        $lots = has_filter(SalesService::LOTS_OF) ? apply_filters(SalesService::LOTS_OF, null, ['materials' => [$material]]) : null;
        $lots = is_array($lots) ? array_map('intval', array_keys((array) ($lots[$material] ?? []))) : [];

        if (has_filter(self::LOT_PRICES)) {
            $answer = $lots === [] ? [] : apply_filters(self::LOT_PRICES, null, ['lots' => $lots]);
            $prices = is_array($answer) ? array_filter(array_map('floatval', $answer), static fn (float $p): bool => $p > 0) : [];

            return $prices === [] ? null : array_sum($prices) / count($prices);
        }

        $s = $this->roles();

        foreach (['lot_purchase', 'purchase_landed_price'] as $key) {
            if ($s->find('fields', $key) === null) {
                return null;
            }
        }

        $purchases = [];

        foreach ($this->valuesOf($lots) as $values) {
            $purchase = (int) ($values[$s->field('lot_purchase')][0] ?? 0);

            if ($purchase > 0) {
                $purchases[] = $purchase;
            }
        }

        $prices = array_filter(array_map(static fn (array $f): ?float => $f[$s->field('purchase_landed_price')] ?? null, $this->numbers($this->valuesOf(array_values(array_unique($purchases))), [$s->field('purchase_landed_price')])), static fn (?float $p): bool => $p !== null && $p > 0);

        return $prices === [] ? null : array_sum($prices) / count($prices);
    }

    /** @return list<string> the material's pictures as HTTPS addresses, the title picture first (eBay copies them) */
    private function images(int $material): array
    {
        $s      = $this->roles();
        $values = $this->valuesOf([$material])[$material] ?? [];
        $ids    = [];

        foreach (['title_image', 'images'] as $key) {
            $field = $s->find('fields', $key);

            foreach ($field === null ? [] : ($values[$field] ?? []) as $value) {
                if (preg_match('~(\d+)~', (string) $value, $m) === 1) {
                    $ids[(int) $m[1]] = true;
                }
            }
        }

        $out = [];

        foreach (array_keys($ids) as $media) {
            $url = wp_get_attachment_url($media);

            if (is_string($url) && $url !== '') {
                $out[] = set_url_scheme($url, 'https');
            }
        }

        return $out;
    }

    // ── Numbers: a unit value through the modeller, a money part by its amount, else the number itself ──

    /**
     * @param array<int, array<int, list<string>>> $records
     * @param list<int>                             $fields
     * @return array<int, array<int, float>>
     */
    public function numbers(array $records, array $fields): array
    {
        $door   = ModelDoor::shared();
        $unit   = $this->ask(fn (): array => $door->amountFields($fields));
        $out    = $unit === [] || $records === [] ? [] : $this->ask(fn (): array => $door->amountsOf(array_keys($records), $unit));
        $amount = $this->roles()->find('fields', 'money_amount');
        $parts  = [];

        foreach (array_diff($fields, $unit) as $field) {
            $money = $this->isMoney($field);

            foreach ($records as $id => $values) {
                $raw = \Taxmod\Core\Renderer\DecimalText::typed((string) ($values[$field][0] ?? ''));

                if ($raw === null) {
                    continue;
                }

                if ($money) {
                    $parts[$id][$field] = (int) $raw;
                } else {
                    $out[$id][$field] = (float) $raw;
                }
            }
        }

        if ($amount !== null && $parts !== []) {
            $read = $this->valuesOf(array_values(array_unique(array_merge(...array_map('array_values', array_values($parts))))));

            foreach ($parts as $id => $byField) {
                foreach ($byField as $field => $part) {
                    $value = \Taxmod\Core\Renderer\DecimalText::typed((string) ($read[$part][$amount][0] ?? ''));

                    if ($value !== null) {
                        $out[$id][$field] = (float) $value;
                    }
                }
            }
        }

        return $out;
    }

    /** A field whose value is a money part (amount and currency, the node «Geldbetrag»). */
    private function isMoney(int $field): bool
    {
        $money = $this->roles()->find('nodes', 'money');

        return $money !== null && $this->roles()->find('fields', 'money_amount') !== null && ModelDoor::shared()->targetOf($field) === $money;
    }

    /**
     * A number into its field, in the form the field holds (D-1656): a unit value gets its one part (key «0» = the part the record
     * holds or a new one) with the number, the unit the role names (unit_piece for the count, currency_default — Euro — for
     * price and postage; «Geldbetrag» is a unit value too) and no prefix; a plain field the number itself.
     */
    public function putNumber(int $record, int $field, float $value, string $unitRole): void
    {
        $door   = ModelDoor::shared();
        $s      = $this->roles();
        $number = number_format($value, 2, '.', '');

        if ($this->ask(fn (): array => $door->amountFields([$field])) !== []) {
            [$numberField, $unitField, $prefixField] = $this->ask(fn (): array => $door->unitValueFields());
            $unit = $s->find('values', $unitRole);

            if ($unit === null) {
                throw SalesError::fromModel('The structure names no unit «' . $unitRole . '» for an offer number.');
            }

            $part = [(string) $numberField => $number, (string) $unitField => (string) $unit];

            if ($prefixField > 0) {
                $part[(string) $prefixField] = '';
            }

            $put = ['0' => $part];
        } else {
            $put = $number;
        }

        $this->write([['op' => 'set_values', 'record' => (string) $record, 'values' => [(string) $field => $put]]]);
    }

    /** @return list<int> the fields edited on the offer's form */
    private function editable(): array
    {
        $s = $this->roles();

        return array_values(array_filter([$s->field('label'), (int) $s->find('fields', 'offer_channel'), $s->field('offer_material'), $s->field('offer_count'), $s->field('offer_price'), $this->field('offer_methods') > 0 ? 0 : $s->field('offer_postage'), $this->field('offer_methods'), (int) $s->find('fields', 'offer_category'), $s->field('offer_text')]));
    }

    /** A role's field id, 0 for an optional one not set on this site. */
    private function field(string $role): int
    {
        return (int) $this->roles()->find('fields', $role);
    }

    private function guard(): void
    {
        if (! $this->canOffer()) {
            throw SalesError::noOfferModel();
        }
    }

    /**
     * @param list<int> $records
     * @return array<int, array<int, list<string>>>
     */
    private function valuesOf(array $records): array
    {
        $records = array_values(array_filter($records));

        return $records === [] ? [] : $this->ask(fn (): array => ModelDoor::shared()->valuesOf($records));
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @return array<string, mixed>
     */
    private function write(array $changes): array
    {
        delete_transient(Plugin::SHOP_CATALOG);

        return $this->ask(fn (): array => ModelDoor::shared()->write($changes));
    }

    /**
     * @param callable(): array<mixed> $read
     * @return array<mixed>
     */
    private function ask(callable $read): array
    {
        try {
            return $read();
        } catch (ModelDoorRefused $refused) {
            throw SalesError::fromModel($refused->getMessage());
        }
    }
}
