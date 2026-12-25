<?php declare(strict_types=1);

namespace TaxmodSales\Core;

/**
 * Where a sale stands in the Warenausgang (D-1528): one process for every channel, the stage a field of the sale. The keys are
 * the role names of the stage constants (D-1394); their order is the process.
 *
 * ```mermaid
 * flowchart LR
 *   S[Verkauft] --> B[Bereitstellen] --> P[Packen] --> E[Etikett] --> U[Übergeben] --> W[Unterwegs] --> Z[Zugestellt]
 * ```
 *
 * @see /mnt/project-files/taxmod-warenausgang/konzept-vorschlag.md §2
 */
final class Stage
{
    public const SOLD = 'stage_sold';
    public const PROVIDE = 'stage_provide';
    public const PACK = 'stage_pack';
    public const LABEL = 'stage_label';
    public const HANDOVER = 'stage_handover';
    public const TRANSIT = 'stage_transit';
    public const DELIVERED = 'stage_delivered';

    /** In the order of the process. */
    public const ALL = [self::SOLD, self::PROVIDE, self::PACK, self::LABEL, self::HANDOVER, self::TRANSIT, self::DELIVERED];

    /**
     * The eBay shipping page's own stages (`taxmod_ebay_stages`, D-985), read only until they are carried over: «open» knew no
     * material or provision, «packed» waited for its label, «shipped» was on its way.
     */
    private const FROM_EBAY = ['open' => self::SOLD, 'packed' => self::LABEL, 'shipped' => self::TRANSIT, 'received' => self::DELIVERED];

    public static function fromEbay(string $ebayStage): ?string
    {
        return self::FROM_EBAY[$ebayStage] ?? null;
    }

    public static function next(string $stage): ?string
    {
        $at = array_search($stage, self::ALL, true);

        return $at === false ? null : (self::ALL[$at + 1] ?? null);
    }

    public static function previous(string $stage): ?string
    {
        $at = array_search($stage, self::ALL, true);

        return $at === false || $at === 0 ? null : self::ALL[$at - 1];
    }

    /**
     * The chosen sales by the stage each stands in, in process order (Nacht-Review 12.12., D-1611: the overview «Alle» steps
     * every sale from its own stage).
     *
     * @param list<Sale> $sales
     * @param list<int>  $ids
     * @return array<string, list<int>> stage → sale ids; a stage without a chosen sale is left out
     */
    public static function grouped(array $sales, array $ids): array
    {
        $groups = array_fill_keys(self::ALL, []);

        foreach ($sales as $sale) {
            if (in_array($sale->id, $ids, true) && isset($groups[$sale->stage])) {
                $groups[$sale->stage][] = $sale->id;
            }
        }

        return array_filter($groups);
    }

    /**
     * How many sales stand in each stage — the one count the menu and the process bar read (D-1258, D-1528).
     *
     * @param list<Sale> $sales
     * @return array<string, int> stage → sales, in process order
     */
    public static function counts(array $sales): array
    {
        $counts = array_fill_keys(self::ALL, 0);

        foreach ($sales as $sale) {
            $counts[$sale->stage]++;
        }

        return $counts;
    }

    /**
     * Default of the days after the sale a buyer may wait for the parcel to be handed over (2026-12-24; eBay asks for dispatch
     * within a few working days). The setting «Outbound overdue» changes it.
     */
    public const HANDOVER_DAYS = 3;

    /** Default of the days after the sale a parcel may take to be delivered (2026-12-24); the same setting changes it. */
    public const DELIVERY_DAYS = 14;

    /**
     * Stefan 2026-12-24 «Lieferungen, die zu lange brauchen … getrennt nach Ein- und Ausgang»: the sales not handed over
     * $handoverDays after the sale, and those handed over but not delivered $deliveryDays after it.
     *
     * @param array<int|string, array{0: string, 1: string}> $open sale id → [stage, day of the sale Y-m-d]
     * @return array{handover: int, delivery: int}
     */
    public static function overdue(array $open, string $today, int $handoverDays = self::HANDOVER_DAYS, int $deliveryDays = self::DELIVERY_DAYS): array
    {
        $late = ['handover' => 0, 'delivery' => 0];

        foreach ($open as [$stage, $day]) {
            $kind = self::lateness($stage, $day, $today, $handoverDays, $deliveryDays);

            if ($kind !== null) {
                $late[$kind]++;
            }
        }

        return $late;
    }

    /**
     * The ids of the sales {@see self::overdue()} counts: what the tile's link shows (Gesamttest 1.9.1, Hinweis B).
     *
     * @param array<int|string, array{0: string, 1: string}> $open sale id → [stage, day of the sale Y-m-d]
     * @return list<int>
     */
    public static function lateIds(array $open, string $today, int $handoverDays = self::HANDOVER_DAYS, int $deliveryDays = self::DELIVERY_DAYS): array
    {
        $ids = [];

        foreach ($open as $id => [$stage, $day]) {
            if (self::lateness($stage, $day, $today, $handoverDays, $deliveryDays) !== null) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /** «handover» before the parcel left, «delivery» after, null when the sale is in time or has no day. */
    private static function lateness(string $stage, string $day, string $today, int $handoverDays, int $deliveryDays): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
            return null;
        }

        $days   = (int) round((strtotime($today) - strtotime($day)) / 86400);
        $before = array_slice(self::ALL, 0, (int) array_search(self::HANDOVER, self::ALL, true));

        if (in_array($stage, $before, true)) {
            return $days > $handoverDays ? 'handover' : null;
        }

        return in_array($stage, [self::HANDOVER, self::TRANSIT], true) && $days > $deliveryDays ? 'delivery' : null;
    }

    /**
     * The sales still on their way, as {@see self::overdue()} reads them.
     *
     * @param list<Sale> $sales
     * @return array<int, array{0: string, 1: string}>
     */
    public static function open(array $sales): array
    {
        $open = [];

        foreach ($sales as $sale) {
            if ($sale->stage !== self::DELIVERED) {
                $open[$sale->id] = [$sale->stage, $sale->day()];
            }
        }

        return $open;
    }
}
