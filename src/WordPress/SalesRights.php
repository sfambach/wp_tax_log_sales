<?php declare(strict_types=1);

namespace TaxmodSales\WordPress;

use Taxmod\WordPress\Rights;

/**
 * The right «Verkauf» and the role «Versand/Verkauf»: the module's own, not the modeller's (D-1585, D-1632). The role also
 * carries «Versand», the right of the shipping module, as D-1585 shipped it. Touched only once the modeller is loaded.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/rechte/umzug.md
 */
final class SalesRights
{
    public const SELL = 'taxmod_sell';

    /** The right of the shipping module, named as its filter names are; the role holds it even while that module is off. */
    public const SHIP = 'taxmod_ship';

    /** Take back a sale's booking — the Storno of its Warenausgang (D-1693 (1)). */
    public const CANCEL = 'taxmod_sell_cancel';

    public static function boot(): void
    {
        add_filter(Rights::FILTER, static fn (array $rights): array => $rights + [self::SELL => __('Verkauf', 'taxmod-sales'), self::CANCEL => __('Verkauf stornieren', 'taxmod-sales')]);
        add_filter('taxmod_user_roles', [self::class, 'roles']);
    }

    /**
     * `taxmod_user_roles`: the role «Versand/Verkauf», as D-1585 shipped it in the modeller.
     *
     * @param array<string, array{name: string, rights: list<string>}> $roles
     * @return array<string, array{name: string, rights: list<string>}>
     */
    public static function roles(array $roles): array
    {
        return $roles + ['taxmod_sales' => ['name' => __('Taxmod: Versand/Verkauf', 'taxmod-sales'), 'rights' => [Rights::VIEW, Rights::WRITE_DATA, self::SELL, self::SHIP, self::CANCEL]]];
    }
}
