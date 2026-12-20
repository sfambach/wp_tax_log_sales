<?php declare(strict_types=1);

namespace TaxmodSales\Core;

/**
 * Which lot each item of a sale leaves (D-1260): the oldest lot of its material that still holds the pieces; where none
 * does alone, the pieces leave several lots, oldest first, and only what no lot holds is recorded first («Nacherfassung», on
 * the day of the sale) — so a sale of 2 from two lots of 1 books without a record (E27).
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

            foreach (self::take($lots, $item->material, $item->count) as [$lot, $count]) {
                $plan[] = ['item' => $item->id, 'material' => $item->material, 'count' => $count, 'lot' => $lot];
            }
        }

        if ($plan === []) {
            return [];
        }

        foreach ($sale->packing as $line) {
            if ($line->material > 0 && $line->count > 0) {
                foreach (self::take($lots, $line->material, $line->count) as [$lot, $count]) {
                    $plan[] = ['item' => 0, 'material' => $line->material, 'count' => $count, 'lot' => $lot];
                }
            }
        }

        return $plan;
    }

    /**
     * Stefan 20.12.2026 «wenn es keinen Bestand gibt, kann ich ja auch nichts verkaufen … machen wir das ab jetzt»: a sale from
     * `$from` on sells only what lies in stock — an item no lot holds is refused, naming what is missing. The recording
     * («Nacherfassung», D-1260) stays for the sales before, which were sold before their stock was recorded. Packaging keeps it.
     *
     * @param list<array{item: int, material: int, count: float, lot: int|null}> $plan
     * @param string                                                             $from Y-m-d, the first day without recording
     */
    public static function requireStock(Sale $sale, array $plan, string $from): void
    {
        if ($sale->day() < $from) {
            return;
        }

        $missing = [];

        foreach ($plan as $line) {
            if ($line['item'] > 0 && $line['lot'] === null) {
                $missing[$line['item']] = ($missing[$line['item']] ?? 0.0) + $line['count'];
            }
        }

        foreach ($sale->items as $item) {
            if (isset($missing[$item->id])) {
                throw SalesError::noStockToSell($item->label, $missing[$item->id]);
            }
        }
    }

    /**
     * The oldest lot that still holds all the pieces; else the lots oldest first, each as far as it holds, and the rest with lot
     * null (record it first). The rests are lowered.
     *
     * @param array<int, list<array{lot: int, rest: float}>> $lots
     * @return list<array{0: int|null, 1: float}> lot → pieces
     */
    private static function take(array &$lots, int $material, float $count): array
    {
        foreach ($lots[$material] ?? [] as $i => $lot) {
            if ($lot['rest'] + 1e-9 >= $count) {
                $lots[$material][$i]['rest'] -= $count;

                return [[$lot['lot'], $count]];
            }
        }

        $out = [];

        foreach ($lots[$material] ?? [] as $i => $lot) {
            if ($count <= 1e-9) {
                break;
            }

            $part = min($count, $lot['rest']);

            if ($part > 1e-9) {
                $lots[$material][$i]['rest'] -= $part;
                $count -= $part;
                $out[] = [$lot['lot'], $part];
            }
        }

        if ($count > 1e-9) {
            $out[] = [null, $count];
        }

        return $out;
    }
}
