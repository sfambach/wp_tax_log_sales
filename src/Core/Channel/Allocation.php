<?php declare(strict_types=1);

namespace TaxmodSales\Core\Channel;

/**
 * How much each offer of one material may show (Shop S2, Stefan 06.12.: Kontingent = Reservierung, Bezug = das Angebot).
 *
 * - free = what lies in stock less what open (not yet booked) sales of the material still take;
 * - an offer with a reservation (its contingent) shows its reservation, at most what is free;
 * - offers without one share what is free and reserved for nobody (no order, no other offer) — each shows all of it
 *   (Mehrfachangebot): the first binding purchase takes it, the others drop to what is left and end (by interface) or get the
 *   task «entfernen».
 *
 * Whole pieces only; never below zero.
 */
final class Allocation
{
    /**
     * @param float              $inStock       pieces in stock of the material
     * @param float              $open          pieces of it in sales not yet booked
     * @param float              $reservedOther pieces reserved for anything that is not one of these offers (orders, boxes)
     * @param array<int, ?float> $offers        offer → its reservation, null for none
     * @return array<int, int>                  offer → quantity to show
     */
    public static function of(float $inStock, float $open, float $reservedOther, array $offers): array
    {
        $free     = max(0.0, $inStock - $open);
        $reserved = array_sum(array_map(static fn (?float $r): float => max(0.0, (float) $r), $offers));
        $shared   = self::whole($free - max(0.0, $reservedOther) - $reserved);
        $out      = [];

        foreach ($offers as $offer => $reservation) {
            $out[$offer] = $reservation === null ? $shared : self::whole(min(max(0.0, $reservation), $free));
        }

        return $out;
    }

    /**
     * Stefan 28.12. (Mehrfachangebot, «nichts verkaufen, was ich nicht habe»): how many pieces each platform row of one offer
     * shows, out of what the offer has free. A platform without an interface keeps its pieces for itself (at most its highest
     * quantity, oldest row first) while it runs or waits to be posted; the platforms with an interface show what is left (each at
     * most its highest quantity) and follow every sale by themselves. So the pieces shown never add up to more than there are —
     * the ones a person changes by hand never have to.
     *
     * @param list<array{id: int, automatic: bool, out: bool, cap: ?float}> $rows the head first, then its rows by age
     * @return array<int, int> row → pieces it shows
     */
    public static function shares(float $free, array $rows): array
    {
        $rest = self::whole($free);
        $out  = [];
        $cap  = static fn (?float $c, int $n): int => $c === null ? $n : min($n, self::whole($c));

        foreach ($rows as $row) {
            if (! $row['automatic'] && $row['out']) {
                $out[$row['id']] = $cap($row['cap'], $rest);
                $rest           -= $out[$row['id']];
            }
        }

        foreach ($rows as $row) {
            $out[$row['id']] ??= $cap($row['cap'], $rest);
        }

        return $out;
    }

    private static function whole(float $n): int
    {
        return (int) floor(max(0.0, $n) + 1e-9);
    }
}
