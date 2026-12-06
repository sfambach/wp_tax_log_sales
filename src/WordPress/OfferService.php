<?php declare(strict_types=1);

namespace TaxmodSales\WordPress;

use Taxmod\Core\Exception\ModelDoorRefused;
use Taxmod\Core\Role\RoleMap;
use Taxmod\WordPress\ModelDoor;
use TaxmodSales\Core\Offer;
use TaxmodSales\Core\Offers;
use TaxmodSales\Core\OfferText;
use TaxmodSales\Core\Sales;
use TaxmodSales\Core\SalesError;

/**
 * The offers (INF-074, D-976, D-977): create one for a material and fill it from his standard texts, keep it, and take it
 * through eBay — prepare, list, end, take back (D-1611). The process is the sales module's (D-1632); eBay is asked through
 * the eBay module's filters, the model through the modeller's door.
 */
final class OfferService
{
    /** The eBay module's listing (wp_tax_api_ebay, `TaxEbay\WordPress\Listings`). */
    public const READY = 'taxmod_ebay_listing_ready';
    public const CHECK = 'taxmod_ebay_listing_check';
    public const PREPARE = 'taxmod_ebay_listing_prepare';
    public const PUBLISH = 'taxmod_ebay_listing_publish';
    public const END = 'taxmod_ebay_listing_end';
    public const DELETE = 'taxmod_ebay_listing_delete';

    /** The defaults of a new offer: postage of a board with tracking (D-984) and his packing estimate (2026-12-04). */
    public const DEFAULTS = 'taxmod_sales_offer_defaults';
    /** D-1425: the frozen calculation of a built board at the stock; Fertigung: what the consumables cover (Stefan 06.12.). */
    private const COST_BREAKDOWN = 'taxmod_stock_cost_breakdown';
    private const CONSUMABLES = 'taxmod_manufacturing_consumables';
    private const POSTAGE = 2.90;
    private const PACKING = 0.15;
    private const MARKUP = 1.00;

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

    /** '' when the eBay module can list, else why not. */
    public function channelNotReady(): string
    {
        if (! has_filter(self::PREPARE)) {
            return SalesError::noChannel()->getMessage();
        }

        $why = apply_filters(self::READY, null);

        return is_string($why) ? $why : '';
    }

    /** @return array{postage: float, packing: float, markup: float} */
    public static function defaults(): array
    {
        $stored = get_option(self::DEFAULTS, []);
        $stored = is_array($stored) ? $stored : [];

        return [
            'postage' => is_numeric($stored['postage'] ?? null) ? (float) $stored['postage'] : self::POSTAGE,
            'packing' => is_numeric($stored['packing'] ?? null) ? (float) $stored['packing'] : self::PACKING,
            'markup'  => is_numeric($stored['markup'] ?? null) ? (float) $stored['markup'] : self::MARKUP,
        ];
    }

    public static function saveDefaults(float $postage, float $packing, float $markup): void
    {
        update_option(self::DEFAULTS, ['postage' => max(0.0, $postage), 'packing' => max(0.0, $packing), 'markup' => max(0.0, $markup)], false);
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

        return $this->offers = Offers::of($this->field(...), $records, $this->numbers($records, [$s->field('offer_count'), $s->field('offer_price'), $s->field('offer_postage')]));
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

    // ── Standard texts ──

    public function blockNode(): int
    {
        return $this->roles()->node('offer_block');
    }

    /** @return list<string> */
    public function blocks(): array
    {
        $this->guard();
        $s = $this->roles();

        return Offers::blocks($this->field(...), $this->ask(fn (): array => ModelDoor::shared()->records($s->node('offer_block'))));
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
        $price  = OfferText::suggestedPrice($this->unitCost($material), $d['packing'], $d['markup'], $this->consumables($material) ?? 0.0);
        $text   = $this->compose($material, $title, $count, $price, $d['postage']);

        $id = 0;
        ModelDoor::inAct(function () use ($s, $material, $title, $text, $count, $d, $price, &$id): void {
            $answer = $this->write([
                ['op' => 'create_record', 'ref' => 'offer', 'node' => (string) $s->node('offer')],
                ['op' => 'set_values', 'record' => '@offer', 'values' => [
                    (string) $s->field('label')          => $title,
                    (string) $s->field('offer_material') => (string) $material,
                    (string) $s->field('offer_text')     => $text,
                ]],
            ]);
            $id = (int) ($answer['refs']['offer'] ?? 0);

            if ($id > 0) {
                $this->putNumber($id, $s->field('offer_count'), $count, 'unit_piece');
                $this->putNumber($id, $s->field('offer_postage'), $d['postage'], 'currency_default');

                if ($price !== null) {
                    $this->putNumber($id, $s->field('offer_price'), $price, 'currency_default');
                }
            }
        });
        $this->offers = null;

        return $id;
    }

    /** Fills the text again from the standard texts and the offer's facts (price and postage as they stand now). */
    public function refill(int $id): void
    {
        $offer = $this->offer($id);

        if ($offer->material === null) {
            throw SalesError::offerIncomplete('material');
        }

        $text = $this->compose($offer->material, $offer->title, $offer->count, $offer->price, $offer->postage);
        $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => [(string) $this->roles()->field('offer_text') => $text]]]);
        $this->offers = null;
    }

    /**
     * The modeller's own controls for the offer's fields, the material chosen with its record choice (D-1250), each under the
     * field's own name from the field catalogue (Stefan 05.12.: «man weiß nicht, woher die Werte kommen»).
     *
     * @return list<array{label: string, control: string}>
     */
    public function controls(int $id, string $formId): array
    {
        $s        = $this->roles();
        $door     = ModelDoor::shared();
        $controls = $door->controls($s->node('offer'), $this->editable(), 'offer_fields', $formId, $id);
        $names    = $this->ask(fn (): array => $door->fields($s->node('offer')));
        $rows     = [];

        foreach ($this->editable() as $field) {
            if (isset($controls[$field])) {
                $rows[] = ['label' => (string) ($names[$field]['name'] ?? ''), 'control' => (string) $controls[$field]];
            }
        }

        return $rows;
    }

    /** @param array<int|string, mixed> $submitted `$_POST['offer']` */
    public function save(int $id, array $submitted): void
    {
        $this->offer($id);
        $s     = $this->roles();
        $typed = $this->ask(fn (): array => ModelDoor::shared()->typed($s->node('offer'), $submitted));
        $keep  = array_intersect_key($typed, array_flip($this->editable()));

        if ($keep !== []) {
            $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => array_map(static fn (mixed $v): mixed => is_array($v) ? $v : (string) $v, $keep)]]);
        }

        $this->offers = null;
    }

    /** Only a draft goes; a prepared or listed offer is taken back at eBay first (D-1611). */
    public function remove(int $id): void
    {
        $offer = $this->offer($id);

        if ($offer->state() !== Offer::DRAFT) {
            throw SalesError::offerState($offer->state());
        }

        $this->write([['op' => 'remove_record', 'record' => (string) $id]]);
        $this->offers = null;
    }

    /** @return list<string> the parts eBay would refuse (D-1690) */
    public function offending(Offer $offer): array
    {
        $found = apply_filters(self::CHECK, null, ['text' => $offer->title . "\n" . $offer->text]);

        return is_array($found) ? array_values(array_map('strval', $found)) : [];
    }

    // ── eBay (D-977) ──

    /** Item and offer at eBay, unpublished — or, while listed, the listing brought up to date. */
    public function prepare(int $id): void
    {
        $offer = $this->offer($id);

        if ($offer->missing() !== []) {
            throw SalesError::offerIncomplete(implode(', ', $offer->missing()));
        }

        $answer = $this->channel(self::PREPARE, [
            'record'   => $offer->id,
            'title'    => $offer->title,
            'text'     => $offer->text,
            'quantity' => (int) floor($offer->count),
            'price'    => $offer->price,
            'postage'  => $offer->postage,
            'images'   => $this->images((int) $offer->material),
            'category' => $offer->category,
        ]);
        $s = $this->roles();
        $category = $s->find('fields', 'offer_category');
        $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => [
            (string) $s->field('offer_ebay_offer') => (string) ($answer['offer_id'] ?? ''),
        ] + ($category === null ? [] : [(string) $category => (string) ($answer['category'] ?? $offer->category)])]]);
        $this->offers = null;
    }

    public function publish(int $id): string
    {
        $offer = $this->offer($id);

        if ($offer->state() !== Offer::PREPARED) {
            throw SalesError::offerState($offer->state());
        }

        $listing = (string) ($this->channel(self::PUBLISH, ['offer_id' => $offer->ebayOffer])['listing_id'] ?? '');
        $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => [(string) $this->roles()->field('offer_listing') => $listing]]]);
        $this->offers = null;

        return $listing;
    }

    /** D-1611: the listing ends, the offer stays prepared and can go live again. */
    public function end(int $id): void
    {
        $offer = $this->offer($id);

        if ($offer->state() !== Offer::LISTED) {
            throw SalesError::offerState($offer->state());
        }

        $this->channel(self::END, ['offer_id' => $offer->ebayOffer]);
        $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => [(string) $this->roles()->field('offer_listing') => '']]]);
        $this->offers = null;
    }

    /** D-1611: a prepared offer taken back at eBay; the record is a draft again. */
    public function withdraw(int $id): void
    {
        $offer = $this->offer($id);

        if ($offer->state() !== Offer::PREPARED) {
            throw SalesError::offerState($offer->state());
        }

        $this->channel(self::DELETE, ['offer_id' => $offer->ebayOffer, 'record' => $offer->id]);
        $this->write([['op' => 'set_values', 'record' => (string) $id, 'values' => [(string) $this->roles()->field('offer_ebay_offer') => '']]]);
        $this->offers = null;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function channel(string $filter, array $args): array
    {
        if (! has_filter($filter)) {
            throw SalesError::noChannel();
        }

        $answer = apply_filters($filter, null, $args);

        if ($answer instanceof \WP_Error) {
            throw SalesError::fromChannel($answer->get_error_message());
        }

        if ($answer === null) {
            throw SalesError::noChannel();
        }

        return is_array($answer) ? $answer : [];
    }

    // ── The facts of a text ──

    /** The text from the standard texts, filled with what the model knows of the material. */
    private function compose(int $material, string $title, float $count, ?float $price, ?float $postage): string
    {
        [$description, $project, $repository] = $this->origin($material);

        return OfferText::compose($this->blocks(), OfferText::values($title, $description, $project, $repository, $count, $price, $postage, $this->unitCost($material), self::defaults()['packing'],
            $this->consumables($material), self::consumablesContents()));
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
     * The material's cost per piece (his rule: name the real costs): the mean landed price of the purchases its lots in stock
     * came from. Null when none is known.
     */
    private function unitCost(int $material): ?float
    {
        $s = $this->roles();

        foreach (['lot_purchase', 'purchase_landed_price'] as $key) {
            if ($s->find('fields', $key) === null) {
                return null;
            }
        }

        $lots      = has_filter(SalesService::LOTS_OF) ? apply_filters(SalesService::LOTS_OF, null, ['materials' => [$material]]) : null;
        $lots      = is_array($lots) ? array_map('intval', array_keys((array) ($lots[$material] ?? []))) : [];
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
    private function numbers(array $records, array $fields): array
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
    private function putNumber(int $record, int $field, float $value, string $unitRole): void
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

        return array_values(array_filter([$s->field('label'), $s->field('offer_material'), $s->field('offer_count'), $s->field('offer_price'), $s->field('offer_postage'), (int) $s->find('fields', 'offer_category'), $s->field('offer_text')]));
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
