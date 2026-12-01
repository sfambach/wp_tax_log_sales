<?php declare(strict_types=1);

namespace TaxmodSales\Core;

/**
 * D-1618: what a sale is packed in. The packaging leaves the stock with the sale's goods issue, like an item; the screen
 * proposes the packaging last used for the same material — derived from the sales, never stored.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1618
 */
final class Packing
{
    /**
     * The packaging of the newest other sale that sold one of this sale's materials and was packed; empty when there is none.
     *
     * @param list<Sale> $sales newest first
     * @return list<PackingLine>
     */
    public static function suggest(array $sales, Sale $sale): array
    {
        $materials = array_filter(array_map(static fn (SoldItem $item): ?int => $item->material, $sale->items));

        if ($materials === []) {
            return [];
        }

        foreach ($sales as $other) {
            if ($other->id === $sale->id || $other->packing === []) {
                continue;
            }

            foreach ($other->items as $item) {
                if ($item->material !== null && in_array($item->material, $materials, true)) {
                    return $other->packing;
                }
            }
        }

        return [];
    }
}
