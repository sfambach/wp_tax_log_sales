<?php declare(strict_types=1);

namespace TaxmodSales\Core;

/**
 * The sales read from the model's raw records — the one place that turns field ids into {@see Sale} and {@see SoldItem}.
 */
final class Sales
{
    /**
     * The roles the sales read (D-1394), all required: D-934 a sale and its sold items, D-1257 the material a sold item
     * points to, D-1260 what a sold item is and the lot it left.
     */
    public const ROLES = [
        'nodes'  => ['sale', 'sold_item', 'material'],
        'fields' => ['label', 'sale_number', 'sale_platform', 'sale_buyer', 'sale_date', 'sale_items', 'item_count', 'item_material', 'item_lot'],
    ];

    /** D-1528: the stage of a sale and its constants — optional until the model change is in; without them every sale is «Verkauft». */
    public const STAGE_ROLES = [
        'fields' => ['sale_stage'],
        'values' => Stage::ALL,
    ];

    /** D-1618: a sale's packaging, a list of lines with material and quantity — optional until the model change is in. */
    /** Shop S2: the size class confirmed at «Packen» and the one proposed (Versand's size classes), optional. */
    public const SIZE_ROLES = [
        'fields' => ['sale_size_class', 'sale_size_suggested'],
    ];

    /** 2.0 G4 (Stefan 27.12.): the shipping method of a sale (a record of the Versand module's «Versandarten»), optional. */
    public const METHOD_ROLES = [
        'fields' => ['sale_shipping_method'],
    ];

    public const PACKING_ROLES = [
        'nodes'  => ['packing_line'],
        'fields' => ['sale_packing', 'packing_part', 'packing_count'],
    ];

    /**
     * Idealbild P2 (D-1690): the instructions of a sold item — what it was built from (the manufacturing's revision, board and
     * project), the posts there and the address of a post. Optional: without them an insert points to the site.
     */
    public const INSTRUCTION_ROLES = [
        'fields' => ['assembled_revision', 'bare_board_revision', 'board_revisions', 'project_boards', 'item_project', 'posts', 'post_address'],
    ];

    /**
     * N22 (2.0, provisional): the money of a sale and the price of a sold item, all fields the model has had since the sales
     * were taken over (Verkäufe, Verkaufte Artikel). Optional: without them the list shows no profit.
     */
    public const PROFIT_ROLES = [
        'fields' => ['sale_total', 'sale_shipping_in', 'sale_postage', 'sale_fees', 'sale_refund', 'item_price'],
    ];

    /** The platform the eBay module writes on its sales; only those read its old stages. */
    public const EBAY = 'ebay';

    /**
     * @param \Closure(string): int               $field   role name → field id, from the modeller's role table (D-1394)
     * @param array<int, array<int, list<string>>> $sales record id → relation id → values, the node «Verkäufe»
     * @param array<int, array<int, list<string>>> $items record id → relation id → values, their positions
     * @param int|null                              $stageField the relation of «Stufe», null while the model lacks it
     * @param array<int, string>                    $stageValues constant id → stage key ({@see Stage::ALL})
     * @param array<string, string>                 $ebayStages eBay order id → the eBay page's stage, read until carried over
     * @param array<int, list<PackingLine>>         $packing    D-1618: sale id → its packaging
     * @return list<Sale> newest first
     */
    public static function of(\Closure $field, array $sales, array $items, ?int $stageField = null, array $stageValues = [], array $ebayStages = [], array $packing = []): array
    {
        $first = static fn (array $values, string $role): string => (string) ($values[$field($role)][0] ?? '');
        $id    = static function (array $values, string $role) use ($field): ?int {
            $value = (int) ($values[$field($role)][0] ?? 0);

            return $value > 0 ? $value : null;
        };
        $out = [];

        foreach ($sales as $saleId => $values) {
            $positions = [];

            foreach ($values[$field('sale_items')] ?? [] as $itemId) {
                $item = $items[(int) $itemId] ?? null;

                if ($item === null) {
                    continue;
                }

                $count       = $first($item, 'item_count');
                $positions[] = new SoldItem((int) $itemId, $first($item, 'label'), is_numeric($count) ? (float) $count : 1.0,
                    $id($item, 'item_material'), $id($item, 'item_lot'));
            }

            $number   = $first($values, 'sale_number');
            $platform = $first($values, 'sale_platform');
            $stored   = $stageField === null ? null : ($stageValues[(int) ($values[$stageField][0] ?? 0)] ?? null);
            $legacy   = strtolower($platform) === self::EBAY && isset($ebayStages[$number]) ? Stage::fromEbay($ebayStages[$number]) : null;

            $out[] = new Sale((int) $saleId, $number, $platform, $first($values, 'sale_buyer'),
                $first($values, 'sale_date'), $positions, $stored ?? $legacy ?? Stage::SOLD, $stored !== null, $packing[(int) $saleId] ?? []);
        }

        usort($out, static fn (Sale $a, Sale $b): int => [$b->soldOn, $b->id] <=> [$a->soldOn, $a->id]);

        return $out;
    }

    /**
     * The items without a material that are the same article as `$item` — they take its material along (konzept §2, step 3).
     *
     * @param list<Sale> $sales
     * @return list<int> item ids, `$item` itself not among them
     */
    public static function sameArticle(array $sales, SoldItem $item): array
    {
        $out = [];

        foreach ($sales as $sale) {
            foreach ($sale->items as $other) {
                if ($other->id !== $item->id && $other->material === null && $other->article() === $item->article()) {
                    $out[] = $other->id;
                }
            }
        }

        return $out;
    }

    /**
     * The items without a material in the ticked sales — what the bulk action «Material zuordnen» gives one material (his
     * word 2026-12-01 «mehrfach aktion material zuordnen gleichen positionen»). A sale with two different articles without a
     * material is refused: one material for both would be a guess.
     *
     * @param list<Sale> $sales
     * @param list<int>  $ticked sale ids
     * @return list<int> item ids
     */
    public static function unassignedOf(array $sales, array $ticked): array
    {
        $out = [];

        foreach ($sales as $sale) {
            if (! in_array($sale->id, $ticked, true)) {
                continue;
            }

            $open = array_values(array_filter($sale->items, static fn (SoldItem $item): bool => $item->material === null));

            if (count(array_unique(array_map(static fn (SoldItem $item): string => $item->article(), $open))) > 1) {
                throw SalesError::severalArticles($sale->number);
            }

            foreach ($open as $item) {
                $out[] = $item->id;
            }
        }

        return $out;
    }

    /**
     * D-1611: the items «Zuordnung lösen» takes back in the ticked sales — those with a material and not yet booked; a booked
     * item keeps its material until its booking is taken back.
     *
     * @param list<Sale> $sales
     * @param list<int>  $ticked
     * @return list<int> item ids
     */
    public static function assignedOf(array $sales, array $ticked): array
    {
        $out = [];

        foreach ($sales as $sale) {
            if (! in_array($sale->id, $ticked, true)) {
                continue;
            }

            foreach ($sale->items as $item) {
                if ($item->material !== null && ! $item->isBooked()) {
                    $out[] = $item->id;
                }
            }
        }

        return $out;
    }

    /**
     * The sales whose stage stands only on the eBay page — what the one-time carry-over writes into their field (D-1528, Prüftor
     * condition 1: `taxmod_ebay_stages` is read only until then).
     *
     * @param list<Sale> $sales
     * @return array<int, string> sale id → stage
     */
    public static function toCarryOver(array $sales): array
    {
        $out = [];

        foreach ($sales as $sale) {
            if (! $sale->stageStored && $sale->stage !== Stage::SOLD) {
                $out[$sale->id] = $sale->stage;
            }
        }

        return $out;
    }

    /**
     * @param list<Sale> $sales
     * @return array<string, int> state → sales
     */
    public static function counts(array $sales): array
    {
        $counts = array_fill_keys(Sale::STATES, 0);

        foreach ($sales as $sale) {
            $counts[$sale->state()]++;
        }

        return $counts;
    }
}
