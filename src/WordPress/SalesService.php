<?php declare(strict_types=1);

namespace TaxmodSales\WordPress;

use Taxmod\Core\Role\RoleMap;
use Taxmod\WordPress\ModelDoor;

use TaxmodSales\Core\BookingPlan;
use TaxmodSales\Core\Instructions;
use TaxmodSales\Core\PackingLine;
use TaxmodSales\Core\Profit;
use TaxmodSales\Core\Provision;
use TaxmodSales\Core\Sale;
use TaxmodSales\Core\Sales;
use TaxmodSales\Core\SalesError;
use TaxmodSales\Core\SoldItem;
use TaxmodSales\Core\Stage;
use TaxmodSales\WordPress\Admin\SettingsTab;
use Taxmod\Core\Exception\ModelDoorRefused;

/**
 * What the sales page asks and does: the sales as the model holds them, a material for an item, and a sale's booking — always
 * through the modeller's door (R2) and the stock module's booking filters (D-1260), never past them.
 */
final class SalesService
{
    /** The module's own id table before the role table (D-1394); handed to the modeller once, then gone. */
    public const STRUCTURE = 'taxmod_sales_structure';

    /** The stock module's bookings (wp_tax_stock): the lots of materials, a recorded lot, a goods issue for a sale. */
    public const LOTS_OF = 'taxmod_stock_lots_of';
    /** N22a: the eBay module's fees by order id (read only). */
    public const EBAY_FEES = 'taxmod_ebay_order_fees';
    public const BOOK_BACKFILL = 'taxmod_stock_book_backfill';
    /** Stefan 20.12.2026: sales from this day on are booked only from stock; older ones may still be recorded (D-1260). */
    public const RECORD_UNTIL = '2026-12-20';
    /** Stefan 20.12.2026: the stock's recordings of sales, and one given real stock (wp_tax_stock ≥ the release with them). */
    public const RECORDED_LOTS   = 'taxmod_stock_recorded_lots';
    public const REBOOK_RECORDED = 'taxmod_stock_rebook_recorded';
    public const BOOK_SALE = 'taxmod_stock_book_sale';
    /** D-1728: the purchase price per piece of lots, for the profit of a sale (N22). */
    public const LOT_PRICES = 'taxmod_stock_lot_prices';
    public const CANCEL_SALE = 'taxmod_stock_cancel_sale';

    /**
     * Stefan 28.12.2026: fired after «Übergeben» moved sales from «Packen» to «Unterwegs» (stock already issued), with their ids and
     * a list of ['sale' => id, 'number' => order number, 'platform' => name] — a channel module tells its platform the parcel is on
     * its way (eBay: tracking number and carrier).
     */
    public const HANDED_OVER = 'taxmod_sales_handed_over';

    /** D-1528 (Etappe 2): where things lie free, the pick into a box and its taking back, the places of a function. */
    public const PLACES_OF = 'taxmod_stock_places_of';
    public const BOOK_PICK = 'taxmod_stock_book_pick';
    public const CANCEL_PICK = 'taxmod_stock_cancel_pick';
    public const PLACES_WITH_FUNCTION = 'taxmod_stock_places_with_function';

    /** The eBay module's own stage notes (D-985), read only until carried over into the sales (D-1528). */
    public const EBAY_STAGES = 'taxmod_ebay_stages';

    /** Set once the eBay page's stages are written into the sales' field. */
    public const CARRIED_OVER = 'taxmod_sales_stages_carried_over';

    /** The counts of the stages, for the navigation, which must not read every sale on every admin page (CD-7). */
    public const STAGE_COUNTS = 'taxmod_sales_stage_counts';

    /** The sales not delivered yet, stage and day each, for the cockpit's «outbound overdue» without reading the model. */
    public const OPEN_SALES = 'taxmod_sales_open_days';

    /** @var list<Sale>|null */
    private ?array $sales = null;


    /** Where the sales live in the model: the modeller's one role table (D-1394). */
    public function roles(): RoleMap
    {
        return ModelDoor::roles();
    }

    /** @return list<string> the required roles of this module not set on this site, e.g. «fields.item_material» */
    public function missingRoles(): array
    {
        return array_values(array_map(static fn (array $role): string => $role['group'] . '.' . $role['key'],
            array_filter(ModelDoor::missingRoles(), static fn (array $role): bool => $role['module'] === Plugin::ROLE_MODULE)));
    }

    /**
     * D-1394: the module's own id table goes into the role table once; nothing set there is overwritten. With no conflict the
     * own table is deleted, with one it stays and the conflict goes to the log.
     */
    public static function handOverStructure(): void
    {
        self::adoptBundledRoles();
        $stored = get_option(self::STRUCTURE);

        if (! is_array($stored)) {
            return;
        }

        $conflicts = ModelDoor::adoptRoles($stored);

        if ($conflicts !== []) {
            error_log('Taxmod Sales: roles set differently in the modeller: ' . wp_json_encode($conflicts));

            return;
        }

        delete_option(self::STRUCTURE);
    }

    /** The roles of fambach.net this release brings (D-1618: the packaging), taken over once per release; nothing set is overwritten. */
    public const ROLES_ADOPTED = 'taxmod_sales_roles_adopted';

    private static function adoptBundledRoles(): void
    {
        $file = dirname(__DIR__, 2) . '/roles-live.json';

        if (get_option(self::ROLES_ADOPTED) === Plugin::VERSION || ! is_readable($file)) {
            return;
        }

        $roles     = json_decode((string) file_get_contents($file), true);
        $conflicts = is_array($roles) ? ModelDoor::adoptRoles($roles) : [];

        if ($conflicts !== []) {
            error_log('Taxmod Sales: bundled roles set differently in the modeller: ' . wp_json_encode($conflicts));
        }

        update_option(self::ROLES_ADOPTED, Plugin::VERSION, false);
    }

    /** @return list<Sale> newest first; one read of each node per request */
    public function sales(): array
    {
        $s = $this->roles();

        if ($this->sales !== null) {
            return $this->sales;
        }

        $values = [];

        foreach (Stage::ALL as $stage) {
            $id = $s->find('values', $stage);

            if ($id !== null) {
                $values[$id] = $stage;
            }
        }

        $carried = (bool) get_option(self::CARRIED_OVER, false);
        $ebay    = [];

        foreach ($carried ? [] : (array) get_option(self::EBAY_STAGES, []) as $order => $note) {
            if (is_array($note) && is_string($note['stage'] ?? null)) {
                $ebay[(string) $order] = $note['stage'];
            }
        }

        $this->sales = Sales::of($s->field(...), $this->modelRecords($s->node('sale')), $this->modelRecords($s->node('sold_item')),
            $this->canStage() ? $s->field('sale_stage') : null, $values, $ebay, $this->packingOfSales());
        set_transient(self::STAGE_COUNTS, Stage::counts($this->sales), DAY_IN_SECONDS);
        set_transient(self::OPEN_SALES, Stage::open($this->sales), WEEK_IN_SECONDS);

        return $this->sales;
    }

    /** N22: whether the model names a sale's money (all profit roles set). */
    public function canShowProfit(): bool
    {
        foreach (Sales::PROFIT_ROLES['fields'] as $key) {
            if ($this->roles()->find('fields', $key) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * N22 (2.0, provisional): the profit of these sales — their money parts and their items' prices in one read each, the purchase
     * price of the lots they left from the stock module (D-1728). A fixed number of reads, whatever the number of sales (CD-7).
     *
     * @param list<Sale> $sales
     * @return array<int, Profit> sale id → its profit; empty while the model lacks a role
     */
    public function profitsOf(array $sales): array
    {
        if ($sales === [] || ! $this->canShowProfit()) {
            return [];
        }

        $s       = $this->roles();
        $keys    = array_values(array_diff(Sales::PROFIT_ROLES['fields'], ['item_price']));
        $fields  = array_map(static fn (string $key): int => $s->field($key), $keys);
        $offers  = new OfferService();
        $money   = $offers->numbers($this->modelValuesOf(array_map(static fn (Sale $sale): int => $sale->id, $sales)), $fields);
        $itemIds = array_merge([], ...array_map(static fn (Sale $sale): array => array_map(static fn (SoldItem $item): int => $item->id, $sale->items), $sales));
        $prices  = $offers->numbers($this->modelValuesOf($itemIds), [$s->field('item_price')]);
        $lots    = array_values(array_unique(array_filter(array_merge([], ...array_map(static fn (Sale $sale): array => array_map(static fn (SoldItem $item): ?int => $item->lot, $sale->items), $sales)))));
        $packing = $this->canPack() ? $this->packingPrices($sales) : null;
        $costs   = $lots === [] ? [] : apply_filters(self::LOT_PRICES, null, ['lots' => $lots]);
        $costs   = is_array($costs) ? $costs : [];
        $out     = [];

        foreach ($sales as $sale) {
            $amounts = [];

            foreach ($keys as $i => $key) {
                if (isset($money[$sale->id][$fields[$i]])) {
                    $amounts[$key] = $money[$sale->id][$fields[$i]];
                }
            }

            $out[$sale->id] = Profit::of($amounts, array_map(static fn (SoldItem $item): array => [
                'count' => $item->count,
                'price' => $prices[$item->id][$s->field('item_price')] ?? null,
                'cost'  => $item->lot !== null && is_numeric($costs[$item->lot] ?? null) ? (float) $costs[$item->lot] : null,
            ], $sale->items), $packing === null ? null : array_map(static fn (PackingLine $line): array => [
                'count' => $line->count,
                'cost'  => $packing[$line->material] ?? null,
            ], $sale->packing));
        }

        return $out;
    }

    /**
     * N22b: the purchase price per piece of every packaging material these sales use — the lot the stock would take first
     * (`taxmod_stock_lots_of`, free first, oldest first) priced by `taxmod_stock_lot_prices`. Two reads from the stock. A
     * material without stock left has no price here; its sale then says «packaging missing».
     *
     * @param list<Sale> $sales
     * @return array<int, float> material → € per piece
     */
    private function packingPrices(array $sales): array
    {
        $materials = array_values(array_unique(array_filter(array_merge([], ...array_map(static fn (Sale $sale): array => array_map(static fn (PackingLine $line): int => $line->material, $sale->packing), $sales)))));

        if ($materials === []) {
            return [];
        }

        $lotsOf = apply_filters(self::LOTS_OF, null, ['materials' => $materials]);
        $first  = [];

        foreach (is_array($lotsOf) ? $lotsOf : [] as $material => $lots) {
            if (is_array($lots) && $lots !== []) {
                $first[(int) $material] = (int) array_key_first($lots);
            }
        }

        $prices = $first === [] ? [] : apply_filters(self::LOT_PRICES, null, ['lots' => array_values(array_unique($first))]);
        $out    = [];

        foreach ($first as $material => $lot) {
            if (is_array($prices) && is_numeric($prices[$lot] ?? null)) {
                $out[$material] = (float) $prices[$lot];
            }
        }

        return $out;
    }

    /**
     * N22a (2.0, provisional): fills «Gebühren» of the sales that hold none from what eBay charged for their order (the external
     * number). dry_run: only the list. A sale that has a fee keeps it; a sale eBay does not know stays empty. One act, one undo.
     *
     * @return array{asked: int, filled: list<array{sale: int, number: string, fee: float}>, written: bool}|\WP_Error
     */
    public function feesFromEbay(bool $dryRun): array|\WP_Error
    {
        if (! $this->canShowProfit() || ! has_filter(self::EBAY_FEES)) {
            return new \WP_Error('taxmod_sales_no_fees', 'The sale\'s money roles or the eBay module (taxmod_ebay_order_fees) are not there.');
        }

        $s      = $this->roles();
        $field  = $s->field('sale_fees');
        $sales  = $this->sales();
        $offers = new OfferService();
        $known  = $offers->numbers($this->modelValuesOf(array_map(static fn (Sale $sale): int => $sale->id, $sales)), [$field]);
        $open   = [];

        foreach ($sales as $sale) {
            if (! isset($known[$sale->id][$field]) && trim($sale->number) !== '') {
                $open[trim($sale->number)] = $sale->id;
            }
        }

        $fees = $open === [] ? [] : apply_filters(self::EBAY_FEES, null, ['orders' => array_keys($open)]);

        if ($fees instanceof \WP_Error) {
            return $fees;
        }

        $filled = [];

        foreach (is_array($fees) ? $fees : [] as $number => $fee) {
            if (isset($open[(string) $number]) && is_numeric($fee)) {
                $filled[] = ['sale' => $open[(string) $number], 'number' => (string) $number, 'fee' => round((float) $fee, 2)];
            }
        }

        if (! $dryRun && $filled !== []) {
            ModelDoor::inAct(static function () use ($filled, $field, $offers): void {
                foreach ($filled as $row) {
                    $offers->putNumber($row['sale'], $field, $row['fee'], 'currency_default');
                }
            });
            $this->sales = null;
        }

        return ['asked' => count($open), 'filled' => $filled, 'written' => ! $dryRun && $filled !== []];
    }

    /** D-1690: whether the model names where a sold item's instructions live (revision, board, project, posts). */
    public function canFindInstructions(): bool
    {
        $s = $this->roles();

        foreach (Sales::INSTRUCTION_ROLES['fields'] as $key) {
            if ($s->find('fields', $key) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * D-1690 (Idealbild P2): the instructions of these sales' items — published posts of this site only, so a draft never
     * reaches a buyer. A fixed number of reads, whatever the number of sales (CD-7).
     *
     * @param list<string> $numbers sale numbers, e.g. eBay order ids
     * @return array<string, list<array{item: string, addresses: list<string>}>> sale number → its items with instructions
     */
    public function instructionsOf(array $numbers): array
    {
        if ($numbers === [] || ! $this->canFindInstructions()) {
            return [];
        }

        $s     = $this->roles();
        $sales = array_values(array_filter($this->sales(), static fn (Sale $sale): bool => in_array($sale->number, $numbers, true)));
        $items = $this->modelValuesOf(array_merge([], ...array_map(static fn (Sale $sale): array => array_map(static fn (SoldItem $item): int => $item->id, $sale->items), $sales)));
        $material = [];
        $project  = [];

        foreach ($items as $item => $values) {
            $material[$item] = (int) ($values[$s->field('item_material')][0] ?? 0);
            $project[$item]  = (int) ($values[$s->field('item_project')][0] ?? 0);
        }

        $material  = array_filter($material);
        $project   = array_filter($project);
        $revision  = [];

        foreach ($this->modelValuesOf(array_values(array_unique($material))) as $thing => $values) {
            $of = (int) ($values[$s->field('assembled_revision')][0] ?? $values[$s->field('bare_board_revision')][0] ?? 0);

            if ($of > 0) {
                $revision[$thing] = $of;
            }
        }

        $board  = $this->ownersOf(array_values(array_unique($revision)), $s->field('board_revisions'));
        $owner  = $this->ownersOf(array_values(array_unique($board)), $s->field('project_boards'));
        $levels = array_values(array_unique(array_merge(array_values($revision), array_values($board), array_values($owner), array_values($project))));
        $media  = [];

        foreach ($this->modelValuesOf($levels) as $level => $values) {
            foreach ($values[$s->field('posts')] ?? [] as $medium) {
                $media[$level][] = (int) $medium;
            }
        }

        $address = [];

        foreach ($this->modelValuesOf(array_values(array_unique(array_merge([], ...array_values($media ?: [[]]))))) as $medium => $values) {
            $address[$medium] = trim((string) ($values[$s->field('post_address')][0] ?? ''));
        }

        $posts = array_map(static fn (array $ids): array => array_values(array_filter(array_map(static fn (int $id): string => $address[$id] ?? '', $ids))), $media);

        return Instructions::bySale($sales, $numbers, Instructions::of($material, $project, $revision, $board, $owner, $posts, self::isPublishedPost(...)));
    }

    /**
     * The record each of these records belongs to through `$relation` (a revision's board, a board's project) — one query for
     * the referrers and one for their values. Where several hold it, the oldest wins, so the answer does not move.
     *
     * @param list<int> $records
     * @return array<int, int> record → its owner
     */
    private function ownersOf(array $records, int $relation): array
    {
        $holders = $records === [] ? [] : $this->modelAsk(fn (): array => ModelDoor::shared()->referrers($records, $relation));
        $out     = [];

        foreach ($this->modelValuesOf($holders) as $holder => $values) {
            foreach ($values[$relation] ?? [] as $held) {
                $out[(int) $held] = min($out[(int) $held] ?? PHP_INT_MAX, (int) $holder);
            }
        }

        return array_intersect_key($out, array_flip($records));
    }

    /** Idealbild P2 (verkauf.md §5: «Beitragsadresse nur, wenn veröffentlicht»): a published post or page of this site. */
    private static function isPublishedPost(string $address): bool
    {
        if (wp_parse_url($address, PHP_URL_HOST) !== wp_parse_url(home_url('/'), PHP_URL_HOST)) {
            return false;
        }

        $post = url_to_postid($address);

        return $post > 0 && get_post_status($post) === 'publish';
    }

    /** D-1618: whether the model has a sale's packaging (list, line node, material and quantity). */
    /** Shop S2: the Versand module's size class proposal for a parcel. */
    public const SIZE_SUGGEST = 'taxmod_shipping_size_class_suggest';

    /** Shop S2: whether the size class can be confirmed at «Packen» (fields at the sale, the Versand module's classes). */
    public function canSize(): bool
    {
        $s = $this->roles();

        return $s->find('fields', 'sale_size_class') !== null && $s->find('fields', 'sale_size_suggested') !== null && has_filter(self::SIZE_SUGGEST);
    }

    /**
     * The classes and the proposal for one sale: its items with a material, the quantities sold (packaging lines aside).
     *
     * @return array{classes: array<int, string>, suggested: int}
     */
    public function sizeChoice(Sale $sale): array
    {
        $items  = array_values(array_map(static fn ($item): array => [(int) $item->material, $item->count], array_filter($sale->items, static fn ($item): bool => $item->material !== null)));
        $answer = apply_filters(self::SIZE_SUGGEST, null, ['items' => $items]);

        return is_array($answer)
            ? ['classes' => array_map('strval', (array) ($answer['classes'] ?? [])), 'suggested' => (int) ($answer['class'] ?? 0)]
            : ['classes' => [], 'suggested' => 0];
    }

    /**
     * The size class confirmed and proposed of each sale, one read for all (CD-7).
     *
     * @param list<Sale> $sales
     * @return array<int, array{chosen: int, suggested: int}>
     */
    public function sizesOf(array $sales): array
    {
        if (! $this->canSize() || $sales === []) {
            return [];
        }

        $s      = $this->roles();
        $values = $this->modelValuesOf(array_map(static fn (Sale $sale): int => $sale->id, $sales));
        $out    = [];

        foreach ($values as $id => $fields) {
            $out[(int) $id] = ['chosen' => (int) ($fields[$s->field('sale_size_class')][0] ?? 0), 'suggested' => (int) ($fields[$s->field('sale_size_suggested')][0] ?? 0)];
        }

        return $out;
    }

    /**
     * Confirms the size class at «Packen» (Shop-Konzept: «beim Packen tatsächliche Klasse bestätigen; Abweichungen werden
     * ausgewertet»): the class chosen and the proposal of now, one act; 0 empties both (D-1611, the way back).
     */
    public function setSize(int $saleId, int $class): void
    {
        $sale = $this->sale($saleId);
        $s    = $this->roles();

        if (! $this->canSize()) {
            throw SalesError::noPackingModel();
        }

        $choice    = $class > 0 ? $this->sizeChoice($sale) : ['classes' => [], 'suggested' => 0];
        $suggested = $choice['suggested'];

        if ($class > 0 && ! isset($choice['classes'][$class])) {
            throw SalesError::nothingChosen();
        }

        $this->modelWrite([['op' => 'set_values', 'record' => (string) $saleId, 'values' => [
            (string) $s->field('sale_size_class')     => $class > 0 ? (string) $class : '',
            (string) $s->field('sale_size_suggested') => $suggested > 0 ? (string) $suggested : '',
        ]]]);
    }

    /** 2.0 G4: the Versand module asks a sale's shipping method here: `apply_filters(SALE_METHOD, 0, $sale)` → method id or 0. */
    public const SALE_METHOD = 'taxmod_sales_shipping_method';

    /** 2.0 G4: the eBay module's service code of an order it still lists as open, `apply_filters(EBAY_SERVICE, '', $orderId)`. */
    public const EBAY_SERVICE = 'taxmod_ebay_order_service';

    /** 2.0 G4: the Versand module's method of an eBay service code, `apply_filters(METHOD_OF_SERVICE, 0, $code)`. */
    public const METHOD_OF_SERVICE = 'taxmod_shipping_method_of_service';

    /** 2.0 G4: whether a sale's shipping method can be chosen (the field at the sale, the Versand module's methods). */
    public function canMethod(): bool
    {
        return $this->roles()->find('fields', 'sale_shipping_method') !== null && has_filter(OfferService::SHIPPING_METHODS);
    }

    /** @var array<int, string>|null */
    private ?array $methodNames = null;

    /** @return array<int, string> the Versand module's shipping methods, id → name with today's postage */
    public function methodNames(): array
    {
        if ($this->methodNames !== null) {
            return $this->methodNames;
        }

        $names = [];

        foreach ((array) apply_filters(OfferService::SHIPPING_METHODS, null, []) as $method) {
            if (is_array($method) && (int) ($method['id'] ?? 0) > 0) {
                $price                        = $method['price'] ?? null;
                $names[(int) $method['id']] = (string) ($method['name'] ?? '') . (is_numeric($price) ? ' (' . \Taxmod\WordPress\Admin\ListPage::money((float) $price) . ')' : '');
            }
        }

        return $this->methodNames = $names;
    }

    /**
     * The shipping method of each sale, one read for all (CD-7): the one chosen, and for a sale from eBay without one the method
     * of the service the buyer took (only while the eBay module still lists the order as open; nothing is asked of eBay here).
     *
     * @param list<Sale> $sales
     * @return array<int, array{chosen: int, ebay: int}>
     */
    public function methodsOf(array $sales): array
    {
        if (! $this->canMethod() || $sales === []) {
            return [];
        }

        $field  = $this->roles()->field('sale_shipping_method');
        $values = $this->modelValuesOf(array_map(static fn (Sale $sale): int => $sale->id, $sales));
        $out    = [];

        foreach ($sales as $sale) {
            $chosen         = (int) (($values[$sale->id] ?? [])[$field][0] ?? 0);
            $out[$sale->id] = ['chosen' => $chosen, 'ebay' => $chosen > 0 ? 0 : $this->ebayMethod($sale)];
        }

        return $out;
    }

    /** The shipping method of one sale: the one chosen, else eBay's; 0 for none. */
    public function methodOf(int $saleId): int
    {
        try {
            $sale = $this->sale($saleId);
        } catch (SalesError) {
            return 0;
        }

        $method = $this->methodsOf([$sale])[$saleId] ?? ['chosen' => 0, 'ebay' => 0];

        return $method['chosen'] > 0 ? $method['chosen'] : $method['ebay'];
    }

    private function ebayMethod(Sale $sale): int
    {
        if (strtolower($sale->platform) !== Sales::EBAY || ! has_filter(self::EBAY_SERVICE)) {
            return 0;
        }

        $service = apply_filters(self::EBAY_SERVICE, '', $sale->number);

        return is_string($service) && $service !== '' ? absint(apply_filters(self::METHOD_OF_SERVICE, 0, $service)) : 0;
    }

    /** 2.0 G4: sets the shipping method of a sale, one act; 0 empties it again (the way back, D-1611). */
    public function setMethod(int $saleId, int $method): void
    {
        $this->sale($saleId);

        if (! $this->canMethod()) {
            throw SalesError::noPackingModel();
        }

        if ($method > 0 && ! isset($this->methodNames()[$method])) {
            throw SalesError::nothingChosen();
        }

        $this->modelWrite([['op' => 'set_values', 'record' => (string) $saleId, 'values' => [
            (string) $this->roles()->field('sale_shipping_method') => $method > 0 ? (string) $method : '',
        ]]]);
    }

    public function canPack(): bool
    {
        $s = $this->roles();

        foreach (Sales::PACKING_ROLES as $group => $keys) {
            foreach ($keys as $key) {
                if ($s->find($group, $key) === null) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * D-1618: every sale's packaging — one read of the lines and one of their quantities (CD-7).
     *
     * @return array<int, list<PackingLine>> sale id → lines
     */
    private function packingOfSales(): array
    {
        if (! $this->canPack()) {
            return [];
        }

        $s     = $this->roles();
        $lines = $this->modelRecords($s->node('packing_line'));
        $count = $s->field('packing_count');
        $part  = $s->field('packing_part');
        $of    = [];

        foreach ($this->modelRecords($s->node('sale')) as $sale => $values) {
            foreach ($values[$s->field('sale_packing')] ?? [] as $line) {
                if (isset($lines[(int) $line])) {
                    $of[(int) $sale][] = (int) $line;
                }
            }
        }

        $amounts = $this->modelAmountsOf(array_merge(...array_values($of ?: [[]])), [$count]);
        $out     = [];

        foreach ($of as $sale => $ids) {
            foreach ($ids as $line) {
                // A line without a quantity counts one, as a sold item does.
                $out[$sale][] = new PackingLine($line, (int) ($lines[$line][$part][0] ?? 0), (float) ($amounts[$line][$count] ?? 1.0));
            }
        }

        return $out;
    }

    /** D-1618: the modeller's controls for a new packaging line — material (from «Verpackung») and quantity. */
    public function packingControls(string $formId): string
    {
        $s        = $this->roles();
        $controls = $this->modelControls($s->node('packing_line'), [$s->field('packing_part'), $s->field('packing_count')], 'packing', $formId, 0);

        return implode(' ', array_map('strval', $controls));
    }

    /**
     * D-1618: adds a packaging line to a sale, one act with one undo (D-1611). Refused while the sale is not at «Packen».
     *
     * @param array<int|string, mixed> $submitted `$_POST['packing']`
     */
    public function addPacking(int $saleId, array $submitted): void
    {
        $s     = $this->roles();

        if (! $this->canPack()) {
            throw SalesError::noPackingModel();
        }

        // Ablauf-Test VK06: «nothing chosen» is said first — the sale's state only matters once there is something to add.
        $typed = $this->modelTyped($s->node('packing_line'), $submitted);

        if ((int) ($typed[$s->field('packing_part')] ?? 0) <= 0) {
            throw SalesError::noPackingMaterial();
        }

        $sale = $this->packable($saleId);

        $this->writePacking($sale, [$typed]);
    }

    /**
     * D-1618: takes over the packaging proposed for a sale (the last used for its material) — lines and quantities in one act,
     * one undo (D-1611).
     *
     * @param list<PackingLine> $lines from {@see \TaxmodSales\Core\Packing::suggest()}
     */
    public function takeSuggestion(int $saleId, array $lines): void
    {
        $s    = $this->roles();
        $sale = $this->packable($saleId);
        $rows = array_map(static fn (PackingLine $line): array => [$s->field('packing_part') => (string) $line->material], $lines);

        ModelDoor::inAct(function () use ($sale, $rows, $lines, $s): void {
            $created = $this->writePacking($sale, $rows);

            foreach ($created as $i => $line) {
                $this->modelPutAmount($line, $s->field('packing_count'), $lines[$i]->count);
            }
        });
    }

    /** D-1618: removes one packaging line of a sale; the line itself stays in the model's history (undo). */
    public function dropPacking(int $saleId, int $line): void
    {
        $s    = $this->roles();
        $sale = $this->packable($saleId);
        $kept = array_values(array_filter(array_map(static fn (PackingLine $l): int => $l->id, $sale->packing), static fn (int $id): bool => $id !== $line));

        $field = $s->field('sale_packing');

        if (! in_array($line, array_map(static fn (PackingLine $l): int => $l->id, $sale->packing), true)) {
            return;
        }

        // Ablauf-Test VK06: a line held as a part goes as a part — dropped by the sale's own save, one act, one undo (D-1642).
        $this->modelWrite([['op' => 'set_values', 'record' => (string) $sale->id, 'values' => [(string) $field => $this->holdsParts($s->node('sale'), $field)
            ? [(string) $line => ['_drop' => '1']]
            : array_map('strval', $kept)]]]);
        $this->sales = null;
    }

    private function packable(int $saleId): Sale
    {
        if (! $this->canPack()) {
            throw SalesError::noPackingModel();
        }

        $sale = $this->sale($saleId);

        if (Stage::step($sale->stage) !== Stage::PACK) {
            throw SalesError::notPackable($sale->number);
        }

        if ($sale->state() === Sale::BOOKED) {
            throw SalesError::packedAfterBooking($sale->number);
        }

        return $sale;
    }

    /**
     * @param list<array<int, mixed>> $rows relation → value, one per new line
     * @return list<int> the new lines, in the order of `$rows`
     */
    private function writePacking(Sale $sale, array $rows): array
    {
        $s       = $this->roles();
        $field   = $s->field('sale_packing');

        // Ablauf-Test VK06 (Slot 4, 23.12.): on the site «Verpackung» holds its lines as parts of the sale (composition). Parts are
        // written as {key: {inner field: value}} on the sale — a key that is no part id makes a new one; a list of record ids there
        // was refused («holds parts …») and nothing was packed. A model holding them by reference keeps the old way.
        if ($this->holdsParts($s->node('sale'), $field)) {
            $before = $this->packingIdsOf($sale->id, $field);
            $parts  = [];

            foreach ($rows as $i => $row) {
                $parts['neu' . $i] = $row;
            }

            $this->modelWrite([['op' => 'set_values', 'record' => (string) $sale->id, 'values' => [(string) $field => $parts]]]);
            $this->sales = null;

            return array_values(array_diff($this->packingIdsOf($sale->id, $field), $before));
        }

        $changes = [];
        $refs    = array_map(static fn (PackingLine $line): string => (string) $line->id, $sale->packing);

        foreach ($rows as $i => $row) {
            $ref       = 'pack' . $i;
            $changes[] = ['op' => 'create_record', 'ref' => $ref, 'node' => (string) $s->node('packing_line')];
            $changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $row];
            $refs[]    = '@' . $ref;
        }

        $changes[] = ['op' => 'set_values', 'record' => (string) $sale->id, 'values' => [(string) $field => $refs]];
        $answer      = $this->modelWrite($changes);
        $this->sales = null;

        return array_map(static fn (int $i): int => (int) ($answer['refs']['pack' . $i] ?? 0), array_keys($rows));
    }

    /** Whether a field holds its values as parts of the record (composition) rather than by reference. */
    private function holdsParts(int $node, int $field): bool
    {
        return ($this->modelAsk(fn (): array => ModelDoor::shared()->fields($node))[$field]['kind'] ?? '') === 'composition';
    }

    /** @return list<int> the packaging lines a sale holds, in their order */
    private function packingIdsOf(int $sale, int $field): array
    {
        return array_map('intval', $this->modelValuesOf([$sale])[$sale][$field] ?? []);
    }

    /** Whether the model has the field «Stufe» and every stage constant (D-1528); without them the stages are read, not set. */
    public function canStage(): bool
    {
        $s = $this->roles();

        if ($s->find('fields', 'sale_stage') === null) {
            return false;
        }

        foreach (Stage::ALL as $stage) {
            if ($s->find('values', $stage) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Moves sales to a stage — one write, one step to take back (D-1410). A sale outside `$from` stays where it is, so a second
     * click on a stale page moves nothing twice.
     *
     * @param list<int> $ids
     * @return int how many moved
     */
    public function moveStage(array $ids, string $from, string $to): int
    {
        if (! $this->canStage()) {
            throw SalesError::noStageField();
        }

        $s     = $this->roles();
        $moved = array_values(array_filter($this->sales(), static fn (Sale $sale): bool => in_array($sale->id, $ids, true) && Stage::step($sale->stage) === $from));

        if ($moved === []) {
            return 0;
        }

        $counts = Stage::counts($this->sales());
        // E28 (Stefan 18.12.), Stefan 28.12.: the stock leaves at «Übergeben», the step from «Packen» to «Unterwegs» — a sale not
        // booked yet is booked in the same act; the way back from «Unterwegs» cancels its booking (D-1611), so «at least Unterwegs»
        // always means «booked». A sale stored as «Übergeben» before stands in «Packen» booked; back to «Bereitstellung» cancels it.
        $over   = Stage::handsOver($from, $to);
        $book   = $over && $this->canBook() ? array_values(array_filter($moved, static fn (Sale $sale): bool => self::hasUnbooked($sale))) : [];
        $cancel = (Stage::takesBack($from, $to) || ($from === Stage::PACK && $to === Stage::PROVIDE)) && has_filter(self::CANCEL_SALE)
            ? array_values(array_filter($moved, static fn (Sale $sale): bool => self::hasBooked($sale))) : [];
        $who    = $cancel === [] ? '' : (string) wp_get_current_user()->display_name;
        ModelDoor::inAct(function () use ($book, $cancel, $who, $moved, $s, $to): void {
            foreach ($book as $sale) {
                $this->book($sale->id);
            }

            foreach ($cancel as $sale) {
                $this->cancel($sale->id, $who);
            }

            $this->modelWrite(array_map(static fn (Sale $sale): array => ['op' => 'set_values', 'record' => (string) $sale->id,
                'values' => [(string) $s->field('sale_stage') => (string) $s->value($to)]], $moved));
        });
        // The door may answer this request's earlier read again, so the navigation's count is moved by hand, not re-read.
        $counts[$from] -= count($moved);
        $counts[$to]   += count($moved);
        set_transient(self::STAGE_COUNTS, $counts, DAY_IN_SECONDS);

        if ($over) {
            // The second argument names each sale's platform and order number, so a channel module needs no read of its own.
            do_action(self::HANDED_OVER, array_map(static fn (Sale $sale): int => $sale->id, $moved),
                array_map(static fn (Sale $sale): array => ['sale' => $sale->id, 'number' => $sale->number, 'platform' => $sale->platform], $moved));
        }
        $open = (array) get_transient(self::OPEN_SALES);

        foreach ($moved as $sale) {
            if ($to === Stage::DELIVERED) {
                unset($open[$sale->id]);
            } else {
                $open[$sale->id] = [$to, $sale->day()];
            }
        }

        set_transient(self::OPEN_SALES, $open, WEEK_IN_SECONDS);
        $this->sales = null;

        return count($moved);
    }

    /** E28: an item of the sale has not left the stock yet. */
    private static function hasUnbooked(Sale $sale): bool
    {
        return array_filter($sale->items, static fn ($item): bool => ! $item->isBooked()) !== [];
    }

    /** E28: an item of the sale has left the stock. */
    private static function hasBooked(Sale $sale): bool
    {
        return array_filter($sale->items, static fn ($item): bool => $item->isBooked()) !== [];
    }

    /**
     * Writes the eBay page's stages into the sales once (Prüftor condition 1): the sales whose field is empty take the stage the
     * eBay page shows; afterwards the option is no longer read. An act of its own («Stufen aus eBay übernehmen», CD-5), run once.
     *
     * @return int how many sales were written
     */
    public function carryOver(): int
    {
        if (! $this->canStage()) {
            throw SalesError::noStageField();
        }

        if ($this->carriedOver()) {
            return 0;
        }

        $s     = $this->roles();
        $carry = Sales::toCarryOver($this->sales());

        if ($carry !== []) {
            $this->modelWrite(array_map(static fn (int $id, string $stage): array => ['op' => 'set_values', 'record' => (string) $id,
                'values' => [(string) $s->field('sale_stage') => (string) $s->value($stage)]], array_keys($carry), $carry));
        }

        update_option(self::CARRIED_OVER, gmdate('c'), false);

        return count($carry);
    }

    public function carriedOver(): bool
    {
        return (bool) get_option(self::CARRIED_OVER, false);
    }

    /** Cockpit tile «Outbound overdue» (filter taxmod_logistics_due_tiles), from the sales read last, without reading the model. */
    public static function overdueTile(mixed $tiles): array
    {
        $tiles = is_array($tiles) ? array_values($tiles) : [];
        $open  = get_transient(self::OPEN_SALES);

        if (! is_array($open) || ! current_user_can(SalesRights::SELL)) {
            return $tiles;
        }

        [$handover, $delivery] = SettingsTab::overdueDays();
        $late = Stage::overdue($open, current_time('Y-m-d'), $handover, $delivery);

        if ($late['handover'] + $late['delivery'] === 0) {
            return $tiles;
        }

        $lines = [];

        if ($late['handover'] > 0) {
            /* translators: 1: sales, 2: days */
            $lines[] = sprintf(__('%1$d not handed over after %2$d days', 'taxmod-sales'), $late['handover'], $handover);
        }

        if ($late['delivery'] > 0) {
            /* translators: 1: sales, 2: days */
            $lines[] = sprintf(__('%1$d not delivered after %2$d days', 'taxmod-sales'), $late['delivery'], $delivery);
        }

        $tiles[] = [__('Outbound overdue', 'taxmod-sales'), $late['handover'] + $late['delivery'],
            \TaxmodSales\WordPress\Admin\StagePage::url(\TaxmodSales\WordPress\Admin\StagePage::ALL, ['filter' => \TaxmodSales\WordPress\Admin\StagePage::OVERDUE]), $lines, true];

        return $tiles;
    }

    /** @return array<string, int>|null the last counted stages, or null if nothing was counted yet */
    public static function stageCounts(): ?array
    {
        $counts = get_transient(self::STAGE_COUNTS);

        if (! is_array($counts)) {
            return null;
        }

        // A count from before 28.12.2026 still names «Etikett» and «Übergeben»; they stand in «Packen» now.
        $steps = array_fill_keys(Stage::STEPS, 0);

        foreach ($counts as $stage => $count) {
            $steps[Stage::step((string) $stage)] = ($steps[Stage::step((string) $stage)] ?? 0) + (int) $count;
        }

        return array_intersect_key($steps, array_flip(Stage::STEPS));
    }

    public function sale(int $id): Sale
    {
        foreach ($this->sales() as $sale) {
            if ($sale->id === $id) {
                return $sale;
            }
        }

        throw SalesError::noSuchSale($id);
    }

    /** Stage 1.5 «Verkauf von Hand»: the platform of a sale entered by hand — one of the channels without an interface. */
    public const MANUAL_PREFIX = 'H-';

    /** Stage 1.5: the material control of a sale entered by hand, posted as `manual_material[<relation>]`. */
    public function manualMaterialControl(string $formId): string
    {
        $s = $this->roles();

        return $this->modelControls($s->node('sold_item'), [$s->field('item_material')], 'manual_material', $formId, 0)[$s->field('item_material')] ?? '';
    }

    /**
     * Stage 1.5 «Verkauf von Hand» (provisional, Kunde = Text until the contact field is in the model): one sale with one item,
     * on a channel without an interface, in one write — it then runs through Verkauft → Zuordnen → Buchen as every sale.
     * Way back while not booked: {@see removeManual()}.
     *
     * @param array<int|string, mixed> $material `$_POST['manual_material']`
     * @return int the new sale
     */
    public function createManual(string $platform, string $buyer, string $date, string $article, float $count, array $material): int
    {
        $s        = $this->roles();
        $platform = trim($platform);
        $article  = trim($article);

        if ($platform === '' || $article === '' || $count <= 0.0 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw SalesError::manualIncomplete();
        }

        $relation = $s->field('item_material');
        $typed    = $this->modelTyped($s->node('sold_item'), $material)[$relation] ?? '';
        $number   = self::MANUAL_PREFIX . gmdate('ymdHis');
        $item     = [(string) $s->field('label') => $article, (string) $s->field('item_count') => (string) $count] + ($typed === '' ? [] : [(string) $relation => $typed]);
        $own      = $this->modelAsk(fn (): array => ModelDoor::shared()->fields($s->node('sale')));
        $sale     = (isset($own[$s->field('label')]) ? [(string) $s->field('label') => $platform . ' ' . $number] : []) + [
            (string) $s->field('sale_number')   => $number,
            (string) $s->field('sale_platform') => $platform,
            (string) $s->field('sale_buyer')    => trim($buyer),
            (string) $s->field('sale_date')     => $date,
        ] + ($this->canStage() ? [(string) $s->field('sale_stage') => (string) $s->value(Stage::SOLD)] : []);

        if ($this->holdsParts($s->node('sale'), $s->field('sale_items'))) {
            $answer = $this->modelWrite([
                ['op' => 'create_record', 'ref' => 'sale', 'node' => (string) $s->node('sale')],
                ['op' => 'set_values', 'record' => '@sale', 'values' => $sale + [(string) $s->field('sale_items') => ['neu0' => $item]]],
            ]);
        } else {
            $answer = $this->modelWrite([
                ['op' => 'create_record', 'ref' => 'item', 'node' => (string) $s->node('sold_item')],
                ['op' => 'set_values', 'record' => '@item', 'values' => $item],
                ['op' => 'create_record', 'ref' => 'sale', 'node' => (string) $s->node('sale')],
                ['op' => 'set_values', 'record' => '@sale', 'values' => $sale + [(string) $s->field('sale_items') => ['@item']]],
            ]);
        }

        $this->sales = null;

        return (int) ($answer['refs']['sale'] ?? 0);
    }

    /** Whether a sale was entered by hand (its number from {@see createManual()}). */
    public static function isManual(Sale $sale): bool
    {
        return str_starts_with($sale->number, self::MANUAL_PREFIX) && strtolower($sale->platform) !== Sales::EBAY;
    }

    /** Stage 1.5: the way back of «Verkauf von Hand» — the sale and its items removed while nothing of it is booked. */
    public function removeManual(int $saleId): void
    {
        $sale = $this->sale($saleId);

        if (! self::isManual($sale) || $sale->state() === Sale::BOOKED) {
            throw SalesError::notRemovable($sale->number);
        }

        $changes   = array_map(static fn (SoldItem $item): array => ['op' => 'remove_record', 'record' => (string) $item->id], $sale->items);
        $changes[] = ['op' => 'remove_record', 'record' => (string) $sale->id];
        $this->modelWrite($changes);
        $this->sales = null;
    }

    /** The modeller's control for an item's material (D-1250), posted as `material[<relation>]`. */
    public function materialControl(int $item, string $formId): string
    {
        $s = $this->roles();

        return $this->modelControls($s->node('sold_item'), [$s->field('item_material')], 'material', $formId, $item)[$s->field('item_material')] ?? '';
    }

    /**
     * Sets the material of an item and, if asked, of every item of the same article still without one — one write, one step
     * to take back (V1).
     *
     * @param array<int|string, mixed> $submitted `$_POST['material']`
     * @return int how many items got the material
     */
    public function assign(int $item, array $submitted, bool $sameArticle): int
    {
        $s        = $this->roles();
        $relation = $s->field('item_material');
        $material = $this->modelTyped($s->node('sold_item'), $submitted)[$relation] ?? '';
        $items    = [$item];

        if ($sameArticle) {
            foreach ($this->sales() as $sale) {
                foreach ($sale->items as $sold) {
                    if ($sold->id === $item) {
                        $items = [$item, ...Sales::sameArticle($this->sales(), $sold)];
                    }
                }
            }
        }

        $this->modelWrite(array_map(static fn (int $id): array => ['op' => 'set_values', 'record' => (string) $id, 'values' => [(string) $relation => $material]], $items));
        $this->sales = null;

        return count($items);
    }

    /**
     * Sets one material on every item without one in the ticked sales ({@see Sales::unassignedOf()}) — one write, one step to
     * take back (V1).
     *
     * @param list<int>                $ticked    sale ids
     * @param array<int|string, mixed> $submitted `$_POST['material']`
     * @return int how many items got the material
     */
    public function assignToSales(array $ticked, array $submitted): int
    {
        $s        = $this->roles();
        $relation = $s->field('item_material');
        $material = $this->modelTyped($s->node('sold_item'), $submitted)[$relation] ?? '';

        if ($material === '') {
            throw SalesError::nothingChosen();
        }

        $items = Sales::unassignedOf($this->sales(), $ticked);

        if ($items === []) {
            throw SalesError::nothingToAssign();
        }

        $this->modelWrite(array_map(static fn (int $id): array => ['op' => 'set_values', 'record' => (string) $id, 'values' => [(string) $relation => $material]], $items));
        $this->sales = null;

        return count($items);
    }

    /** Takes an item's material back (V1); a booked item keeps it until its booking is taken back. */
    public function unassign(int $item): void
    {
        $this->modelWrite([['op' => 'set_values', 'record' => (string) $item, 'values' => [(string) $this->roles()->field('item_material') => '']]]);
        $this->sales = null;
    }

    /**
     * D-1611: «Zuordnung lösen» for the ticked sales — every item with a material and not booked forgets it, in one write.
     *
     * @param list<int> $ticked
     * @return int how many items lost their material
     */
    public function unassignSales(array $ticked): int
    {
        $items = Sales::assignedOf($this->sales(), $ticked);

        if ($items !== []) {
            $relation = $this->roles()->field('item_material');
            $this->modelWrite(array_map(static fn (int $id): array => ['op' => 'set_values', 'record' => (string) $id, 'values' => [(string) $relation => '']], $items));
            $this->sales = null;
        }

        return count($items);
    }

    /**
     * Takes a sale's booking back (V1, V2: a Storno at the stock, nothing deleted): the goods issue
     * is cancelled, the items forget their lot. A lot recorded for it stays (D-1262: the piece is still there).
     */
    public function cancel(int $saleId, string $who): void
    {
        if (! has_filter(self::CANCEL_SALE)) {
            throw SalesError::noStockModule();
        }

        $sale     = $this->sale($saleId);
        $relation = $this->roles()->field('item_lot');

        // S1: the Storno and the items' lots as one act — a failed write leaves no Storno behind.
        ModelDoor::inAct(function () use ($sale, $who, $relation): void {
            $this->stock(self::CANCEL_SALE, ['sale' => $sale->id, 'who' => $who]);
            $this->modelWrite(array_values(array_map(static fn ($item): array => ['op' => 'set_values', 'record' => (string) $item->id, 'values' => [(string) $relation => '']],
                array_filter($sale->items, static fn ($item): bool => $item->isBooked()))));
        });
        $this->sales = null;
    }

    /** Whether the stock module offers the bookings a sale needs. */
    public function canBook(): bool
    {
        return has_filter(self::LOTS_OF) && has_filter(self::BOOK_BACKFILL) && has_filter(self::BOOK_SALE);
    }

    /**
     * Books one sale (D-1260): each item leaves the oldest lot of its material that holds it, or a lot recorded for it on the
     * day of the sale; the lot is written to the item. Answers the goods issue's id, or 0 when nothing left with an issue (every
     * line recorded: the recording booked its own goods out; or nothing left to book).
     *
     * Recording, goods issue and the items' lots are one act (S1, D-1419): if the model write fails, the issue is rolled back with
     * it, so a second try cannot book the sale twice.
     */
    public function book(int $saleId): int
    {
        if (! $this->canBook()) {
            throw SalesError::noStockModule();
        }

        $sale      = $this->sale($saleId);
        $materials = array_values(array_unique(array_filter([...array_map(static fn ($item): ?int => $item->material, $sale->items),
            ...array_map(static fn (PackingLine $line): int => $line->material, $sale->packing)])));
        $plan      = BookingPlan::of($sale, self::lotList($this->stock(self::LOTS_OF, ['materials' => $materials])));
        BookingPlan::requireStock($sale, $plan, self::RECORD_UNTIL);
        if ($plan === []) {
            return 0;
        }

        $relation  = $this->roles()->field('item_lot');
        // Shop S2 / D-1720: the offer it came through, so the stock takes the piece from that offer's contingent in the same act.
        // Stefan 28.12. (Mehrfachangebot): the platform row it came through; its offer (the head) holds the contingent.
        $offers = new OfferService();

        try {
            $row    = $offers->platformOfSale($sale);
            $offer  = $row === 0 ? 0 : $offers->offer($row)->head();
        } catch (SalesError $error) {
            error_log('Taxmod Sales: offer of sale ' . $sale->number . ' not found: ' . $error->getMessage());
            $row   = 0;
            $offer = 0;
        }

        $answer = ModelDoor::inAct(function () use ($sale, $plan, $relation, $offer, $offers, $row): int {
            // The recording books its own goods out with it (D-1262: «neuer Posten … und sofort Verkauf»): those lines do not
            // leave again with the issue — they did, and the recorded lot had no rest for it, so every such sale was refused.
            $recorded = [];

            foreach ($plan as $i => $line) {
                if ($line['lot'] === null) {
                    $recorded[$i]    = true;
                    $plan[$i]['lot'] = (int) $this->stock(self::BOOK_BACKFILL, [
                        'material' => $line['material'], 'quantity' => $line['count'], 'date' => $sale->day(), 'reference' => $sale->id,
                        'title'    => sprintf(__('Late recording for sale %s', 'taxmod-sales'), $sale->number),
                    ]);
                }
            }

            $leaving = array_diff_key($plan, $recorded);
            $issue   = $leaving === [] ? 0 : (int) $this->stock(self::BOOK_SALE, array_filter(['offer' => $offer]) + [
                'sale'  => $sale->id,
                'lines' => self::issueLines($leaving),
                'date'  => $sale->day(),
                'title' => sprintf(__('Sale %s', 'taxmod-sales'), $sale->number),
            ]);
            // D-1618: a packaging line (item 0) leaves with the issue; only the sold items remember their lot — the first one where
            // the pieces left several (E27); the issue holds them all.
            $first = [];

            foreach ($plan as $line) {
                if ($line['item'] > 0) {
                    $first[$line['item']] ??= $line['lot'];
                }
            }

            $this->modelWrite(array_values(array_map(static fn (int $item, int $lot): array => ['op' => 'set_values', 'record' => (string) $item, 'values' => [(string) $relation => (string) $lot]],
                array_keys($first), $first)));

            // Stefan 28.12. (Mehrfachangebot), Prüftor: sold through a platform without an interface — its piece is gone there.
            // The row goes back to «Vorbereitet» in the same act as the booking, so a failure or «Rückgängig» takes both back.
            if ($row > 0) {
                $offers->soldOn($row);
            }

            return $issue;
        });
        $this->sales = null;

        // The platforms with an interface hear what is left for them, after the act (a channel call cannot be taken back).
        if ($row > 0) {
            $offers->tellPlatforms($row);
        }

        return $answer['result'];
    }

    /** Whether the stock offers giving a recorded sale real stock (Stefan 20.12.2026). */
    public function canAssignStock(): bool
    {
        return has_filter(self::RECORDED_LOTS) && has_filter(self::REBOOK_RECORDED) && has_filter(self::LOTS_OF);
    }

    /**
     * Stefan 20.12.2026 «nach diesen manuell eingebuchten Beständen schauen … einen Abgleich machen, ob da jetzt Bestand da ist»:
     * every sold item whose lot is a recording («Nacherfassung», D-1260), with the lots of its material that hold its pieces
     * now, oldest first. Two reads from the stock (CD-7).
     *
     * @return list<array{sale: Sale, item: SoldItem, lot: int, lots: array<int, float>}> lots: lot → rest
     */
    public function recordedItems(): array
    {
        if (! $this->canAssignStock() || $this->missingRoles() !== []) {
            return [];
        }

        $recorded = array_flip(array_map(static fn (array $r): int => (int) ($r['lot'] ?? 0), (array) $this->stock(self::RECORDED_LOTS, [])));
        $found    = [];

        foreach ($this->sales() as $sale) {
            foreach ($sale->items as $item) {
                if ($item->lot !== null && $item->material !== null && isset($recorded[$item->lot])) {
                    $found[] = ['sale' => $sale, 'item' => $item, 'lot' => $item->lot, 'lots' => []];
                }
            }
        }

        if ($found === []) {
            return [];
        }

        $lots = self::lotList($this->stock(self::LOTS_OF, ['materials' => array_values(array_unique(array_map(static fn (array $f): int => (int) $f['item']->material, $found)))]));

        foreach ($found as $i => $f) {
            foreach ($lots[(int) $f['item']->material] ?? [] as $lot) {
                if ($lot['rest'] + 1e-9 >= $f['item']->count) {
                    $found[$i]['lots'][$lot['lot']] = $lot['rest'];
                }
            }
        }

        return $found;
    }

    /**
     * Stefan 20.12.2026 «der manuell angelegte Bestand wird storniert und der reelle Bestand wird zugewiesen … kapseln»: the
     * one way a recorded item gets real stock — the stock takes the recording back and books the pieces out of `$lot`, and the
     * item names `$lot`, all in one act. The cleanup page, the item's row and booking in call this, nothing else books it.
     * Answers the new goods out.
     */
    public function assignStock(int $itemId, int $lot): int
    {
        if (! $this->canAssignStock()) {
            throw SalesError::noStockModule();
        }

        $item = null;

        foreach ($this->sales() as $sale) {
            foreach ($sale->items as $candidate) {
                $item = $candidate->id === $itemId ? $candidate : $item;
            }
        }

        if ($item === null || $item->lot === null || $lot <= 0) {
            throw SalesError::nothingChosen();
        }

        $relation = $this->roles()->field('item_lot');
        $answer   = ModelDoor::inAct(function () use ($item, $lot, $relation): int {
            $issue = (int) $this->stock(self::REBOOK_RECORDED, ['lot' => $item->lot, 'to' => $lot]);
            $this->modelWrite([['op' => 'set_values', 'record' => (string) $item->id, 'values' => [(string) $relation => (string) $lot]]]);

            return $issue;
        });
        $this->sales = null;

        return $answer['result'];
    }

    /**
     * Pieces of each material in sales not yet booked (Shop S2): a sale that came in on one channel takes its piece before the
     * booking, so the other channels' offers drop at once (Mehrfachangebot).
     *
     * @param list<int> $materials
     * @return array<int, float> material → pieces
     */
    public function openQuantities(array $materials): array
    {
        $out = [];

        if ($this->missingRoles() !== []) {
            return $out;
        }

        foreach ($this->sales() as $sale) {
            foreach ($sale->items as $item) {
                if ($item->material !== null && ! $item->isBooked() && in_array($item->material, $materials, true)) {
                    $out[$item->material] = ($out[$item->material] ?? 0.0) + $item->count;
                }
            }
        }

        return $out;
    }

    /**
     * The stock's answer «material → lot → rest, oldest first» as the plan reads it.
     *
     * @param mixed $answer `mixed`: a filter's
     * @return array<int, list<array{lot: int, rest: float}>>
     */
    private static function lotList(mixed $answer): array
    {
        $out = [];

        foreach (is_array($answer) ? $answer : [] as $material => $lots) {
            foreach (is_array($lots) ? $lots : [] as $lot => $rest) {
                $out[(int) $material][] = ['lot' => (int) $lot, 'rest' => (float) $rest];
            }
        }

        return $out;
    }

    /**
     * Lot → pieces, as the stock books a goods issue; two items from one lot add up.
     *
     * @param list<array{item: int, material: int, count: float, lot: int|null}> $plan
     * @return array<int, string>
     */
    private static function issueLines(array $plan): array
    {
        $lines = [];

        foreach ($plan as $line) {
            $lines[(int) $line['lot']] = ($lines[(int) $line['lot']] ?? 0.0) + $line['count'];
        }

        return array_map(static fn (float $pieces): string => (string) $pieces, $lines);
    }

    /** Whether the stock module offers what «Bereitstellen» needs (D-1528, Etappe 2). */
    public function canProvide(): bool
    {
        return has_filter(self::PLACES_OF) && has_filter(self::BOOK_PICK) && has_filter(self::CANCEL_PICK) && has_filter(self::PLACES_WITH_FUNCTION);
    }

    /**
     * The places with the function «Warenausgang» — the top ones only, the places inside them left out.
     *
     * @return array<int, string> place → label
     */
    public function outboundPlaces(): array
    {
        $places = array_map('intval', (array) $this->stock(self::PLACES_WITH_FUNCTION, ['function' => 'outbound']));

        return $this->labelsOf($places);
    }

    /**
     * Where each sale's materials lie free, outside the outbound places — one ask for all sales (CD-7).
     *
     * @param list<Sale> $sales
     * @return array<int, array<int, float>> thing → place → pieces
     */
    public function freeOf(array $sales): array
    {
        $things = [];

        foreach ($sales as $sale) {
            foreach ($sale->items as $item) {
                if ($item->material !== null && ! $item->isBooked()) {
                    $things[] = $item->material;
                }
            }
        }

        if ($things === []) {
            return [];
        }

        $out = [];

        foreach ((array) $this->stock(self::PLACES_OF, ['things' => array_values(array_unique($things))]) as $thing => $at) {
            foreach (is_array($at) ? $at : [] as $place => $pieces) {
                if (is_numeric($pieces) && (float) $pieces > 0.0) {
                    $out[(int) $thing][(int) $place] = (float) $pieces;
                }
            }
        }

        return $out;
    }

    /**
     * «Bereitstellen» (D-1528): each sale's items are picked into the outbound place as one Umbuchung naming the sale, then the
     * sale moves on to «Packen» — both in one act, so a refusal leaves neither.
     *
     * @param list<int> $ids
     * @return int how many sales were provided
     */
    public function provide(array $ids, int $box): int
    {
        if (! array_key_exists($box, $this->outboundPlaces())) {
            throw SalesError::noOutboundPlace();
        }

        $sales = array_values(array_filter($this->sales(), static fn (Sale $sale): bool => in_array($sale->id, $ids, true) && $sale->stage === Stage::PROVIDE));
        $free  = $this->freeOf($sales);

        ModelDoor::inAct(function () use ($sales, $free, $box): void {
            foreach ($sales as $sale) {
                $lines = Provision::lines($sale, $free);

                foreach ($lines as $line) {
                    $free[$line['thing']][$line['from']] -= $line['qty'];
                }

                if ($lines !== []) {
                    $this->stock(self::BOOK_PICK, [
                        'reference' => $sale->id, 'place' => $box, 'lines' => $lines, 'date' => current_time('Y-m-d'),
                        /* translators: %s: the sale's number */
                        'title' => sprintf(__('Staging sale %s', 'taxmod-sales'), $sale->number),
                    ]);
                }
            }

            $this->moveStage(array_map(static fn (Sale $sale): int => $sale->id, $sales), Stage::PROVIDE, Stage::PACK);
        });

        return count($sales);
    }

    /**
     * «Packen» back to «Bereitstellen»: what the sale's picks brought into an outbound place goes back where it came from.
     * A sale whose items were all booked before had nothing picked; it only moves back.
     *
     * @param list<int> $ids
     */
    public function unprovide(array $ids): int
    {
        $sales  = array_values(array_filter($this->sales(), static fn (Sale $sale): bool => in_array($sale->id, $ids, true) && Stage::step($sale->stage) === Stage::PACK));
        $places = array_keys($this->outboundPlaces());

        ModelDoor::inAct(function () use ($sales, $places): void {
            foreach ($sales as $sale) {
                foreach ($places as $box) {
                    $answer = apply_filters(self::CANCEL_PICK, null, [
                        'box' => $box, 'reference' => $sale->id, 'date' => current_time('Y-m-d'),
                        /* translators: %s: the sale's number */
                        'title' => sprintf(__('Staging undone sale %s', 'taxmod-sales'), $sale->number),
                    ]);

                    // Nothing of this sale in that place is no failure: it was booked before, or lies in another outbound place.
                    if ($answer instanceof \WP_Error && $answer->get_error_code() !== 'taxmod_stock_nothing_to_book') {
                        throw SalesError::fromStock($answer->get_error_message());
                    }
                }
            }

            $this->moveStage(array_map(static fn (Sale $sale): int => $sale->id, $sales), Stage::PACK, Stage::PROVIDE);
        });

        return count($sales);
    }

    /** D-1653: the Fertigung's filter of what a material's boards are delivered without. */
    public const NOT_SUPPLIED = 'taxmod_manufacturing_not_supplied';

    /**
     * D-1653 (Stefan 02.12. «Vermerk im Endprodukt … im eBay landen … als Information»): per material of these sales, what its
     * boards are delivered without — read from their build orders, one ask for all (CD-7); empty without the Fertigung.
     *
     * @param list<Sale> $sales
     * @return array<int, list<string>> material → «Auftrag …: Nicht im Lieferumfang: JP1 (Jumper)»
     */
    public function notSuppliedOf(array $sales): array
    {
        $things = [];

        foreach ($sales as $sale) {
            foreach ($sale->items as $item) {
                if ($item->material !== null) {
                    $things[] = $item->material;
                }
            }
        }

        if ($things === [] || ! has_filter(self::NOT_SUPPLIED)) {
            return [];
        }

        $answer = apply_filters(self::NOT_SUPPLIED, null, ['materials' => array_values(array_unique($things))]);
        $out    = [];

        foreach (is_array($answer) ? $answer : [] as $material => $notes) {
            $out[(int) $material] = array_values(array_map('strval', array_filter((array) $notes, 'is_string')));
        }

        return $out;
    }

    /**
     * @param list<int> $records
     * @return array<int, string> record → label, in the order given
     */
    public function labelsOf(array $records): array
    {
        $values = $this->modelValuesOf($records);
        $label  = $this->roles()->field('label');
        $out    = [];

        foreach ($records as $id) {
            $out[$id] = (string) ($values[$id][$label][0] ?? '#' . $id);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $args
     * @return mixed the stock module's answer; `mixed`: a filter's
     */
    private function stock(string $filter, array $args): mixed
    {
        $answer = apply_filters($filter, null, $args);

        if ($answer instanceof \WP_Error) {
            throw SalesError::fromStock($answer->get_error_message());
        }

        if ($answer === null) {
            throw SalesError::noStockModule();
        }

        return $answer;
    }

    // ── The model through the one door of the request (D-1644, S1): no gateway and no door of the module's own. ──



    /** @return array<int, array<int, list<string>>> record id → relation id → values */
    private function modelRecords(int $node): array
    {
        return $this->modelAsk(fn (): array => ModelDoor::shared()->records($node));
    }

    /**
     * The modeller's own control for these fields (D-1250) — the material is chosen with the modeller's record choice.
     *
     * @param list<int> $relations
     * @return array<int, string> relation id → control markup, escaped
     */
    private function modelControls(int $node, array $relations, string $prefix, string $formId, int $record): array
    {
        return ModelDoor::shared()->controls($node, $relations, $prefix, $formId, $record);
    }

    /**
     * @param array<int|string, mixed> $submitted `$_POST[$prefix]`
     * @return array<int, string> relation id → raw value
     */
    private function modelTyped(int $node, array $submitted): array
    {
        return $this->modelAsk(fn (): array => ModelDoor::shared()->typed($node, $submitted));
    }

    /**
     * @param list<int> $records
     * @return array<int, array<int, list<string>>> record → relation → values
     */
    private function modelValuesOf(array $records): array
    {
        return $records === [] ? [] : $this->modelAsk(fn (): array => ModelDoor::shared()->valuesOf($records));
    }

    /**
     * D-1618: the numbers of unit-value fields in their base unit (a quantity in pieces), as the modeller reads them.
     *
     * @param list<int> $records
     * @param list<int> $fields
     * @return array<int, array<int, float>> record → field → number
     */
    private function modelAmountsOf(array $records, array $fields): array
    {
        return $records === [] ? [] : $this->modelAsk(fn (): array => ModelDoor::shared()->amountsOf($records, $fields));
    }

    /** D-1618: a number in its base unit into a unit-value field (pieces), as the modeller writes it. */
    private function modelPutAmount(int $record, int $field, float $base): void
    {
        $this->modelAsk(fn (): array => [ModelDoor::shared()->putAmount($record, $field, $base)]);
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @return array<string, mixed> the modeller's answer
     */
    private function modelWrite(array $changes): array
    {
        return $this->modelAsk(fn (): array => ModelDoor::shared()->write($changes));
    }

    /**
     * @param callable(): array<mixed> $read
     * @return array<mixed>
     */
    private function modelAsk(callable $read): array
    {
        try {
            return $read();
        } catch (ModelDoorRefused $refused) {
            throw SalesError::fromModel($refused->getMessage());
        }
    }
}
