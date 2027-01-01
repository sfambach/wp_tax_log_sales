<?php declare(strict_types=1);

namespace TaxmodSales\WordPress;

use TaxmodSales\Core\Sales;
use TaxmodSales\Core\Stage;
use TaxmodSales\Core\Offers;
use TaxmodSales\WordPress\Admin\OffersPage;
use TaxmodSales\WordPress\Admin\RecordedPage;
use TaxmodSales\WordPress\Admin\SalesPage;
use TaxmodSales\WordPress\Admin\StagePage;

/**
 * Wires the module into WordPress: its page inside the logistics navigation (area «Warenausgang», D-1260), the form
 * handlers and the roles it reads (D-1394).
 */
final class Plugin
{
    /** One source: the number of the plugin file (TAXMOD_SALES_VERSION); a literal here stayed at 0.0.43 through five releases. */
    public const VERSION = \TAXMOD_SALES_VERSION;

    /** The page's address, owned here so the boot names it without compiling the page (D-1187). */
    public const PAGE = 'taxmod-verkauf';

    /** D-1703: the letter of a sale's number (`V-<record>`), registered with the modeller's kinds of object number. */
    public const SALE_KIND = 'V';

    /**
     * The oldest modeller this release stands on (U3, W1-07): the gate asks it and the notice names it, so the two cannot drift.
     * A plain string — read before the modeller is loaded, it must name none of its classes (outage of 26.11.2026).
     *
     * D-1394: the one role table came with the modeller 0.2.118; dateCell and iconButton with 0.2.172 (D-1500); listHead with 0.2.180 (D-1526);
     * the rights table with 0.2.237 (D-1585); every button through ListPage::button with 0.2.304 (R12, D-1661);
     * Bar, Table and StatusBar with 0.2.313 (D-1665).
     */
    public const MIN_MODELLER = '1.9.11'; // a tab's `process` (Einstellungen › Prozesse, D-1861); D-1862: shipping methods show price and format in the offer's choice. Logistik 1.0: every logistics module needs Modeller 1.0. Before: Screen::list sections, head-less lists, tiles (wp-taxonomy-modeler#892);

    /** F62 (Stefan 28.12.2026): from this modeller on a step form marked `data-taxmod-leaves` asks before unsaved changes go (wp-taxonomy-modeler#1021); the Prüftor sets the released version. */
    public const LEAVES_MODELLER = '1.9.10';

    /** ` data-taxmod-leaves` for a step form where the modeller asks on it, else nothing (Angebot bearbeiten, Packen). */
    public static function leaves(): string
    {
        return class_exists(\Taxmod\WordPress\Plugin::class) && version_compare(\Taxmod\WordPress\Plugin::VERSION, self::LEAVES_MODELLER, '>=') ? ' data-taxmod-leaves' : '';
    }

    /** D-1690: sale numbers → their items' instruction addresses, see {@see SalesService::instructionsOf()}. */
    public const INSTRUCTIONS = 'taxmod_sales_instructions';

    /**
     * Shop S2: the postage scale for other modules (the eBay module sets it as its combined shipping):
     * `apply_filters('taxmod_sales_postage_scale', null)` → `['base' => 2.90, 'step' => 0.30, 'cap' => 5.90]` in Euro.
     */
    public const POSTAGE_SCALE = 'taxmod_sales_postage_scale';
    /** Shop S3: the public shop window (wp_tax_shop) asks for its catalogue here; the shop keeps no data of its own. */
    public const SHOP_CATALOG = 'taxmod_shop_catalog';

    /** The module's name in the role table's declarations. */
    public const ROLE_MODULE = 'sales';

    public function boot(): void
    {
        // Checked at runtime rather than with «Requires Plugins», like the other modules: the modeller lives in a versioned folder.
        add_action('plugins_loaded', [$this, 'bootWhenModellerIsThere']);
    }

    /** The node «Angebotsbausteine», read once per request: the filter below fires for every row of a tree list. 0 = none. */
    private static ?int $blockNode = null;

    /** `taxmod_node_home`: the offer blocks' node opens on their list in Offers (Stefan 22.12.); any other answer stays as it is. */
    public static function nodeHome(mixed $url, int $node = 0): mixed
    {
        if (is_string($url) && $url !== '' || $node <= 0) {
            return $url;
        }

        if (self::$blockNode === null) {
            $offers          = new OfferService();
            self::$blockNode = $offers->canOffer() ? $offers->blockNode() : 0;
        }

        return self::$blockNode > 0 && $node === self::$blockNode ? OffersPage::url(['view' => OffersPage::BLOCKS]) : $url;
    }

    public function bootWhenModellerIsThere(): void
    {
        if (! class_exists(\Taxmod\WordPress\Plugin::class, false) || version_compare(\Taxmod\WordPress\Plugin::VERSION, self::MIN_MODELLER, '<')) {
            add_action('admin_notices', static function (): void {
                echo '<div class="notice notice-error"><p>' . esc_html(sprintf(
                    /* translators: %s: the oldest Taxonomy Modeller version this release needs */
                    __('Taxmod Sales needs the active Taxonomy Modeller %s or newer.', 'taxmod-sales'),
                    self::MIN_MODELLER
                )) . '</p></div>';
            });

            return;
        }

        // D-1632: the right «Verkauf» and the role «Versand/Verkauf» are this module's, not the modeller's.
        SalesRights::boot();
        add_action('admin_init', [SalesService::class, 'handOverStructure']);
        add_action('wp_abilities_api_init', static fn () => (new FeesAbility())->register());
        add_action('wp_abilities_api_init', static fn () => (new OfferAbility())->register());
        // D-1394: the roles this module reads, so the modeller can say which are not set on this site.
        add_filter('taxmod_roles', static function (array $roles): array {
            foreach (Sales::ROLES as $group => $keys) {
                foreach ($keys as $key) {
                    $roles[] = ['module' => self::ROLE_MODULE, 'group' => $group, 'key' => $key, 'required' => true];
                }
            }

            // D-1528: the stage field comes with a model change; until then the stages are only read. D-1618: the packaging likewise; D-1690 the instructions.
            // INF-074: the offers and their standard texts, likewise optional until the model change is in.
            foreach ([Sales::STAGE_ROLES, Sales::PACKING_ROLES, Sales::SIZE_ROLES, Sales::METHOD_ROLES, Sales::INSTRUCTION_ROLES, Sales::PROFIT_ROLES, Offers::ROLES, Offers::OPTIONAL_ROLES] as $optional) {
                foreach ($optional as $group => $keys) {
                    foreach ($keys as $key) {
                        $roles[] = ['module' => self::ROLE_MODULE, 'group' => $group, 'key' => $key, 'required' => false];
                    }
                }
            }

            return $roles;
        });
        // D-1703: a sale's number is «V-<record>» on every screen and in the scan; the page has no view of one sale, so the scan
        // opens the list of all sales.
        // D-1705: the list «Nummernkreise» names the module of this letter.
        add_filter('taxmod_label_kind_details', static fn (mixed $details): array => (is_array($details) ? $details : []) + [self::SALE_KIND => ['module' => __('Sale', 'taxmod-sales'), 'printed' => false]]);
        add_filter('taxmod_label_kinds', static fn (mixed $kinds): array => (is_array($kinds) ? $kinds : []) + [self::SALE_KIND => __('Sale', 'taxmod-sales')]);
        // N2 (2.0): the logistics search finds sales by number «V-<record>», order number, buyer or article.
        add_filter('taxmod_logistics_search', [self::class, 'searchHits'], 10, 2);
        add_filter('taxmod_logistics_due_tiles', [SalesService::class, 'overdueTile']);
        add_filter('taxmod_config_tabs', [\TaxmodSales\WordPress\Admin\SettingsTab::class, 'register']);
        add_filter('taxmod_scan_links', static fn (mixed $links, mixed $kind, mixed $record): array => (is_array($links) ? $links : [])
            + ($kind === self::SALE_KIND && (int) $record > 0 ? [__('Open sales', 'taxmod-sales') => SalesPage::url(['tab' => 'all'])] : []), 10, 3);
        // Stefan 22.12.: the node «Angebotsbausteine» opens on this module's list of the blocks, before the stock module's whole tree.
        add_filter('taxmod_node_home', [self::class, 'nodeHome'], 5, 2);
        // D-1085: a module's page opens inside the logistics frame; the stock module draws the navigation.
        add_filter('taxmod_logistics_pages', static function (mixed $pages): array {
            $pages   = is_array($pages) ? $pages : [];
            // Stefan 28.12.2026: the area «Verkauf & Versand» in two groups like «Entwicklung & Fertigung» — «Verkauf › Angebote,
            // Verkäufe» and «Versand › Verkauft … Zugestellt»; the group «Versand» opens every stage («Alle»).
            $sale     = [__('Sale', 'taxmod-sales')];
            $shipping = [__('Shipping', 'taxmod-sales')];
            // INF-074, D-977: the offers before the sales — an offer comes before a sale.
            $pages[] = [
                'slug'       => OffersPage::SLUG,
                'label'      => __('Offers', 'taxmod-sales'),
                'area'       => 'outbound',
                'path'       => $sale,
                'position'   => 10,
                'capability' => SalesRights::SELL,
                'render'     => static fn (): string => (new OffersPage())->render(),
            ];
            $pages[] = [
                'slug'   => self::PAGE,
                'label'  => __('Sales', 'taxmod-sales'),
                'area'   => 'outbound',
                'path'   => $sale,
                'position' => 20,
                'capability' => SalesRights::SELL,
                'render' => static fn (): string => (new SalesPage())->render(),
            ];
            // Nacht-Review 12.12. (D-1611): the overview over every stage, also «Alle» at the end of the process bar.
            $pages[] = [
                'slug'       => StagePage::slug(StagePage::ALL),
                'label'      => __('Shipping', 'taxmod-sales'),
                'area'       => 'outbound',
                'path'       => $shipping,
                'position'   => 30,
                'head'       => true,
                'capability' => SalesRights::SELL,
                'render'     => static fn (): string => (new StagePage(StagePage::ALL))->render(),
            ];

            // D-1528: every step of the shipping is a screen of its own; the navigation shows its open sales from the last count.
            $counts = SalesService::stageCounts();
            $names  = StagePage::names();

            foreach (Stage::ALL as $at => $stage) {
                $step    = Stage::step($stage);
                $pages[] = [
                    'slug'     => StagePage::slug($stage),
                    'label'    => $counts === null ? $names[$step] : sprintf('%s (%s)', $names[$step], \Taxmod\WordPress\Admin\ListPage::number($counts[$step] ?? 0, 0)),
                    'area'     => 'outbound',
                    'path'     => $shipping,
                    'position' => 31 + $at,
                    // «Etikett» and «Übergeben» are part of «Packen» (Stefan 28.12.2026); their old addresses open it.
                    'hidden'   => $step !== $stage,
                    // Prozesse bündeln (Lager #859): the area opens «Packen» unless a start page is chosen.
                    'opens_area' => $stage === Stage::PACK,
                    'capability' => SalesRights::SELL,
                    'render'   => static fn (): string => (new StagePage($step))->render(),
                ];
            }

            // Stefan 20.12.2026 «einen Menüpunkt … bei den Einstellungen aufräumen»: the recorded sales, under Einstellungen › Aufräumen.
            $pages[] = [
                'slug'       => RecordedPage::SLUG,
                'label'      => __('Sales with late recording', 'taxmod-sales'),
                'area'       => 'settings',
                'path'       => [__('Cleanup', 'taxmod-sales')],
                'capability' => SalesRights::SELL,
                'render'     => static fn (): string => (new RecordedPage())->render(),
            ];

            return $pages;
        });

        // D-1258/D-1528: the Warenausgang's process bar on its tile page comes from here, before the eBay page's own (priority 10).
        add_filter('taxmod_logistics_process_bar', static fn (string $html, string $area): string => $area === 'outbound' && $html === '' && current_user_can(SalesRights::SELL)
            ? StagePage::bar(SalesService::stageCounts())
            : $html, 5, 2);

        // D-1690 (Idealbild P2): where a sold item's instructions live, for any channel's packing insert (eBay today). Only
        // addresses of published posts; nothing found, or a model that cannot tell, answers what came in. `mixed`: a filter's
        // arguments come from any caller.
        add_filter(self::INSTRUCTIONS, static function (mixed $found, mixed $numbers): mixed {
            if (! is_array($numbers)) {
                return $found;
            }

            try {
                return (new SalesService())->instructionsOf(array_values(array_map('strval', $numbers)));
            } catch (\TaxmodSales\Core\SalesError $error) {
                error_log('Taxmod Sales: instructions not read: ' . $error->getMessage());

                return $found;
            }
        }, 10, 2);

        // Shop S3: the catalogue of the public shop window — listed offers as products and variants. Read only when the shop
        // asks (one of its pages), cached for ten minutes; a refusal of the model leaves the shop empty, never broken.
        add_filter(self::SHOP_CATALOG, static function (mixed $previous): mixed {
            if (is_array($previous) && $previous !== []) {
                return $previous;
            }

            $cached = get_transient(self::SHOP_CATALOG);

            if (is_array($cached)) {
                return $cached;
            }

            try {
                $catalog = (new OfferService())->shopCatalog();
            } catch (\TaxmodSales\Core\SalesError $error) {
                error_log('Taxmod Sales: shop catalogue not read: ' . $error->getMessage());

                return [];
            }

            set_transient(self::SHOP_CATALOG, $catalog, 10 * MINUTE_IN_SECONDS);

            return $catalog;
        });

        // Shop S2: the postage scale, kept with the offers' defaults, for any channel that sets combined shipping.
        // 2.0 G4: the shipping method of a sale for the Versand module — the one chosen, else eBay's of the order; 0 for none.
        add_filter(SalesService::SALE_METHOD, static fn (mixed $previous, mixed $sale = 0): mixed => is_int($previous) && $previous > 0
            ? $previous
            : (($service = new SalesService())->canMethod() ? $service->methodOf(absint($sale)) : 0), 10, 2);
        add_filter(self::POSTAGE_SCALE, static function (mixed $previous): mixed {
            if (is_array($previous)) {
                return $previous;
            }

            $scale = OfferService::postageScale();

            return ['base' => $scale->base, 'step' => $scale->step, 'cap' => $scale->cap];
        });

        // D-1147: a sale's items (with the material choice) are drawn when its row opens, not with the list.
        add_filter('taxmod_list_details', static fn (?string $html, string $source, array $args): ?string => $source === SalesPage::DETAILS
            ? (new SalesPage())->listDetails($html, $source, $args)
            : $html, 10, 3);

        // ⚠️ *Only where admin-post.php answers (D-1187, D-1244); the page itself is named only inside the handler (D-1254).*
        if (self::handlesAdminActions()) {
            // Stage 1.5: the delivery note of a sale, printed from the browser — reads only.
            add_action('admin_post_' . \TaxmodSales\WordPress\Admin\DeliveryNotePage::ACTION, static fn () => (new \TaxmodSales\WordPress\Admin\DeliveryNotePage())->handle());

            foreach (OffersPage::ACTIONS as $action) {
                add_action('admin_post_' . $action, static fn () => (new OffersPage())->handle($action));
            }

            foreach (StagePage::ACTIONS as $action) {
                add_action('admin_post_' . $action, static fn () => (new StagePage(Stage::SOLD))->handle($action));
            }

            foreach (SalesPage::ACTIONS as $action) {
                // A booking goes through the stock, so it waits for the stock's other bookings like they wait for each other (D-1147).
                add_action('admin_post_' . $action, static fn () => class_exists(\TaxmodStock\WordPress\Plugin::class) && method_exists(\TaxmodStock\WordPress\Plugin::class, 'serially')
                    ? \TaxmodStock\WordPress\Plugin::serially(static fn () => (new SalesPage())->handle($action))
                    : (new SalesPage())->handle($action));
            }

            // Stefan 20.12.2026: giving a recorded sale real stock books in the stock — serially like every booking.
            foreach (RecordedPage::ACTIONS as $action) {
                add_action('admin_post_' . $action, static fn () => class_exists(\TaxmodStock\WordPress\Plugin::class) && method_exists(\TaxmodStock\WordPress\Plugin::class, 'serially')
                    ? \TaxmodStock\WordPress\Plugin::serially(static fn () => (new RecordedPage())->handle($action))
                    : (new RecordedPage())->handle($action));
            }
        }

        // Stefan 20.12.2026: after booking in, the next page asks about recorded sales of those materials. Booking in runs in
        // admin-post, admin-ajax or REST, so the materials are remembered in every request. The logistics pages remove every
        // admin notice (stock design 7.3, e2e 20.12.: the question never showed), so it is drawn at the top of the admin body.
        add_action('taxmod_stock_booked_in', [RecordedPage::class, 'rememberBookedIn']);
        add_action('in_admin_header', static function (): void {
            echo (new RecordedPage())->bookedInArea(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where drawn
        });
    }

    private static function handlesAdminActions(): bool
    {
        return ! method_exists(\Taxmod\WordPress\Plugin::class, 'handlesAdminActions') || \Taxmod\WordPress\Plugin::handlesAdminActions();
    }
    /**
     * N2 (2.0): sales whose order number, buyer or articles hold every word of the search, or whose number is «V-<record>».
     *
     * @return list<array{group: string, label: string, url: string}>
     */
    public static function searchHits(mixed $hits, mixed $term): array
    {
        $hits = is_array($hits) ? $hits : [];
        $term = mb_strtolower(trim((string) $term));

        if ($term === '' || ! class_exists(\TaxmodStock\WordPress\Admin\RecordPage::class) || ! current_user_can(SalesRights::SELL)) {
            return $hits;
        }

        try {
            $sales = (new SalesService())->sales();
        } catch (\Throwable) {
            return $hits;
        }

        $number = preg_match('/^' . self::SALE_KIND . '-?([1-9][0-9]*)$/i', $term, $m) === 1 ? (int) $m[1] : 0;
        $words  = array_values(array_filter(preg_split('/\s+/', $term) ?: []));
        $found  = 0;

        foreach ($sales as $sale) {
            $text = mb_strtolower(implode(' ', [$sale->number, $sale->buyer, ...array_map(static fn ($item): string => $item->label, $sale->items)]));

            if ($sale->id === $number || ($words !== [] && array_filter($words, static fn (string $word): bool => ! str_contains($text, $word)) === [])) {
                $hits[] = ['group' => __('Sales', 'taxmod-sales'), 'label' => trim(self::SALE_KIND . '-' . $sale->id . ' ' . $sale->number . ' · ' . $sale->buyer . ' · ' . $sale->soldOn, ' ·'),
                    'url' => \TaxmodStock\WordPress\Admin\RecordPage::url($sale->id)];

                if (++$found >= 30) {
                    break;
                }
            }
        }

        return $hits;
    }
}
