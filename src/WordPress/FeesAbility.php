<?php declare(strict_types=1);

namespace TaxmodSales\WordPress;

/**
 * N22a (2.0, provisional): the sales' fees from eBay, where a sale holds none — a data act, so a dry run first and the real
 * run only with his yes.
 */
final class FeesAbility
{
    public const NAME = 'taxmod-sales/fees-from-ebay';

    public function register(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        wp_register_ability(self::NAME, [
            'label'               => __('Fill sale fees from eBay', 'taxmod-sales'),
            'description'         => 'N22a. For every sale without «Gebühren» whose external number is an eBay order, reads what eBay charged (totalMarketplaceFee, orders up to two years back, at most 500 per run) and, with dry_run=false, writes it into «Gebühren» in one act (undo_act). A fee already there is never changed. dry_run (default true) answers asked (sales without a fee) and filled (sale, number, fee) only.',
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => ['dry_run' => ['type' => 'boolean', 'default' => true]],
                'additionalProperties' => false,
            ],
            'execute_callback'    => static function (mixed $input = null): mixed {
                try {
                    return (new SalesService())->feesFromEbay(! is_array($input) || ($input['dry_run'] ?? true) !== false);
                } catch (\Throwable $e) {
                    return new \WP_Error('taxmod_sales_refused', $e->getMessage());
                }
            },
            'permission_callback' => static fn (): bool => current_user_can(\Taxmod\WordPress\Rights::CONFIGURE),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
        ]);
    }
}
