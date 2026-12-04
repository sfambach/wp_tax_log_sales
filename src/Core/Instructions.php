<?php declare(strict_types=1);

namespace TaxmodSales\Core;

/**
 * Where the instructions of a sold item live: the posts («Beiträge») of what it is, looked up from the nearest level that has
 * a published one (Idealbild P2, D-1690: the packing insert carries a QR code to them, the listing no link).
 *
 * ```mermaid
 * flowchart LR
 *   I[Verkaufter Artikel] -->|Material| M[Material] -->|Revision| R[Revision] --> B[Platine] --> P[Projekt]
 *   I -.->|Projekt, ohne Material| P
 *   R & B & P -->|Beiträge| A[Adresse]
 * ```
 *
 * The first level with a published post wins, so a revision's own post goes before the project's.
 */
final class Instructions
{
    /**
     * @param array<int, int>       $material  sold item → its material
     * @param array<int, int>       $project   sold item → the project it names itself (old sales without a material)
     * @param array<int, int>       $revision  material → the revision it was built from
     * @param array<int, int>       $board     revision → the board it belongs to
     * @param array<int, int>       $owner     board → the project it belongs to
     * @param array<int, list<string>> $posts  revision, board or project → its post addresses, in order
     * @param \Closure(string): bool $published whether an address is a published post of this site
     * @return array<int, list<string>> sold item → its instruction addresses; an item without one is absent
     */
    public static function of(array $material, array $project, array $revision, array $board, array $owner, array $posts, \Closure $published): array
    {
        $out   = [];
        $items = array_unique(array_merge(array_keys($material), array_keys($project)));

        foreach ($items as $item) {
            $revisionOf = $revision[$material[$item] ?? 0] ?? null;
            $boardOf    = $revisionOf === null ? null : ($board[$revisionOf] ?? null);
            $projectOf  = $boardOf === null ? ($project[$item] ?? null) : ($owner[$boardOf] ?? $project[$item] ?? null);

            foreach ([$revisionOf, $boardOf, $projectOf] as $level) {
                $found = $level === null ? [] : array_values(array_unique(array_filter($posts[$level] ?? [], $published)));

                if ($found !== []) {
                    $out[$item] = $found;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Each sale's items with their instructions, by the sale's number — what the channel's insert prints (eBay today).
     *
     * @param list<Sale>               $sales
     * @param list<string>             $numbers the sales asked for
     * @param array<int, list<string>> $found   sold item → addresses, from {@see self::of()}
     * @return array<string, list<array{item: string, addresses: list<string>}>> sale number → its items that have instructions
     */
    public static function bySale(array $sales, array $numbers, array $found): array
    {
        $out = [];

        foreach ($sales as $sale) {
            if (! in_array($sale->number, $numbers, true)) {
                continue;
            }

            foreach ($sale->items as $item) {
                if (isset($found[$item->id])) {
                    $out[$sale->number][] = ['item' => $item->label, 'addresses' => $found[$item->id]];
                }
            }
        }

        return $out;
    }
}
