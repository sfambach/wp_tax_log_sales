<?php declare(strict_types=1);

namespace TaxmodSales\Core;

/**
 * Where a sale stands in the Warenausgang (D-1528): one process for every channel, the stage a field of the sale. The keys are
 * the role names of the stage constants (D-1394); their order is the process.
 *
 * Stefan 28.12.2026 («Etiketten … ist Teil des Verpackens»): postage and label belong to «Packen», and «Übergeben» is the step from
 * «Packen» to «Unterwegs» — the stock leaves and eBay hears of the parcel there. The constants «Etikett» and «Übergeben» stay in
 * the model for sales stored with them; they are read as «Packen».
 *
 * ```mermaid
 * flowchart LR
 *   S[Verkauft] --> B[Bereitstellung] --> P[Packen] -->|Übergeben| W[Unterwegs] --> Z[Zugestellt]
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

    /** Every stage constant the model holds, in the order of the process (D-1528). */
    public const ALL = [self::SOLD, self::PROVIDE, self::PACK, self::LABEL, self::HANDOVER, self::TRANSIT, self::DELIVERED];

    /** The stages a sale steps through (Stefan 28.12.2026): one screen and one menu point each. */
    public const STEPS = [self::SOLD, self::PROVIDE, self::PACK, self::TRANSIT, self::DELIVERED];

    /** Stages no sale is put into any more; a sale stored with one stands in «Packen» (Stefan 28.12.2026). */
    private const MERGED = [self::LABEL => self::PACK, self::HANDOVER => self::PACK];

    /**
     * The eBay shipping page's own stages (`taxmod_ebay_stages`, D-985), read only until they are carried over: «open» knew no
     * material or provision, «packed» waited for its label, «shipped» was on its way.
     */
    private const FROM_EBAY = ['open' => self::SOLD, 'packed' => self::PACK, 'shipped' => self::TRANSIT, 'received' => self::DELIVERED];

    public static function fromEbay(string $ebayStage): ?string
    {
        return self::FROM_EBAY[$ebayStage] ?? null;
    }

    /** The step a stored stage stands for: «Etikett» and «Übergeben» are read as «Packen». */
    public static function step(string $stage): string
    {
        return self::MERGED[$stage] ?? $stage;
    }

    public static function next(string $stage): ?string
    {
        $at = array_search(self::step($stage), self::STEPS, true);

        return $at === false ? null : (self::STEPS[$at + 1] ?? null);
    }

    public static function previous(string $stage): ?string
    {
        $at = array_search(self::step($stage), self::STEPS, true);

        return $at === false || $at === 0 ? null : self::STEPS[$at - 1];
    }

    /** «Übergeben» (Stefan 28.12.2026): the step from «Packen» on to «Unterwegs», where the stock leaves and eBay hears of it. */
    public static function handsOver(string $from, string $to): bool
    {
        return self::step($from) === self::PACK && $to === self::TRANSIT;
    }

    /** The way back over «Übergeben»: from «Unterwegs» to «Packen», where the goods issue is cancelled. */
    public static function takesBack(string $from, string $to): bool
    {
        return $from === self::TRANSIT && $to === self::PACK;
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
        $groups = array_fill_keys(self::STEPS, []);

        foreach ($sales as $sale) {
            if (in_array($sale->id, $ids, true) && isset($groups[self::step($sale->stage)])) {
                $groups[self::step($sale->stage)][] = $sale->id;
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
        $counts = array_fill_keys(self::STEPS, 0);

        foreach ($sales as $sale) {
            $counts[self::step($sale->stage)]++;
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

        $days  = (int) round((strtotime($today) - strtotime($day)) / 86400);
        $stage = self::step($stage);

        if (in_array($stage, [self::SOLD, self::PROVIDE, self::PACK], true)) {
            return $days > $handoverDays ? 'handover' : null;
        }

        return $stage === self::TRANSIT && $days > $deliveryDays ? 'delivery' : null;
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
