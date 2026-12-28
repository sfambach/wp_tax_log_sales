<?php declare(strict_types=1);

namespace TaxmodSales\Core;

/**
 * The offers read from the model's raw records (INF-074) — the one place that turns field ids into {@see Offer}, and the text
 * blocks into their order.
 */
final class Offers
{
    /**
     * Optional until the model change is in: the node «Angebote» with its fields, the node «Angebotsbausteine» (standard texts
     * with placeholders, his word 2026-12-04: «Felder, in denen wir die Standardtexte einfüllen können») and, for the
     * placeholder {github}, the project's repository.
     */
    public const ROLES = [
        'nodes'  => ['offer', 'offer_block'],
        'fields' => ['offer_material', 'offer_count', 'offer_price', 'offer_postage', 'offer_text', 'offer_ebay_offer', 'offer_listing', 'block_text'],
    ];

    /**
     * Optional on top: the eBay category kept at the offer (without it eBay suggests one each time), the order of the blocks
     * (without it their age), where a project names its repository (a text or an address), and the offer's channel (Shop S2,
     * a company, D-1487; none = eBay) and the shipping methods offered (Stefan 07.12.). The closure handed to
     * {@see self::of()} answers 0 for one that is not set.
     */
    public const OPTIONAL_ROLES = [
        'fields' => ['offer_category', 'block_position', 'project_repository', 'offer_channel', 'offer_methods', 'block_usage', 'offer_main', 'offer_cap', 'offer_shown'],
    ];

    /**
     * @param \Closure(string): int                  $field   role → field id
     * @param array<int, array<int, list<string>>>   $records record → relation → values, the node «Angebote»
     * @param array<int, array<int, float>>          $numbers record → field → number (count, price, postage as read by the modeller)
     * @return list<Offer> newest first
     */
    public static function of(\Closure $field, array $records, array $numbers): array
    {
        $out  = [];
        $main = $field('offer_main');

        foreach ($records as $id => $values) {
            $out[(int) $id] = self::one($field, (int) $id, $values, $numbers[$id] ?? []);
        }

        // Stefan 28.12. (Mehrfachangebot): a platform row takes everything but its channel, its own price and its state at the
        // platform from its head. A row whose head is gone, or is a row itself, stands as an offer of its own.
        foreach ($records as $id => $values) {
            $head   = $main > 0 ? (int) ($values[$main][0] ?? 0) : 0;
            $of     = $out[$head] ?? null;
            $nested = $head > 0 && (int) ($records[$head][$main][0] ?? 0) > 0;

            if ($head === (int) $id || $of === null || $nested) {
                continue;
            }

            $row            = $out[(int) $id];
            $out[(int) $id] = new Offer($row->id, $of->title, $of->material, $of->count, $row->price ?? $of->price, $of->postage, $of->text,
                $row->category !== '' ? $row->category : $of->category, $row->ebayOffer, $row->listing, $row->company, $of->methods, $head, $row->price !== null, $row->shown, $row->cap);
        }

        $out = array_values($out);
        usort($out, static fn (Offer $a, Offer $b): int => $b->id <=> $a->id);

        return $out;
    }

    /**
     * The members of each head: the head first, then its platform rows by age.
     *
     * @param list<Offer> $offers
     * @return array<int, list<Offer>> head → its members
     */
    public static function groups(array $offers): array
    {
        usort($offers, static fn (Offer $a, Offer $b): int => $a->id <=> $b->id);
        $out = [];

        foreach ($offers as $offer) {
            if ($offer->main === null) {
                $out[$offer->id] = [$offer];
            }
        }

        foreach ($offers as $offer) {
            if ($offer->main !== null && isset($out[$offer->main])) {
                $out[$offer->main][] = $offer;
            }
        }

        krsort($out);

        return $out;
    }

    /** @param array<int, list<string>> $values @param array<int, float> $numbers */
    private static function one(\Closure $field, int $id, array $values, array $numbers): Offer
    {
        $first    = static fn (string $role): string => trim((string) ($values[$field($role)][0] ?? ''));
        $number   = static fn (string $role): ?float => $field($role) > 0 ? ($numbers[$field($role)] ?? null) : null;
        $material = (int) $first('offer_material');

        return new Offer(
            $id,
            $first('label'),
            $material > 0 ? $material : null,
            (float) ($number('offer_count') ?? 0),
            $number('offer_price'),
            $number('offer_postage'),
            (string) ($values[$field('offer_text')][0] ?? ''),
            $first('offer_category'),
            $first('offer_ebay_offer'),
            $first('offer_listing'),
            ((int) $first('offer_channel')) ?: null,
            array_values(array_filter(array_map('intval', $values[$field('offer_methods')] ?? []))),
            null,
            true,
            $number('offer_shown'),
            $number('offer_cap'),
        );
    }

    /**
     * The standard texts in their order: by «Reihenfolge», then by age.
     *
     * @param \Closure(string): int                $field
     * @param array<int, array<int, list<string>>> $blocks record → relation → values, the node «Angebotsbausteine»
     * @param list<string>                         $uses   stage 2.0: what the text asks ({@see self::serves()}); empty: all
     * @return list<string>
     */
    public static function blocks(\Closure $field, array $blocks, array $uses = []): array
    {
        return array_values(array_map(static fn (array $row): string => $row['text'], array_filter(self::blockRows($field, $blocks),
            static fn (array $row): bool => trim($row['text']) !== '' && self::serves($row['usage'], $uses))));
    }

    /** Stage 2.0 item 68 (provisional): what a new offer of a kit (Bausatz) asks of the blocks, and of anything else built. */
    public const USE_OFFER = 'Angebot';

    public const USE_KIT = 'Angebot Bausatz';

    public const USE_BUILT = 'Angebot bestückt';

    /**
     * Stage 2.0 items 66/68 (provisional): a block without «Verwendung» serves every text; one with it only where one of its
     * uses is asked (case and spaces ignored). Nothing asked: every block.
     *
     * @param list<string> $usage the block's uses
     * @param list<string> $uses  what the text asks
     */
    public static function serves(array $usage, array $uses): bool
    {
        $norm  = static fn (string $u): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $u) ?? $u));
        $usage = array_values(array_filter(array_map($norm, $usage)));

        return $usage === [] || $uses === [] || array_intersect($usage, array_map($norm, $uses)) !== [];
    }

    /**
     * Every block in its order (position, then age) with its name and text — the list «Angebotsbausteine» shows also the empty
     * ones, so none hides from him.
     *
     * @param \Closure(string): int                $field  role → field id (0 when an optional one is not set)
     * @param array<int, array<int, list<string>>> $blocks record → relation → values
     * @return list<array{id: int, name: string, text: string, position: string, usage: list<string>}>
     */
    public static function blockRows(\Closure $field, array $blocks, int $label = 0): array
    {
        $rows = [];

        foreach ($blocks as $id => $values) {
            $position = (string) ($values[$field('block_position')][0] ?? '');
            $rows[]   = [is_numeric($position) ? (float) $position : PHP_FLOAT_MAX, (int) $id, [
                'id'       => (int) $id,
                'name'     => $label > 0 ? (string) ($values[$label][0] ?? '') : '',
                'text'     => (string) ($values[$field('block_text')][0] ?? ''),
                'position' => $position,
                'usage'    => $field('block_usage') > 0 ? array_values(array_map('strval', $values[$field('block_usage')] ?? [])) : [],
            ]];
        }

        usort($rows, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(static fn (array $row): array => $row[2], $rows);
    }

    /** @param list<Offer> $offers @return array<string, int> state → number of offers */
    public static function counts(array $offers): array
    {
        $counts = array_fill_keys(Offer::STATES, 0);

        foreach ($offers as $offer) {
            $counts[$offer->state()]++;
        }

        return $counts;
    }
}
