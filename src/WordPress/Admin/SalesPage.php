<?php declare(strict_types=1);

namespace TaxmodSales\WordPress\Admin;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\Table;
use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Tile\Tile;
use Taxmod\Core\Tile\TileTone;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\StatusBar;
use TaxmodSales\Core\Sale;
use TaxmodSales\Core\Sales;
use TaxmodSales\Core\SalesError;
use TaxmodSales\Core\SoldItem;
use TaxmodSales\Core\Stage;
use TaxmodSales\WordPress\Plugin;
use TaxmodSales\WordPress\SalesService;

/**
 * Logistik › Warenausgang › Verkäufe: every sale, its items' material, and its booking (D-1260). Drawn as the standard page
 * (S6): heading, process, tiles, then the list.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/verkauf/konzept.md §4, §8
 */
final class SalesPage
{
    public const ACTION = 'taxmod_sales';
    public const BULK_BOOK = 'taxmod_sales_bulk_book';
    public const BULK_ASSIGN = 'taxmod_sales_bulk_assign';
    /** D-1611: the way back of «Zuordnen» and «Buchen» as bulk actions too. */
    public const BULK_UNASSIGN = 'taxmod_sales_bulk_unassign';
    public const BULK_CANCEL = 'taxmod_sales_bulk_cancel';

    /** @var list<string> the admin-post actions this page answers */
    public const ACTIONS = [self::ACTION, self::BULK_BOOK, self::BULK_ASSIGN, self::BULK_UNASSIGN, self::BULK_CANCEL];

    private const NONCE = 'taxmod_sales';
    private const FORM = 'taxmod-sales-bulk';
    private const ALL = 'all';

    public function __construct(private readonly SalesService $service = new SalesService())
    {
    }

    public function render(): string
    {
        $screen = __('Verkäufe', 'taxmod-sales');
        $hint   = __('Ein Verkauf ist gebucht, wenn jeder Artikel ein Material hat und aus einem Bestandsposten abgegangen ist. Fehlt der Bestand, wird er zum Verkaufsdatum nacherfasst (D-1260).', 'taxmod-sales');
        $page   = static fn (array $sections, array $tiles = [], string $tabs = ''): string => ListPage::page($screen, $tiles, $sections, Plugin::VERSION, hint: $hint, tabs: $tabs);
        $missing = $this->service->missingRoles();

        if ($missing !== []) {
            return $page([['html' => '<div class="notice notice-warning inline"><p>' . esc_html__('Das Modell des Verkaufs ist noch nicht eingespielt. Es fehlen:', 'taxmod-sales')
                . ' <code>' . esc_html(implode(', ', $missing)) . '</code></p></div>']]);
        }

        try {
            $sales = $this->service->sales();
        } catch (SalesError $error) {
            return $page([['html' => '<div class="notice notice-error inline"><p>' . esc_html($error->getMessage()) . '</p></div>']]);
        }

        $tab    = $this->tab();
        $counts = Sales::counts($sales);
        $names  = self::stateNames();
        $steps  = array_map(static fn (string $state): array => [$state, $names[$state], $counts[$state]], Sale::STATES);
        $tabs   = StatusBar::process($steps, $tab, fn (string $slug): string => self::url(['tab' => $slug]), [], [self::ALL, __('Alle', 'taxmod-sales'), count($sales)]);
        $tiles  = array_map(fn (string $state): Tile => new Tile($names[$state], self::url(['tab' => $state]), (string) $counts[$state], [],
            $counts[$state] === 0 ? TileTone::Empty : ($state === Sale::BOOKED ? TileTone::Normal : TileTone::Alert)), Sale::STATES);
        $shown  = array_values(array_filter($sales, static fn (Sale $sale): bool => $tab === self::ALL || $sale->state() === $tab));

        return $page([['html' => $this->stockNotice() . $this->list($shown, $tab)]], $tiles, $tabs);
    }

    /**
     * admin-post: capability → nonce → validate → sanitize → act → back to the page (CD-5); as an act, so a failure ends with
     * a message on the page it came from (D-1254).
     */
    public function handle(string $action): void
    {
        $tab  = sanitize_key((string) ($_POST['tab'] ?? ''));
        $back = self::back(['tab' => $tab]);

        ListPage::act(function () use ($action, $tab): string {
            if (! current_user_can(\TaxmodSales\WordPress\SalesRights::SELL)) {
                ListPage::fail(__('Keine Berechtigung.', 'taxmod-sales'));
            }

            ListPage::nonce(self::NONCE);

            if ($action === self::BULK_BOOK) {
                $done = $this->each($this->ticked(), fn (int $sale) => $this->service->book($sale));

                return self::back(['tab' => $tab, 'msg' => 'booked', 'n' => $done['ok'], 'err' => $done['err'], 'why' => $done['why']]);
            }

            if ($action === self::BULK_UNASSIGN) {
                return self::back(['tab' => $tab, 'msg' => 'unassigned', 'n' => $this->service->unassignSales($this->ticked())]);
            }

            if ($action === self::BULK_CANCEL) {
                if (! ListPage::mayAct($this->bulkActions(), self::BULK_CANCEL)) {
                    ListPage::fail(__('Keine Berechtigung.', 'taxmod-sales'));
                }

                // From «Alle» the ticked rows may mix states: only booked sales are taken back.
                $booked = array_values(array_filter($this->ticked(), fn (int $id): bool => $this->service->sale($id)->state() === Sale::BOOKED));
                $done   = $this->each($booked, fn (int $id) => $this->service->cancel($id, wp_get_current_user()->display_name));

                return self::back(['tab' => $tab, 'msg' => 'cancelled', 'n' => $done['ok'], 'err' => $done['err'], 'why' => $done['why']]);
            }

            if ($action === self::BULK_ASSIGN) {
                return self::back(['tab' => $tab, 'msg' => 'assigned', 'n' => $this->bulkAssign()]);
            }

            $do = sanitize_key((string) ($_POST['do'] ?? ''));

            return match ($do) {
                'assign' => self::back(['tab' => $tab, 'msg' => 'assigned', 'n' => $this->service->assign(
                    absint($_POST['item'] ?? 0),
                    is_array($_POST['material'] ?? null) ? wp_unslash($_POST['material']) : [],
                    ! empty($_POST['same_article'])
                )]),
                'book'     => self::back(['tab' => $tab, 'msg' => 'booked', 'n' => $this->service->book(absint($_POST['sale'] ?? 0)) > 0 ? 1 : 0]),
                'unassign' => $this->done(fn () => $this->service->unassign(absint($_POST['item'] ?? 0)), $tab, 'unassigned'),
                'unassign_sale' => self::back(['tab' => $tab, 'msg' => 'unassigned', 'n' => $this->service->unassignSales([absint($_POST['sale'] ?? 0)])]),
                // D-1693: taking a booking back is a Storno and asks its own right, the one its button is drawn with.
                'cancel'   => ! current_user_can(\TaxmodSales\WordPress\SalesRights::CANCEL) ? ListPage::fail(__('Keine Berechtigung.', 'taxmod-sales')) : $this->done(fn () => $this->service->cancel(absint($_POST['sale'] ?? 0), wp_get_current_user()->display_name), $tab, 'cancelled'),
                default  => ListPage::fail(__('Unbekannte Aktion.', 'taxmod-sales')),
            };
        }, $back);
    }

    /**
     * @param list<int> $ids
     * @return array{ok: int, err: int, why: string}
     */
    private function each(array $ids, callable $work): array
    {
        return Bulk::each($ids, $work, static fn (\Throwable $e): string => $e->getMessage());
    }

    /** @return list<int> the ticked sales */
    private function ticked(): array
    {
        return array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));
    }

    /**
     * The bar's actions for a tab: forward and its way back side by side (D-1611); «Alle» offers all of them.
     *
     * @return array<string, string|array{0: string, 1: string, 2?: string}>
     */
    private function bulkActions(string $tab = self::ALL): array
    {
        $book   = $this->service->canBook();
        $all    = [
            self::BULK_BOOK     => $book ? __('Buchen', 'taxmod-sales') : null,
            self::BULK_UNASSIGN => [__('Zuordnung lösen', 'taxmod-sales'), \TaxmodSales\WordPress\SalesRights::SELL, __('Nicht gebuchte Artikel der gewählten Verkäufe verlieren ihr Material.', 'taxmod-sales')],
            self::BULK_CANCEL   => $book ? [__('Buchung zurücknehmen', 'taxmod-sales'), \TaxmodSales\WordPress\SalesRights::CANCEL, __('Der Warenausgang der gewählten gebuchten Verkäufe wird storniert, nacherfasster Bestand bleibt liegen (D-1262).', 'taxmod-sales')] : null,
        ];
        $wanted = match ($tab) {
            Sale::TO_ASSIGN => [self::BULK_UNASSIGN],
            Sale::TO_BOOK   => [self::BULK_BOOK, self::BULK_UNASSIGN],
            Sale::BOOKED    => [self::BULK_CANCEL],
            default         => array_keys($all),
        };

        return array_filter(array_intersect_key($all, array_flip($wanted)), static fn ($a): bool => $a !== null);
    }

    /** The bulk action «Material zuordnen»: one material for the items without one in the ticked sales. */
    private function bulkAssign(): int
    {
        $ticked    = array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));
        $submitted = is_array($_POST['material'] ?? null) ? wp_unslash($_POST['material']) : [];

        try {
            return $this->service->assignToSales($ticked, $submitted);
        } catch (SalesError $error) {
            ListPage::fail(match ($error->reason) {
                'nothing_chosen'    => __('Kein Material gewählt.', 'taxmod-sales'),
                'nothing_to_assign' => __('Die gewählten Verkäufe haben keinen Artikel ohne Material.', 'taxmod-sales'),
                /* translators: %s: the sale's number */
                'several_articles'  => sprintf(__('Verkauf %s hat verschiedene Artikel ohne Material – bitte einzeln zuordnen.', 'taxmod-sales'), $error->detail),
                default             => $error->getMessage(),
            });
        }
    }

    private function done(callable $work, string $tab, string $message): string
    {
        $work();

        return self::back(['tab' => $tab, 'msg' => $message]);
    }

    /**
     * Where an act goes back to: the stage page a sale's details were opened on (his report 2026-12-01: a change under
     * «Unterwegs» landed in «Verkäufe»), else this page's tab.
     *
     * @param array<string, string|int> $args
     */
    private static function back(array $args): string
    {
        $stage = sanitize_key((string) ($_POST['stage'] ?? ''));

        if (! in_array($stage, Stage::ALL, true)) {
            return self::url($args);
        }

        unset($args['tab']);

        return add_query_arg(array_filter($args, static fn ($v): bool => $v !== '' && $v !== 0), StagePage::url($stage));
    }

    /** @param list<Sale> $shown */
    private function list(array $shown, string $tab): string
    {
        $count = sprintf(_n('%d Verkauf', '%d Verkäufe', count($shown), 'taxmod-sales'), count($shown));
        $bulk  = $this->bulkActions($tab);
        // The hidden field stands before the bar: list-head.js finds the bar only right above the table (one row).
        $html  = self::message() . '<input type="hidden" name="tab" value="' . esc_attr($tab) . '" form="' . esc_attr(self::FORM) . '">'
            . Bar::bulk(self::FORM, self::NONCE, $bulk, $count, '', true, $tab === Sale::BOOKED ? [] : $this->bulkAssignDialog());
        $rows  = '';
        $names = self::stateNames();

        foreach ($shown as $sale) {
            $items = implode('<br>', array_map(static fn (SoldItem $item): string => esc_html(self::quantity($item->count) . ' × ' . $item->label)
                . ($item->material === null ? ' <em>(' . esc_html__('ohne Material', 'taxmod-sales') . ')</em>' : ''), $sale->items));

            $rows .= ListPage::row(self::FORM, (string) $sale->id, [
                ListPage::dateCell($sale->day()),
                esc_html($sale->platform . ' ' . $sale->number),
                esc_html($sale->buyer),
                $items,
                esc_html($names[$sale->state()]),
            // His report 2026-11-17 «lädt ewigkeiten … und passiert nichts»: every item without a material drew the modeller's
            // material choice with all materials, for every sale on the page. The details come when the row opens (D-1147).
            ], $this->unassignButton($sale, $tab) . $this->bookButton($sale, $tab), ListPage::lazyDetails(self::DETAILS, ['sale' => (string) $sale->id, 'tab' => $tab]));
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="7">' . esc_html__('Keine Verkäufe.', 'taxmod-sales') . '</td></tr>';
        }

        // Live-Check 64 (30.11.): beside the navigation «Artikel» kept almost nothing — the default actions width (21em) took the row,
        // so the actions column is narrow. Ranked columns hid Käufer and Stand already at 1137 px (Live-Check 64b), so none here.
        // Live-Check 65: fixed em widths left «Artikel» 52 px at 1137 px; shares of the row leave it about half of it at any width.
        return $html . Table::list([
            [__('Verkauft am', 'taxmod-sales'), '12%'],
            [__('Verkauf', 'taxmod-sales'), '16%'],
            [__('Käufer', 'taxmod-sales'), '14%'],
            [__('Artikel', 'taxmod-sales')],
            [__('Stand', 'taxmod-sales'), '10%'],
        ], $rows, '', false, '6em');
    }

    /** The source of the opened row's details (`taxmod_list_details`, D-1147). */
    public const DETAILS = 'taxmod_sales_sale';

    /**
     * admin-ajax, through the modeller's `ListPage::details()` (nonce checked there): capability → validate → one sale's items.
     *
     * @param array<string, string> $args
     */
    public function listDetails(?string $html, string $source, array $args): ?string
    {
        if ($source !== self::DETAILS) {
            return $html;
        }

        if (! current_user_can(\TaxmodSales\WordPress\SalesRights::SELL)) {
            return esc_html__('Nicht erlaubt.', 'taxmod-sales');
        }

        $tab   = sanitize_key($args['tab'] ?? '');
        $stage = sanitize_key($args['stage'] ?? '');

        try {
            return $this->details($this->service->sale(absint($args['sale'] ?? 0)), $tab === '' ? self::ALL : $tab, in_array($stage, Stage::ALL, true) ? $stage : '');
        } catch (SalesError $error) {
            return '<p>' . esc_html($error->getMessage()) . '</p>';
        }
    }

    /** The items of a sale, each without a material with its dialog «Material zuordnen». */
    private function details(Sale $sale, string $tab, string $stage = ''): string
    {
        $html = '<ul>';

        foreach ($sale->items as $item) {
            $state = match (true) {
                $item->isBooked()       => sprintf(__('gebucht aus Bestandsposten %d', 'taxmod-sales'), (int) $item->lot),
                $item->material !== null => sprintf(__('Material %d, nicht gebucht', 'taxmod-sales'), (int) $item->material),
                default                 => __('ohne Material', 'taxmod-sales'),
            };
            $html .= '<li>' . esc_html(self::quantity($item->count) . ' × ' . $item->label . ' — ' . $state)
                . match (true) {
                    $item->isBooked()        => '',
                    $item->material !== null => ' ' . $this->postButton(['do' => 'unassign', 'item' => $item->id, 'tab' => $tab] + ($stage === '' ? [] : ['stage' => $stage]), __('Zuordnung lösen', 'taxmod-sales'),
                        __('Material dieses Artikels wieder entfernen?', 'taxmod-sales'), 'editor-unlink'),
                    default                  => ' ' . $this->assignAction($item, $tab, $stage),
                } . '</li>';
        }

        return $html . '</ul>';
    }

    private function assignAction(SoldItem $item, string $tab, string $stage = ''): string
    {
        $form = 'taxmod-sales-assign-' . $item->id;
        $body = $this->service->materialControl($item->id, $form)
            . '<p><label>' . ListPage::field(InputKind::Tick, 'same_article', '1', ['checked' => true, 'form' => $form]) . ' '
            . esc_html__('Gleiche Artikel ohne Material mit zuordnen', 'taxmod-sales') . '</label></p>';

        return '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="do" value="assign">'
            . '<input type="hidden" name="item" value="' . esc_attr((string) $item->id) . '"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">'
            . ($stage === '' ? '' : '<input type="hidden" name="stage" value="' . esc_attr($stage) . '">')
            . ListPage::dialogAction('taxmod-sales-assign-dialog-' . $item->id, __('Material zuordnen', 'taxmod-sales'), __('Material zuordnen', 'taxmod-sales'),
                $body, 'go', '1', __('Zuordnen', 'taxmod-sales'), $form)
            . '</form>';
    }

    /**
     * The bulk choice «Material zuordnen …» (his word 2026-12-01 «mehrfach aktion material zuordnen gleichen positionen»): the
     * same material choice as a single item's dialog, joining the bar's form, so the ticked sales travel with it (D-1403).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function bulkAssignDialog(): array
    {
        $switch = self::FORM . '-assign';
        $label  = __('Material zuordnen …', 'taxmod-sales');
        $body   = $this->service->materialControl(0, self::FORM)
            . '<p class="description">' . esc_html__('Alle Artikel ohne Material in den gewählten Verkäufen bekommen dieses Material.', 'taxmod-sales') . '</p>';

        return [$switch => [$label, ListPage::dialogAction($switch, $label, __('Material zuordnen: gewählte Verkäufe', 'taxmod-sales'),
            $body, 'action', self::BULK_ASSIGN, __('Zuordnen', 'taxmod-sales'), self::FORM)]];
    }

    /** D-1611: the row's way back of «Zuordnen» — every item with a material and not booked forgets it. */
    private function unassignButton(Sale $sale, string $tab): string
    {
        if (Sales::assignedOf([$sale], [$sale->id]) === []) {
            return '';
        }

        /* translators: %s: the sale's number */
        return $this->postButton(['do' => 'unassign_sale', 'sale' => $sale->id, 'tab' => $tab], __('Zuordnung lösen', 'taxmod-sales'),
            sprintf(__('Material aller nicht gebuchten Artikel von Verkauf %s wieder entfernen?', 'taxmod-sales'), $sale->number), 'editor-unlink');
    }

    private function bookButton(Sale $sale, string $tab): string
    {
        if (! $this->service->canBook()) {
            return '';
        }

        return match ($sale->state()) {
            /* translators: %s: the sale's number */
            Sale::TO_BOOK => $this->postButton(['do' => 'book', 'sale' => $sale->id, 'tab' => $tab], __('Buchen', 'taxmod-sales'),
                sprintf(__('Verkauf %s buchen? Fehlender Bestand wird zum Verkaufsdatum nacherfasst.', 'taxmod-sales'), $sale->number), ListPage::ICON_STORE),
            /* translators: %s: the sale's number */
            Sale::BOOKED  => ! current_user_can(\TaxmodSales\WordPress\SalesRights::CANCEL) ? '' : $this->postButton(['do' => 'cancel', 'sale' => $sale->id, 'tab' => $tab], __('Buchung zurücknehmen', 'taxmod-sales'),
                sprintf(__('Buchung von Verkauf %s zurücknehmen? Der Warenausgang wird storniert, nacherfasster Bestand bleibt liegen (D-1262).', 'taxmod-sales'), $sale->number), ListPage::ICON_UNDO),
            default       => '',
        };
    }

    /**
     * A one-button form (an icon square, D-1500) that asks first in the shared dialog (K3) and posts to this page's handler.
     *
     * @param array<string, string|int> $fields
     */
    private function postButton(array $fields, string $label, string $question, string $icon): string
    {
        $hidden = '';

        foreach ($fields as $name => $value) {
            $hidden .= '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
        }

        return '<form method="post" class="taxmod-acts" action="' . esc_url(admin_url('admin-post.php')) . '" ' . ListPage::confirm($question) . '>'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . $hidden
            . ListPage::iconButton($icon, $label) . '</form>';
    }

    private function stockNotice(): string
    {
        return $this->service->canBook() ? '' : '<div class="notice notice-warning inline"><p>'
            . esc_html__('Buchen braucht Taxmod Stock mit den Verkaufsbuchungen; bis dahin lässt sich nur das Material zuordnen.', 'taxmod-sales') . '</p></div>';
    }

    public static function message(): string
    {
        $n = absint($_GET['n'] ?? 0);

        return Bulk::notice() . match (Bulk::nothingDone() ? '' : sanitize_key((string) ($_GET['msg'] ?? ''))) {
            /* translators: %d: number of sold items */
            'assigned' => '<div class="notice notice-success inline"><p>' . esc_html(sprintf(_n('Material an %d Artikel zugeordnet.', 'Material an %d Artikel zugeordnet.', $n, 'taxmod-sales'), $n)) . '</p></div>',
            /* translators: %d: number of sales */
            /* translators: %d: number of sold items */
            'unassigned' => '<div class="notice notice-success inline"><p>' . esc_html($n === 0 ? __('Zuordnung gelöst.', 'taxmod-sales') : sprintf(_n('Zuordnung an %d Artikel gelöst.', 'Zuordnung an %d Artikeln gelöst.', $n, 'taxmod-sales'), $n)) . '</p></div>',
            /* translators: %d: number of sales */
            'cancelled'  => '<div class="notice notice-success inline"><p>' . esc_html($n === 0 ? __('Buchung zurückgenommen.', 'taxmod-sales') : sprintf(_n('Buchung von %d Verkauf zurückgenommen.', 'Buchung von %d Verkäufen zurückgenommen.', $n, 'taxmod-sales'), $n)) . '</p></div>',
            'booked'   => '<div class="notice notice-success inline"><p>' . esc_html(sprintf(_n('%d Verkauf gebucht.', '%d Verkäufe gebucht.', $n, 'taxmod-sales'), $n)) . '</p></div>',
            default    => '',
        };
    }

    /** @return array<string, string> */
    private static function stateNames(): array
    {
        return [
            Sale::TO_ASSIGN => __('Zuzuordnen', 'taxmod-sales'),
            Sale::TO_BOOK   => __('Zu buchen', 'taxmod-sales'),
            Sale::BOOKED    => __('Gebucht', 'taxmod-sales'),
        ];
    }

    private function tab(): string
    {
        $tab = sanitize_key((string) ($_GET['tab'] ?? ''));

        return in_array($tab, [...Sale::STATES, self::ALL], true) ? $tab : Sale::TO_ASSIGN;
    }

    private static function quantity(float $count): string
    {
        return ListPage::number($count, 2);
    }

    /** @param array<string, string|int> $args */
    public static function url(array $args): string
    {
        return add_query_arg(array_filter(['page' => 'taxmod-lager-modul', 'module' => Plugin::PAGE] + $args, static fn ($v): bool => $v !== '' && $v !== 0), admin_url('admin.php'));
    }
}
