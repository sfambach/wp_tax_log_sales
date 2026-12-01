<?php declare(strict_types=1);

namespace TaxmodSales\Core;

/**
 * Which lot each item of a sale leaves (D-1260): the oldest lot of its material that still holds the pieces; where none
 * does, a lot is recorded first («Nacherfassung», on the day of the sale) and the item leaves that one.
 *
 * ```mermaid
 * flowchart LR
 *   I["Item with material"] --> L{"Lot with rest ≥ count?"}
 *   L -->|yes, oldest first| A["Issue from that lot"]
 *   L -->|no| N["Record lot (Nacherfassung)"] --> A
 * ```
 */
final class BookingPlan
{
    /**
     * D-1618: the sale's packaging leaves with it, line by line like an item (item 0) — only while there are items to book,
     * so a sale booked before takes nothing more.
     *
     * @param array<int, list<array{lot: int, rest: float}>> $lots material → its lots with what is left, oldest first
     * @return list<array{item: int, material: int, count: float, lot: int|null}> lot null: record one first
     */
    public static function of(Sale $sale, array $lots): array
    {
        $plan = [];

        foreach ($sale->items as $item) {
            if ($item->isBooked()) {
                continue;
            }

            if ($item->material === null) {
                throw SalesError::noMaterial($item->label);
            }

            $plan[] = ['item' => $item->id, 'material' => $item->material, 'count' => $item->count, 'lot' => self::take($lots, $item->material, $item->count)];
        }

        if ($plan === []) {
            return [];
        }

        foreach ($sale->packing as $line) {
            if ($line->material > 0 && $line->count > 0) {
                $plan[] = ['item' => 0, 'material' => $line->material, 'count' => $line->count, 'lot' => self::take($lots, $line->material, $line->count)];
            }
        }

        return $plan;
    }

    /**
     * The oldest lot that still holds the pieces, its rest lowered; null when none does.
     *
     * @param array<int, list<array{lot: int, rest: float}>> $lots
     */
    private static function take(array &$lots, int $material, float $count): ?int
    {
        foreach ($lots[$material] ?? [] as $i => $lot) {
            if ($lot['rest'] + 1e-9 >= $count) {
                $lots[$material][$i]['rest'] -= $count;

                return $lot['lot'];
            }
        }

        return null;
    }
}
