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
     * a company, D-1487; none = eBay), the postage with tracking and the shipping policy (Stefan 07.12.). The closure handed to
     * {@see self::of()} answers 0 for one that is not set.
     */
    public const OPTIONAL_ROLES = [
        'fields' => ['offer_category', 'block_position', 'project_repository', 'offer_channel', 'offer_postage_tracked', 'offer_shipping_policy'],
    ];

    /**
     * @param \Closure(string): int                  $field   role → field id
     * @param array<int, array<int, list<string>>>   $records record → relation → values, the node «Angebote»
     * @param array<int, array<int, float>>          $numbers record → field → number (count, price, postage as read by the modeller)
     * @return list<Offer> newest first
     */
    public static function of(\Closure $field, array $records, array $numbers): array
    {
        $out = [];

        foreach ($records as $id => $values) {
            $first    = static fn (string $role): string => trim((string) ($values[$field($role)][0] ?? ''));
            $number   = static fn (string $role): ?float => $numbers[$id][$field($role)] ?? null;
            $material = (int) $first('offer_material');

            $out[] = new Offer(
                (int) $id,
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
                $number('offer_postage_tracked'),
                $first('offer_shipping_policy'),
            );
        }

        usort($out, static fn (Offer $a, Offer $b): int => $b->id <=> $a->id);

        return $out;
    }

    /**
     * The standard texts in their order: by «Reihenfolge», then by age.
     *
     * @param \Closure(string): int                $field
     * @param array<int, array<int, list<string>>> $blocks record → relation → values, the node «Angebotsbausteine»
     * @return list<string>
     */
    public static function blocks(\Closure $field, array $blocks): array
    {
        $rows = [];

        foreach ($blocks as $id => $values) {
            $text = (string) ($values[$field('block_text')][0] ?? '');

            if (trim($text) !== '') {
                $position = $values[$field('block_position')][0] ?? '';
                $rows[]   = [is_numeric($position) ? (float) $position : PHP_FLOAT_MAX, (int) $id, $text];
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(static fn (array $row): string => $row[2], $rows);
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
