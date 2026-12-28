<?php declare(strict_types=1);

namespace TaxmodSales\WordPress\Admin;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\Table;
use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\Link;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\ObjectNumber;
use Taxmod\WordPress\Admin\StatusBar;
use TaxmodSales\Core\Profit;
use TaxmodSales\Core\Sale;
use TaxmodSales\Core\Sales;
use TaxmodSales\Core\SalesError;
use TaxmodSales\Core\SoldItem;
use TaxmodSales\Core\Stage;
use TaxmodSales\WordPress\Plugin;
use TaxmodSales\WordPress\SalesService;

/**
 * Logistik › Warenausgang › Verkäufe: every sale, its items' material, and its booking (D-1260). Drawn as the standard page
 * (S6): heading, process, then the list — no tiles, they only repeated the numbers of the process bar (Nacht-Review 12.12., D12).
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/verkauf/konzept.md §4, §8
 */
final class SalesPage
{
    public const ACTION = 'taxmod_sales';
    public const BULK_BOOK = 'taxmod_sales_bulk_book';
    public const BULK_ASSIGN = 'taxmod_sales_bulk_assign';
    /** Stage 1.5 «Verkauf von Hand». */
    public const MANUAL = 'taxmod_sales_manual';
    /** D-1611: the way back of «Zuordnen» and «Buchen» as bulk actions too. */
    public const BULK_UNASSIGN = 'taxmod_sales_bulk_unassign';
    public const BULK_CANCEL = 'taxmod_sales_bulk_cancel';

    /** @var list<string> the admin-post actions this page answers */
    public const ACTIONS = [self::ACTION, self::BULK_BOOK, self::BULK_ASSIGN, self::BULK_UNASSIGN, self::BULK_CANCEL, self::MANUAL];

    private const NONCE = 'taxmod_sales';
    private const FORM = 'taxmod-sales-bulk';
    private const ALL = 'all';

    public function __construct(private readonly SalesService $service = new SalesService())
    {
    }

    public function render(): string
    {
        $screen = __('Sales', 'taxmod-sales');
        $hint   = __('A sale is booked when every item has a material and has left a stock lot. Without stock it is refused; only sales before 20.12.2026 still record missing stock at the sale date (D-1260, D-1800).', 'taxmod-sales');
        // Stefan 21.12. (G23): the page kind «list», not the old parts.
        $page   = static fn (array $sections, string $tabs = ''): string => Screen::list($screen, $sections, $tabs, Plugin::VERSION, hint: $hint);
        $missing = $this->service->missingRoles();

        if ($missing !== []) {
            return $page([['html' => '<div class="notice notice-warning inline"><p>' . esc_html__('The sales model is not installed yet. Missing:', 'taxmod-sales')
                . ' <code>' . esc_html(implode(', ', $missing)) . '</code></p></div>']]);
        }

        try {
            $sales = $this->service->sales();
        } catch (SalesError $error) {
            return $page([['html' => '<div class="notice notice-error inline"><p>' . esc_html(self::reason($error)) . '</p></div>']]);
        }

        $tab    = $this->tab();
        $counts = Sales::counts($sales);
        $names  = self::stateNames();
        $steps  = array_map(static fn (string $state): array => [$state, $names[$state], $counts[$state]], Sale::STATES);
        $tabs   = StatusBar::process($steps, $tab, fn (string $slug): string => self::url(['tab' => $slug]), [], [self::ALL, __('All', 'taxmod-sales'), count($sales)]);
        $shown  = array_values(array_filter($sales, static fn (Sale $sale): bool => $tab === self::ALL || $sale->state() === $tab));

        return $page([['html' => $this->stockNotice() . $this->list($shown, $tab)]], $tabs);
    }

    /**
     * admin-post: capability → nonce → validate → sanitize → act → back to the page (CD-5); as an act, so a failure ends with
     * a message on the page it came from (D-1254).
     */
    public function handle(string $action): void
    {
        $tab  = sanitize_key((string) ($_POST['tab'] ?? ''));
        $back = self::back(['tab' => $tab]);

        $work = function () use ($action, $tab): string {
            if (! current_user_can(\TaxmodSales\WordPress\SalesRights::SELL)) {
                ListPage::fail(__('No permission.', 'taxmod-sales'));
            }

            // VK11 (Ablauf-Test 23.12.): «Verkauft» offers the way back of a sale in its own bar — that form carries the stage page's nonce.
            ListPage::nonce($action !== self::ACTION && isset($_POST['stage']) ? StagePage::NONCE : self::NONCE);

            if (in_array($action, [self::BULK_BOOK, self::BULK_UNASSIGN, self::BULK_CANCEL], true) && $this->ticked() === []) {
                ListPage::fail(__('No sale selected.', 'taxmod-sales'));
            }

            if ($action === self::BULK_BOOK) {
                // Nacht-Review 12.12., A12: from «Alle» the ticked rows may mix states — a sale that is not «Zu buchen» is refused
                // with its state (a booked one was booked again as an empty goods issue and counted as success).
                $states = $this->states();
                $done   = $this->each($this->ticked(), fn (int $sale) => $this->service->book($this->inState($sale, Sale::TO_BOOK, $states)));
                Bulk::remember(__('Book: not everything was booked', 'taxmod-sales'), $done, fn (int $sale): array => $this->reportRow($sale));

                return self::back(['tab' => $tab, 'msg' => 'booked', 'n' => $done['ok'], 'err' => $done['err'], 'why' => $done['why']]);
            }

            if ($action === self::BULK_UNASSIGN) {
                return self::back(['tab' => $tab, 'msg' => 'unassigned', 'n' => $this->unassigned($this->ticked())]);
            }

            if ($action === self::BULK_CANCEL) {
                if (! ListPage::mayAct($this->bulkActions(), self::BULK_CANCEL)) {
                    ListPage::fail(__('No permission.', 'taxmod-sales'));
                }

                // From «Alle» the ticked rows may mix states: only booked sales are taken back; the others are named as not done
                // (Nacht-Review 12.12., A12: they were left out in silence and the page said «Buchung zurückgenommen.»).
                $states = $this->states();
                $done   = $this->each($this->ticked(), fn (int $id) => $this->service->cancel($this->inState($id, Sale::BOOKED, $states), wp_get_current_user()->display_name));
                Bulk::remember(__('Undo booking: not everything was undone', 'taxmod-sales'), $done, fn (int $sale): array => $this->reportRow($sale));

                return self::back(['tab' => $tab, 'msg' => 'cancelled', 'n' => $done['ok'], 'err' => $done['err'], 'why' => $done['why']]);
            }

            if ($action === self::MANUAL) {
                $in = is_array($_POST['manual'] ?? null) ? wp_unslash($_POST['manual']) : [];
                $this->service->createManual(sanitize_text_field((string) ($in['platform'] ?? '')), sanitize_text_field((string) ($in['buyer'] ?? '')),
                    sanitize_text_field((string) ($in['date'] ?? '')), sanitize_text_field((string) ($in['article'] ?? '')),
                    (float) (\Taxmod\Core\Renderer\DecimalText::typed((string) ($in['count'] ?? '')) ?? '0'), is_array($_POST['manual_material'] ?? null) ? wp_unslash($_POST['manual_material']) : []);

                return self::back(['tab' => Sale::TO_ASSIGN, 'msg' => 'manual']);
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
                'book'     => self::back(['tab' => $tab, 'msg' => 'booked', 'n' => $this->booked(absint($_POST['sale'] ?? 0))]),
                'unassign' => $this->done(fn () => $this->service->unassign(absint($_POST['item'] ?? 0)), $tab, 'unassigned'),
                'remove_manual' => $this->done(fn () => $this->service->removeManual(absint($_POST['sale'] ?? 0)), $tab, 'removed'),
                'unassign_sale' => self::back(['tab' => $tab, 'msg' => 'unassigned', 'n' => $this->unassigned([absint($_POST['sale'] ?? 0)])]),
                // D-1693: taking a booking back is a Storno and asks its own right, the one its button is drawn with.
                'cancel'   => ! current_user_can(\TaxmodSales\WordPress\SalesRights::CANCEL) ? ListPage::fail(__('No permission.', 'taxmod-sales')) : $this->done(fn () => $this->service->cancel(absint($_POST['sale'] ?? 0), wp_get_current_user()->display_name), $tab, 'cancelled'),
                default  => ListPage::fail(__('Unknown action.', 'taxmod-sales')),
            };
        };

        // Nacht-Review 12.12.: what the module refuses reaches the page in the reader's words, not as the core's English sentence.
        ListPage::act(static function () use ($work): string {
            try {
                return $work();
            } catch (SalesError $error) {
                ListPage::fail(self::reason($error));
            }
        }, $back);
    }

    /** One sale booked: 1 when it went through — a sale recorded whole has no goods issue of its own (answers 0), still booked. */
    private function booked(int $sale): int
    {
        $this->service->book($sale);

        return 1;
    }

    /**
     * @param list<int> $ids
     * @return array{ok: int, err: int, why: string}
     */
    private function each(array $ids, callable $work): array
    {
        return Bulk::each($ids, $work, static fn (\Throwable $e): string => $e instanceof SalesError ? self::reason($e) : $e->getMessage());
    }

    /**
     * A row of the error log (liste-1.0.1, Ablauf-Test VK03): the sale by its number and the platform's own, linked to the list
     * where it stands — a sale that is gone keeps its number.
     *
     * @return array{label: string, url: string}
     */
    private function reportRow(int $id): array
    {
        $number = ObjectNumber::text(Plugin::SALE_KIND, $id);

        try {
            $sale = $this->service->sale($id);
        } catch (\Throwable) {
            return ['label' => $number, 'url' => ''];
        }

        $own = trim($sale->platform . ' ' . $sale->number);

        return ['label' => $number . ($own === '' ? '' : ' · ' . $own), 'url' => self::url(['tab' => $sale->state()])];
    }

    /** @return array<int, string> sale → its state, one read for a whole bulk action (CD-7) */
    private function states(): array
    {
        $states = [];

        foreach ($this->service->sales() as $sale) {
            $states[$sale->id] = $sale->state();
        }

        return $states;
    }

    /**
     * Nacht-Review 12.12., A12: the sale if it stands in `$state`, else a refusal naming the state it is in.
     *
     * @param array<int, string> $states
     */
    private function inState(int $sale, string $state, array $states): int
    {
        if (! isset($states[$sale])) {
            throw SalesError::noSuchSale($sale);
        }

        if ($states[$sale] !== $state) {
            throw SalesError::saleState($states[$sale]);
        }

        return $sale;
    }

    /**
     * «Zuordnung lösen» for sales; nothing to take back is refused with the reason, never reported as done (Nacht-Review 12.12., A12).
     *
     * @param list<int> $sales
     */
    private function unassigned(array $sales): int
    {
        $items = $this->service->unassignSales($sales);

        if ($items === 0) {
            ListPage::fail(__('Nothing released: no chosen sale has an item with material that is not booked yet.', 'taxmod-sales'));
        }

        return $items;
    }

    /** What the module refused, in the reader's words (Nacht-Review 12.12.: the core's English sentences stood on the page). */
    public static function reason(SalesError $error): string
    {
        return match ($error->reason) {
            /* translators: %s: the state the sale is in */
            'manual_incomplete'   => __('A sale by hand needs a channel, the article, a count above 0 and the date.', 'taxmod-sales'),
            /* translators: %s: the sale's number */
            'not_removable'       => sprintf(__('Sale %s was not entered by hand or is booked; it is not removed.', 'taxmod-sales'), $error->detail),
            'sale_state'          => sprintf(__('Not possible in status «%s».', 'taxmod-sales'), self::stateNames()[$error->detail] ?? $error->detail),
            /* translators: %s: the sale's record number */
            'no_such_sale'        => sprintf(__('Sale %s does not exist.', 'taxmod-sales'), $error->detail),
            /* translators: %s: the sold item */
            'no_material'         => sprintf(__('Item «%s» has no material yet.', 'taxmod-sales'), $error->detail),
            'nothing_chosen'      => __('No material chosen.', 'taxmod-sales'),
            'nothing_to_assign'   => __('The chosen sales have no item without material.', 'taxmod-sales'),
            /* translators: %s: the sale's number */
            'several_articles'    => sprintf(__('Sale %s has different items without material – please assign them one by one.', 'taxmod-sales'), $error->detail),
            'no_stock'            => __('Booking needs Taxmod Stock with the sales bookings.', 'taxmod-sales'),
            'no_stage'            => __('The field «Stage» is not in the model yet.', 'taxmod-sales'),
            /* translators: %s: the sold item */
            'not_enough_stock'    => sprintf(__('Not enough free stock for «%s».', 'taxmod-sales'), $error->detail),
            /* translators: %s: the sold item */
            'no_stock_to_sell'    => sprintf(__('No stock for «%s»: book it in first (goods in or build order), then book the sale.', 'taxmod-sales'), $error->detail),
            'no_outbound_place'   => __('No goods-out place: give a storage place the place function «Goods out».', 'taxmod-sales'),
            'no_packing_material' => __('No packaging material chosen.', 'taxmod-sales'),
            /* translators: %s: the sale's number */
            'not_packable'        => sprintf(__('Sale %s is not in «Pack».', 'taxmod-sales'), $error->detail),
            /* translators: %s: the sale's number */
            'packed_after_booking' => sprintf(__('Sale %s is already booked out, so no packaging can be added. Undo its booking in the sales list first, then pack.', 'taxmod-sales'), $error->detail),
            'no_packing_model'    => __('The packaging on the sale is not in the model yet.', 'taxmod-sales'),
            // Ablauf-Test VK06: the modeller's refusal is English and names its inner fields — logged for us, a plain word for the user.
            'model'               => self::modelRefused($error->detail),
            default               => $error->getMessage(),
        };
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
            self::BULK_BOOK     => $book ? __('Book', 'taxmod-sales') : null,
            self::BULK_UNASSIGN => [__('Release assignment', 'taxmod-sales'), \TaxmodSales\WordPress\SalesRights::SELL, __('Unbooked items of the chosen sales lose their material.', 'taxmod-sales')],
            self::BULK_CANCEL   => $book ? [__('Undo booking', 'taxmod-sales'), \TaxmodSales\WordPress\SalesRights::CANCEL, __('The goods issue of the chosen booked sales is cancelled; stock recorded afterwards stays (D-1262).', 'taxmod-sales')] : null,
        ];
        $wanted = match ($tab) {
            Sale::TO_ASSIGN => [self::BULK_UNASSIGN],
            Sale::TO_BOOK   => [self::BULK_BOOK, self::BULK_UNASSIGN],
            Sale::BOOKED    => [self::BULK_CANCEL],
            default         => array_keys($all),
        };

        return array_filter(array_intersect_key($all, array_flip($wanted)), static fn ($a): bool => $a !== null);
    }

    /**
     * VK11 (Ablauf-Test 23.12., «Rückweg an Zeile, Mehrfachaktion und Übersicht»): «Verkauft» is the first stage, so its way back
     * is the sale's own — «Buchung zurücknehmen», else «Zuordnung lösen» — at the row, back to the stage page it was pressed on.
     */
    public function wayBack(Sale $sale, string $stage): string
    {
        $tab = $sale->state();

        if ($tab === Sale::BOOKED) {
            if (! $this->service->canBook()) {
                return '';
            }

            return $this->cancelButton($sale, ['tab' => $tab, 'stage' => $stage]);
        }

        if (Sales::assignedOf([$sale], [$sale->id]) === []) {
            return '';
        }

        /* translators: %s: the sale's number */
        return $this->postButton(['do' => 'unassign_sale', 'sale' => $sale->id, 'tab' => $tab, 'stage' => $stage], __('Release assignment', 'taxmod-sales'),
            sprintf(__('Remove the material of all unbooked items of sale %s again?', 'taxmod-sales'), $sale->number), 'editor-unlink');
    }

    /**
     * «Buchung zurücknehmen» of one sale — a Storno, asking its own right (D-1693); grey with the reason without it.
     *
     * @param array<string, string|int> $fields where the act comes back to
     */
    private function cancelButton(Sale $sale, array $fields): string
    {
        /* translators: %s: the sale's number */
        return $this->postButton(['do' => 'cancel', 'sale' => $sale->id] + $fields, __('Undo booking', 'taxmod-sales'),
            sprintf(__('Undo the booking of sale %s? The goods issue is cancelled; stock recorded afterwards stays (D-1262).', 'taxmod-sales'), $sale->number), ListPage::ICON_UNDO, false,
            current_user_can(\TaxmodSales\WordPress\SalesRights::CANCEL) ? '' : __('Undo booking: you lack the right «Cancel sale».', 'taxmod-sales'));
    }

    /** VK11: the same ways back for the ticked sales of «Verkauft» and «Alle». @return array<string, mixed> */
    public function wayBackBulk(): array
    {
        return array_intersect_key($this->bulkActions(), array_flip([self::BULK_CANCEL, self::BULK_UNASSIGN]));
    }

    /** The bulk action «Material zuordnen»: one material for the items without one in the ticked sales. */
    private function bulkAssign(): int
    {
        $ticked    = array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));
        $submitted = is_array($_POST['material'] ?? null) ? wp_unslash($_POST['material']) : [];

        try {
            return $this->service->assignToSales($ticked, $submitted);
        } catch (SalesError $error) {
            ListPage::fail(self::reason($error));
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
    public static function back(array $args): string
    {
        $stage = sanitize_key((string) ($_POST['stage'] ?? ''));

        if (! in_array($stage, [...Stage::ALL, StagePage::ALL], true)) {
            return self::url($args);
        }

        unset($args['tab']);

        return add_query_arg(array_filter($args, static fn ($v): bool => $v !== '' && $v !== 0), StagePage::url($stage));
    }

    /** @param list<Sale> $shown */
    private function list(array $shown, string $tab): string
    {
        $count = sprintf(_n('%d sale', '%d sales', count($shown), 'taxmod-sales'), count($shown));
        $bulk  = $this->bulkActions($tab);
        // The hidden field stands before the bar: list-head.js finds the bar only right above the table (one row).
        $html  = self::message() . '<input type="hidden" name="tab" value="' . esc_attr($tab) . '" form="' . esc_attr(self::FORM) . '">'
            . Bar::bulk(self::FORM, self::NONCE, $bulk, $count, '', true, ($tab === Sale::BOOKED ? [] : $this->bulkAssignDialog()) + $this->manualDialog());
        $rows  = '';
        $names = self::stateNames();

        // Stefan 20.12.: the assigned material by its own name beside the sold text, so a wrong assignment shows (V-41857) — one read.
        $assigned = [];

        foreach ($shown as $sale) {
            foreach ($sale->items as $item) {
                if ($item->material !== null) {
                    $assigned[$item->material] = $item->material;
                }
            }
        }

        $materials = $assigned === [] ? [] : $this->service->labelsOf(array_values($assigned));
        // N22 (2.0, provisional): what each sale earned, one read for all shown sales.
        $profits = $this->service->profitsOf($shown);

        foreach ($shown as $sale) {
            $items = implode('<br>', array_map(static fn (SoldItem $item): string => esc_html(self::quantity($item->count) . ' × ') . self::itemName($item, $materials)
                . ($item->material === null ? ' <em>(' . esc_html__('without material', 'taxmod-sales') . ')</em>' : ''), $sale->items));

            $rows .= ListPage::row(self::FORM, (string) $sale->id, [
                // Stefan 20.12.: the sale's number and the platform's own number (eBay) each in a column of its own.
                self::number(Plugin::SALE_KIND, $sale->id),
                esc_html(trim($sale->platform . ' ' . $sale->number)),
                ListPage::dateCell($sale->day()),
                esc_html($sale->buyer),
                $items,
                ...($profits === [] ? [] : [self::profitCell($profits[$sale->id] ?? null)]),
                esc_html($names[$sale->state()]),
            // His report 2026-11-17 «lädt ewigkeiten … und passiert nichts»: every item without a material drew the modeller's
            // material choice with all materials, for every sale on the page. The details come when the row opens (D-1147).
            // Nacht-Review 12.12., Nr. 12: the step on first (blue, D-1683), its way back after it — as in the Wareneingang.
            ], $this->bookButton($sale, $tab) . $this->unassignButton($sale, $tab) . $this->removeButton($sale, $tab)
                // Stage 1.5: the A4 delivery note with the insert text and QR code, in a tab of its own.
                . ' ' . ListPage::iconLink('media-document', __('Delivery note (A4, print)', 'taxmod-sales'), DeliveryNotePage::url($sale->id), ['target' => '_blank']), ListPage::lazyDetails(self::DETAILS, ['sale' => (string) $sale->id, 'tab' => $tab]));
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="8">' . esc_html__('No sales.', 'taxmod-sales') . '</td></tr>';
        }

        // Live-Check 64 (30.11.): beside the navigation «Artikel» kept almost nothing — the default actions width (21em) took the row,
        // so the actions column is narrow. Ranked columns hid Käufer and Stand already at 1137 px (Live-Check 64b), so none here.
        // Live-Check 65: fixed em widths left «Artikel» 52 px at 1137 px; shares of the row leave it about half of it at any width.
        // Nacht-Review 12.12., Nr. 35: the object first, then its date — as the Wareneingang («Bestellung», «Bestellt am»).
        return $html . Table::list([
            [__('Sale', 'taxmod-sales'), '8%'],
            [__('External number', 'taxmod-sales'), '13%'],
            [__('Sold on', 'taxmod-sales'), '11%'],
            [__('Buyer', 'taxmod-sales'), '14%'],
            [__('Item', 'taxmod-sales')],
            ...($profits === [] ? [] : [[__('Profit', 'taxmod-sales'), '11%']]),
            [__('Status', 'taxmod-sales'), '10%'],
        ], $rows, '', false, '6em');
    }

    /**
     * N22 (2.0, provisional): the profit of one sale, its parts in the title; a part not known marks the number with «*» and is
     * named in the cell («provisional, fees missing»), so a profit without them is never read as the whole truth. N22b: the packaging
     * counts at the purchase price of its material; a sale without packaging says so.
     */
    public static function profitCell(?Profit $profit): string
    {
        $amount = $profit?->amount();

        if ($profit === null || $amount === null) {
            return '<span title="' . esc_attr__('Revenue not known', 'taxmod-sales') . '">—</span>';
        }

        $missing = [
            Profit::FEES => __('fees missing', 'taxmod-sales'),
            Profit::COST => __('purchase price missing', 'taxmod-sales'),
            Profit::PACKING => __('packaging missing', 'taxmod-sales'),
        ];
        $title = sprintf(__('Revenue %1$s − fees %2$s − postage %3$s − refund %4$s − purchase %5$s − packaging %6$s', 'taxmod-sales'),
            ListPage::money($profit->revenue), ListPage::money($profit->fees), ListPage::money($profit->postage),
            ListPage::money($profit->refund), ListPage::money($profit->cost), ListPage::money($profit->packing));
        $gaps  = array_values(array_intersect_key($missing, array_flip($profit->missing)));

        if ($gaps !== []) {
            $title .= ' (' . implode(', ', $gaps) . ')';
        }

        // Koordinator 23.12.: a gap is said in the cell itself, so a profit without fees is never taken for the real one.
        return '<span title="' . esc_attr($title) . '">' . esc_html(ListPage::money($amount)) . '</span>'
            . ($gaps === [] ? '' : '<br><em>' . esc_html(sprintf(__('provisional, %s', 'taxmod-sales'), implode(', ', $gaps))) . '</em>');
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
            return esc_html__('Not allowed.', 'taxmod-sales');
        }

        $tab   = sanitize_key($args['tab'] ?? '');
        $stage = sanitize_key($args['stage'] ?? '');

        try {
            return $this->details($this->service->sale(absint($args['sale'] ?? 0)), $tab === '' ? self::ALL : $tab, in_array($stage, [...Stage::ALL, StagePage::ALL], true) ? $stage : '');
        } catch (SalesError $error) {
            return '<p>' . esc_html(self::reason($error)) . '</p>';
        }
    }

    /** The items of a sale, each without a material with its dialog «Material zuordnen». */
    private function details(Sale $sale, string $tab, string $stage = ''): string
    {
        $html = '<ul>';
        // Nacht-Review 12.12., Nr. 6 (D-1680, D-1703): the material by its name as a link, the lot by its number «P-…» — no bare ids.
        // One read for the sale's materials (CD-7). The details are drawn by a script's request, so the page's area is named.
        $materials = array_values(array_unique(array_filter(array_map(static fn (SoldItem $item): ?int => $item->material, $sale->items))));
        $labels    = $materials === [] ? [] : $this->service->labelsOf($materials);
        $here      = Link::area(self::url([]));
        // Stefan 20.12.2026: a booked item that took a recorded lot can get real stock here, by the one form of the cleanup page.
        $recorded  = [];

        if (array_filter($sale->items, static fn (SoldItem $item): bool => $item->isBooked()) !== [] && $this->service->canAssignStock()) {
            foreach ($this->service->recordedItems() as $row) {
                $recorded[$row['item']->id] = $row['lots'];
            }
        }

        foreach ($sale->items as $item) {
            $material = $item->material === null ? '' : Link::to(OffersPage::materialUrl($item->material), $labels[$item->material] ?? '#' . $item->material, '', '', $here);
            $state    = match (true) {
                /* translators: 1: material, 2: the lot's number */
                $item->isBooked()        => sprintf(esc_html__('%1$s, booked from stock lot %2$s', 'taxmod-sales'), $material, self::number('P', (int) $item->lot)),
                /* translators: %s: material */
                $item->material !== null => sprintf(esc_html__('%s, not booked', 'taxmod-sales'), $material),
                default                  => esc_html__('without material', 'taxmod-sales'),
            };
            $html .= '<li>' . esc_html(self::quantity($item->count) . ' × ' . $item->label . ' — ') . $state
                . match (true) {
                    // Stefan 19.12.: a way back that cannot go now is grey, with the step back it needs.
                    $item->isBooked()        => ' ' . ListPage::iconButton('editor-unlink', __('Release assignment', 'taxmod-sales'), disabled: self::bookedFirst())
                        . (! isset($recorded[$item->id]) ? '' : ' · ' . esc_html__('late recording', 'taxmod-sales') . ' '
                            . ($recorded[$item->id] === [] ? esc_html__('(no stock yet)', 'taxmod-sales') : RecordedPage::assignForm($item, $recorded[$item->id], ['tab' => $tab] + ($stage === '' ? [] : ['stage' => $stage])))),
                    $item->material !== null => ' ' . $this->postButton(['do' => 'unassign', 'item' => $item->id, 'tab' => $tab] + ($stage === '' ? [] : ['stage' => $stage]), __('Release assignment', 'taxmod-sales'),
                        __('Remove the material of this item again?', 'taxmod-sales'), 'editor-unlink'),
                    default                  => ' ' . $this->assignAction($item, $tab, $stage),
                } . '</li>';
        }

        // Stefan 28.12.2026: in a step of the shipping a channel module adds its own tools for the sale (StagePage::ROW_DETAILS).
        $channel = $stage === '' ? '' : apply_filters(StagePage::ROW_DETAILS, '', StagePage::context($sale));

        return $html . '</ul>' . (is_string($channel) ? $channel : '');
    }

    private function assignAction(SoldItem $item, string $tab, string $stage = ''): string
    {
        $form = 'taxmod-sales-assign-' . $item->id;
        $body = $this->service->materialControl($item->id, $form)
            . '<p><label>' . ListPage::field(InputKind::Tick, 'same_article', '1', ['checked' => true, 'form' => $form]) . ' '
            . esc_html__('Also assign identical items without material', 'taxmod-sales') . '</label></p>';

        return '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="do" value="assign">'
            . '<input type="hidden" name="item" value="' . esc_attr((string) $item->id) . '"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">'
            . ($stage === '' ? '' : '<input type="hidden" name="stage" value="' . esc_attr($stage) . '">')
            . ListPage::dialogAction('taxmod-sales-assign-dialog-' . $item->id, __('Assign material', 'taxmod-sales'), __('Assign material', 'taxmod-sales'),
                $body, 'go', '1', __('Assign', 'taxmod-sales'), $form)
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
        $label  = __('Assign material …', 'taxmod-sales');
        $body   = $this->service->materialControl(0, self::FORM)
            . '<p class="description">' . esc_html__('All items without material in the chosen sales get this material.', 'taxmod-sales') . '</p>';

        return [$switch => [$label, ListPage::dialogAction($switch, $label, __('Assign material: chosen sales', 'taxmod-sales'),
            $body, 'action', self::BULK_ASSIGN, __('Assign', 'taxmod-sales'), self::FORM)]];
    }

    /**
     * Stage 1.5 «Verkauf von Hand» (provisional: buyer as text until the contact field is in the model): one sale with one item on
     * a channel without an interface (named under Angebote › Vorgaben). Then as every sale: assign, book.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function manualDialog(): array
    {
        $channels = \TaxmodSales\WordPress\Channel\Channels::manualNames();

        if ($channels === []) {
            return [];
        }

        $switch  = self::FORM . '-manual';
        $label   = __('Sale by hand …', 'taxmod-sales');
        $options = array_combine($channels, $channels);

        $field = static fn (string $text, string $control): string => '<p><label>' . esc_html($text) . '<br>' . $control . '</label></p>';
        $body  = $field(__('Channel', 'taxmod-sales'), \Taxmod\WordPress\Draw\SelectMarkup::of('manual[platform]', \Taxmod\WordPress\Draw\SelectMarkup::ordered($options), (string) array_key_first($options), false, self::FORM))
            . $field(__('Buyer', 'taxmod-sales'), ListPage::field(InputKind::Line, 'manual[buyer]', '', ['form' => self::FORM]))
            . $field(__('Sold on', 'taxmod-sales'), ListPage::field(InputKind::Moment, 'manual[date]', (string) wp_date('Y-m-d'), ['note' => 'date', 'form' => self::FORM]))
            . $field(__('Item (as sold)', 'taxmod-sales'), ListPage::field(InputKind::Line, 'manual[article]', '', ['form' => self::FORM]))
            . $field(__('Count', 'taxmod-sales'), ListPage::field(InputKind::Decimal, 'manual[count]', '1', ['size' => 6, 'form' => self::FORM]))
            . '<div>' . esc_html__('Material', 'taxmod-sales') . $this->service->manualMaterialControl(self::FORM) . '</div>'
            . '<p class="description">' . esc_html__('One sale with one item. It then runs as every sale: assign material, book. Way back: «Remove» at the row while not booked.', 'taxmod-sales') . '</p>';

        return [$switch => [$label, ListPage::dialogAction($switch, $label, __('Sale by hand', 'taxmod-sales'), $body, 'action', self::MANUAL, __('Create', 'taxmod-sales'), self::FORM)]];
    }

    /** Stage 1.5: the row's way back of «Verkauf von Hand» — the sale removed while not booked. */
    private function removeButton(Sale $sale, string $tab): string
    {
        if (! SalesService::isManual($sale) || $sale->state() === Sale::BOOKED) {
            return '';
        }

        /* translators: %s: the sale's number */
        return $this->postButton(['do' => 'remove_manual', 'sale' => $sale->id, 'tab' => $tab], __('Remove', 'taxmod-sales'),
            sprintf(__('Remove sale %s entered by hand?', 'taxmod-sales'), $sale->number), 'trash');
    }

    /** D-1611: the row's way back of «Zuordnen» — every item with a material and not booked forgets it. */
    private function unassignButton(Sale $sale, string $tab): string
    {
        if (Sales::assignedOf([$sale], [$sale->id]) === []) {
            // Stefan 19.12.: assigned but booked — the way back shows grey with the step back it needs, not hidden.
            return array_filter($sale->items, static fn ($item): bool => $item->isBooked()) === [] ? ''
                : ListPage::iconButton('editor-unlink', __('Release assignment', 'taxmod-sales'), disabled: self::bookedFirst());
        }

        /* translators: %s: the sale's number */
        return $this->postButton(['do' => 'unassign_sale', 'sale' => $sale->id, 'tab' => $tab], __('Release assignment', 'taxmod-sales'),
            sprintf(__('Remove the material of all unbooked items of sale %s again?', 'taxmod-sales'), $sale->number), 'editor-unlink');
    }

    /** Stefan 19.12.: why a booked item keeps its material, and the step back that frees it. */
    private static function bookedFirst(): string
    {
        return __('Release assignment: the item is booked. First «Undo booking» (or move «In transit» back to «Pack»), then release.', 'taxmod-sales');
    }

    private function bookButton(Sale $sale, string $tab): string
    {
        if (! $this->service->canBook()) {
            return '';
        }

        return match ($sale->state()) {
            /* translators: %s: the sale's number */
            // Nacht-Review 12.12. (D-1683): the row's main step is the blue button.
            Sale::TO_BOOK => $this->postButton(['do' => 'book', 'sale' => $sale->id, 'tab' => $tab], __('Book', 'taxmod-sales'),
                // e2e 20.12.: from SalesService::RECORD_UNTIL on nothing is recorded (D-1800) — the question says so only for older sales.
                $sale->day() < SalesService::RECORD_UNTIL ? sprintf(__('Book sale %s? Missing stock is recorded afterwards at the sale date.', 'taxmod-sales'), $sale->number)
                    : sprintf(__('Book sale %s? Every item leaves a stock lot; without stock it is refused.', 'taxmod-sales'), $sale->number), ListPage::ICON_STORE, true),
            // Nacht-Review 12.12., Nr. 13: without the right to cancel the way back is grey with the reason, not hidden.
            /* translators: %s: the sale's number */
            Sale::BOOKED  => $this->cancelButton($sale, ['tab' => $tab]),
            default       => '',
        };
    }

    /**
     * A one-button form (an icon square, D-1500) that asks first in the shared dialog (K3) and posts to this page's handler.
     *
     * @param array<string, string|int> $fields
     */
    private function postButton(array $fields, string $label, string $question, string $icon, bool $primary = false, string $disabled = ''): string
    {
        if ($disabled !== '') {
            return ListPage::iconButton($icon, $label, disabled: $disabled);
        }

        $hidden = '';

        foreach ($fields as $name => $value) {
            $hidden .= '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
        }

        return '<form method="post" class="taxmod-acts" action="' . esc_url(admin_url('admin-post.php')) . '" ' . ListPage::confirm($question) . '>'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . $hidden
            . ListPage::iconButton($icon, $label, primary: $primary) . '</form>';
    }

    /** D-1703 (Nacht-Review 12.12., Nr. 6): the sale by its own number «V-<record>», then the channel and its number there. */
    public static function saleCell(Sale $sale): string
    {
        return self::number(Plugin::SALE_KIND, $sale->id) . ' ' . esc_html($sale->platform . ' ' . $sale->number);
    }

    /** The object's number with its letter (D-1703); MIN_MODELLER carries the building block (D-1422). */
    private static function number(string $kind, int $record): string
    {
        return ObjectNumber::link($kind, $record, '');
    }

    /**
     * D-1680 (Nacht-Review 12.12., Nr. 6): a sold item with a material is a link to that material. Stefan 20.12.: given the
     * materials' names, the sold text stays as it came and the material follows under it by its own name — a wrong one shows.
     *
     * @param array<int, string> $materials material → its name
     */
    public static function itemName(SoldItem $item, array $materials = []): string
    {
        if ($item->material === null) {
            return esc_html($item->label);
        }

        if ($materials === []) {
            return Link::to(OffersPage::materialUrl($item->material), $item->label);
        }

        return esc_html($item->label) . '<br><span class="description">→ ' . Link::to(OffersPage::materialUrl($item->material), $materials[$item->material] ?? '#' . $item->material) . '</span>';
    }

    private function stockNotice(): string
    {
        return $this->service->canBook() ? '' : '<div class="notice notice-warning inline"><p>'
            . esc_html__('Booking needs Taxmod Stock with the sales bookings; until then only the material can be assigned.', 'taxmod-sales') . '</p></div>';
    }

    public static function message(): string
    {
        $n = absint($_GET['n'] ?? 0);

        return Bulk::notice() . match (Bulk::nothingDone() ? '' : sanitize_key((string) ($_GET['msg'] ?? ''))) {
            /* translators: %d: number of sold items */
            'assigned' => '<div class="notice notice-success"><p>' . esc_html(sprintf(_n('Material assigned to %d item.', 'Material assigned to %d item.', $n, 'taxmod-sales'), $n)) . '</p></div>',
            /* translators: %d: number of sales */
            /* translators: %d: number of sold items */
            'unassigned' => '<div class="notice notice-success"><p>' . esc_html($n === 0 ? __('Assignment released.', 'taxmod-sales') : sprintf(_n('Assignment released on %d item.', 'Assignment released on %d items.', $n, 'taxmod-sales'), $n)) . '</p></div>',
            /* translators: %d: number of sales */
            'cancelled'  => '<div class="notice notice-success"><p>' . esc_html($n === 0 ? __('Booking undone.', 'taxmod-sales') : sprintf(_n('Booking of %d sale undone.', 'Booking of %d sales undone.', $n, 'taxmod-sales'), $n)) . '</p></div>',
            'booked'   => '<div class="notice notice-success"><p>' . esc_html(sprintf(_n('%d sale booked.', '%d sales booked.', $n, 'taxmod-sales'), $n)) . '</p></div>',
            'manual'   => '<div class="notice notice-success"><p>' . esc_html__('Sale by hand created; assign the material and book it.', 'taxmod-sales') . '</p></div>',
            'removed'  => '<div class="notice notice-success"><p>' . esc_html__('Sale removed.', 'taxmod-sales') . '</p></div>',
            'stock_assigned' => RecordedPage::message(),
            default    => '',
        };
    }

    /** @return array<string, string> */
    private static function stateNames(): array
    {
        return [
            Sale::TO_ASSIGN => __('To assign', 'taxmod-sales'),
            Sale::TO_BOOK   => __('To book', 'taxmod-sales'),
            Sale::BOOKED    => __('Booked', 'taxmod-sales'),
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
    private static function modelRefused(string $detail): string
    {
        error_log('Taxmod Sales: the model refused a write: ' . $detail);

        return __('Not saved: the data model refused the change, nothing was written. The details are in the error log; please report it.', 'taxmod-sales');
    }

    public static function url(array $args): string
    {
        return add_query_arg(array_filter(['page' => 'taxmod-lager-modul', 'module' => Plugin::PAGE] + $args, static fn ($v): bool => $v !== '' && $v !== 0), admin_url('admin.php'));
    }
}
