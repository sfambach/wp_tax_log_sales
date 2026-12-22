<?php declare(strict_types=1);

namespace TaxmodSales\WordPress\Admin;

use Taxmod\WordPress\Admin\Link;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\ObjectNumber;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\Table;
use Taxmod\WordPress\Draw\SelectMarkup;
use TaxmodSales\Core\SalesError;
use TaxmodSales\Core\SoldItem;
use TaxmodSales\WordPress\Plugin;
use TaxmodSales\WordPress\SalesService;

/**
 * Logistik › Einstellungen › Aufräumen › Verkäufe mit Nacherfassung (Stefan 20.12.2026 «hängt es erstmal bei den Einstellungen
 * aufräumen … nach diesen manuell eingebuchten Beständen schauen … einen Abgleich machen, ob da jetzt Bestand da ist»): every
 * sold item booked from a recording, with the stock of its material that could stand in now; «Bestand zuweisen» per row and for
 * all rows with stock. Each assignment is {@see SalesService::assignStock()}, the one function every place calls.
 */
final class RecordedPage
{
    public const SLUG = 'taxmod-verkauf-nacherfassung';
    public const ACTION = 'taxmod_sales_recorded';
    public const BULK = 'taxmod_sales_recorded_all';

    /** @var list<string> the admin-post actions this page answers */
    public const ACTIONS = [self::ACTION, self::BULK];

    private const NONCE = 'taxmod_sales_recorded';

    /** User meta: materials booked into stock since the last page, until the next page asks about them. */
    private const BOOKED_IN = 'taxmod_sales_booked_in';

    /** User meta: stock was assigned from the booking-in question; said once on the page it returns to. */
    private const ASSIGNED = 'taxmod_sales_stock_assigned';

    public function __construct(private readonly SalesService $service = new SalesService())
    {
    }

    public static function url(array $args = []): string
    {
        return add_query_arg(array_filter(['page' => 'taxmod-lager-modul', 'module' => self::SLUG] + $args, static fn ($v): bool => $v !== '' && $v !== 0), admin_url('admin.php'));
    }

    public function render(): string
    {
        $screen = __('Sales with late recording', 'taxmod-sales');
        $hint   = __('Sales booked before their stock was recorded took a lot recorded on the sale date. Where stock of the material lies now, «Assign stock» takes the recording back and books the sale from that stock, in one step.', 'taxmod-sales');

        if (! $this->service->canAssignStock()) {
            return Screen::list($screen, [['html' => '<div class="notice notice-warning inline"><p>' . esc_html__('The stock module does not offer this yet.', 'taxmod-sales') . '</p></div>']], '', Plugin::VERSION, hint: $hint);
        }

        try {
            $rows = $this->service->recordedItems();
        } catch (SalesError $error) {
            return Screen::list($screen, [['html' => '<div class="notice notice-error inline"><p>' . esc_html(SalesPage::reason($error)) . '</p></div>']], '', Plugin::VERSION, hint: $hint);
        }

        $labels = $rows === [] ? [] : $this->service->labelsOf(array_values(array_unique(array_map(static fn (array $r): int => (int) $r['item']->material, $rows))));
        $lines  = [];
        $ready  = 0;

        foreach ($rows as $row) {
            $ready  += $row['lots'] === [] ? 0 : 1;
            $lines[] = [
                SalesPage::saleCell($row['sale']),
                esc_html($row['item']->label),
                Link::to(OffersPage::materialUrl((int) $row['item']->material), $labels[(int) $row['item']->material] ?? '#' . $row['item']->material),
                esc_html(ObjectNumber::text('P', (int) $row['lot'])),
                $row['lots'] === [] ? esc_html__('No stock yet', 'taxmod-sales') : self::assignForm($row['item'], $row['lots'], ['return' => 'recorded']),
            ];
        }

        $bulk = $ready === 0 ? '' : '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-acts" ' . ListPage::confirm(__('Give every recorded sale with stock its oldest fitting lot?', 'taxmod-sales')) . '>'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . '<input type="hidden" name="action" value="' . esc_attr(self::BULK) . '">'
            /* translators: %d: rows that can get stock */
            // Design-Nachtcheck 21.12. (D-1683): blue only on a row, the bulk button in the bar stays plain.
            . ListPage::button(sprintf(__('Assign stock to all with stock (%d)', 'taxmod-sales'), $ready)) . '</form>';

        return Screen::list($screen, [['html' => self::message() . $bulk
            . Table::plain([[__('Sale', 'taxmod-sales')], [__('Item', 'taxmod-sales')], [__('Material', 'taxmod-sales')], [__('Recorded lot', 'taxmod-sales')], [__('Stock now', 'taxmod-sales')]],
                $lines, __('No sale with a late recording.', 'taxmod-sales'))]], '', Plugin::VERSION, hint: $hint);
    }

    /**
     * The one form «Bestand zuweisen» for a recorded item — here and in the sale's details: the lots that hold its pieces,
     * oldest first and chosen, then the button. Posts to this page's action; `$back` names where the act returns.
     *
     * @param array<int, float>         $lots lot → rest
     * @param array<string, string|int> $back
     */
    public static function assignForm(SoldItem $item, array $lots, array $back = []): string
    {
        $options = [];

        foreach ($lots as $lot => $rest) {
            $options[(string) $lot] = ObjectNumber::text('P', (int) $lot) . ' · ' . ListPage::number($rest);
        }

        $hidden = '';

        foreach (['action' => self::ACTION, 'item' => $item->id] + $back as $name => $value) {
            $hidden .= '<input type="hidden" name="' . esc_attr((string) $name) . '" value="' . esc_attr((string) $value) . '">';
        }

        return '<form method="post" class="taxmod-acts" action="' . esc_url(admin_url('admin-post.php')) . '" ' . ListPage::confirm(__('Take the recording back and book the sale from this lot?', 'taxmod-sales')) . '>'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . $hidden
            . '<label class="screen-reader-text" for="taxmod-sales-lot-' . esc_attr((string) $item->id) . '">' . esc_html__('Lot', 'taxmod-sales') . '</label>'
            // Design-Nachtcheck 21.12. (G20/D-1654): the lot choice is the modeller's select; the oldest lot stays chosen.
            . SelectMarkup::of('lot', $options, (string) array_key_first($options), false, attributes: ['id' => 'taxmod-sales-lot-' . $item->id]) . ' '
            . ListPage::iconButton('yes', __('Assign stock', 'taxmod-sales')) . '</form>';
    }

    /** Stock action taxmod_stock_booked_in: remembers the materials for the next page this user sees. */
    public static function rememberBookedIn(mixed $things): void
    {
        $user = get_current_user_id();

        if ($user === 0 || ! is_array($things)) {
            return;
        }

        $known = (array) get_user_meta($user, self::BOOKED_IN, true);
        update_user_meta($user, self::BOOKED_IN, array_values(array_unique(array_filter(array_map('intval', [...$known, ...$things])))));
    }

    /**
     * Stefan 20.12.2026 «wenn ich neuen Bestand einbuche aus Fertigung oder Wareneingang und da ist ein Verkauf zu da, dass dann
     * ein Dialog abfragt, ob das zugeordnet werden kann»: after booking in, the recorded sales of those materials that can get
     * the new stock now, each with the one form «Bestand zuweisen». Asked once; the cleanup page keeps the rest.
     */
    public function bookedInNotice(): string
    {
        $user   = get_current_user_id();
        // Load time 22.12. (Slot 4: 120–150 ms on every admin page): without the meta WordPress gives '', and (array) '' is [''] —
        // [0] after intval, which asked for every recorded sale. Only real material ids count.
        $booked = $user === 0 ? [] : array_values(array_filter(array_map('intval', (array) get_user_meta($user, self::BOOKED_IN, true))));

        if ($booked === []) {
            return '';
        }

        delete_user_meta($user, self::BOOKED_IN);

        if (! current_user_can(\TaxmodSales\WordPress\SalesRights::SELL)) {
            return '';
        }

        try {
            $rows = array_values(array_filter($this->service->recordedItems(), static fn (array $r): bool => $r['lots'] !== [] && in_array((int) $r['item']->material, $booked, true)));
        } catch (SalesError $error) {
            // Design-Nachtcheck 21.12.: no silent failure — the question could not be asked, say why.
            return '<div class="notice notice-error inline"><p>' . esc_html__('New stock for sales with late recording could not be checked:', 'taxmod-sales')
                . ' ' . esc_html(SalesPage::reason($error)) . '</p></div>';
        }

        if ($rows === []) {
            return '';
        }

        $items = '';

        foreach ($rows as $row) {
            $items .= '<li>' . SalesPage::saleCell($row['sale']) . ' · ' . esc_html($row['item']->label) . ' · ' . esc_html(ObjectNumber::text('P', (int) $row['lot'])) . ' '
                . self::assignForm($row['item'], $row['lots'], ['return' => 'referer']) . '</li>';
        }

        return '<div class="notice notice-info inline"><p><strong>' . esc_html__('New stock for sales with late recording', 'taxmod-sales') . '</strong> — '
            . esc_html__('Assign it now? The recording is cancelled and the sale booked from the new stock.', 'taxmod-sales') . '</p><ul>' . $items . '</ul><p>'
            . Link::to(self::url(), __('All sales with late recording', 'taxmod-sales')) . '</p></div>';
    }

    /**
     * The place of {@see bookedInNotice()} at the top of every admin page. e2e 20.12.: booking in on a logistics page is sent by
     * the page's script, which puts only the answer's .wrap in place — the question, drawn outside it, was used up and lost.
     * A part outside the .wrap takes part when it carries an id and data-taxmod-morph, so the place is always there, empty or not;
     * the notice is «inline», so WordPress does not move it out of its place on load.
     */
    public function bookedInArea(): string
    {
        $user = get_current_user_id();
        $done = '';

        if ($user !== 0 && (int) get_user_meta($user, self::ASSIGNED, true) > 0) {
            delete_user_meta($user, self::ASSIGNED);
            $done = self::assigned(1);
        }

        return '<div id="taxmod-sales-booked-in" data-taxmod-morph>' . $done . $this->bookedInNotice() . '</div>';
    }

    /** admin-post: capability → nonce → validate → sanitize → act → back (CD-5), as an act (D-1254). */
    public function handle(string $action): void
    {
        $from = sanitize_key((string) ($_POST['return'] ?? ''));
        $back = match (true) {
            $from === 'recorded' || $action === self::BULK => self::url(),
            $from === 'referer'                            => wp_validate_redirect((string) wp_get_referer(), self::url()),
            default                                        => SalesPage::back(['tab' => sanitize_key((string) ($_POST['tab'] ?? 'all'))]),
        };

        ListPage::act(function () use ($action, $back, $from): string {
            if (! current_user_can(\TaxmodSales\WordPress\SalesRights::SELL)) {
                ListPage::fail(__('No permission.', 'taxmod-sales'));
            }

            ListPage::nonce(self::NONCE);

            try {
                if ($action === self::BULK) {
                    $n = 0;

                    // Each row on its own act: one refused (another took the lot meanwhile) leaves the others done.
                    foreach ($this->service->recordedItems() as $row) {
                        $lot = array_key_first($row['lots']);

                        if ($lot === null) {
                            continue;
                        }

                        try {
                            $this->service->assignStock($row['item']->id, (int) $lot);
                            $n++;
                        } catch (SalesError) {
                            // Another row took the lot meanwhile: this one stays recorded and shows up again.
                        }
                    }

                    return add_query_arg(['msg' => 'stock_assigned', 'n' => $n], $back);
                }

                $this->service->assignStock(absint($_POST['item'] ?? 0), absint($_POST['lot'] ?? 0));

                // e2e 20.12.: the page booked in on (stock, build order) knows no message of the sales — it is said in the sales'
                // own place at the top of that page instead.
                if ($from === 'referer') {
                    update_user_meta(get_current_user_id(), self::ASSIGNED, 1);

                    return $back;
                }

                return add_query_arg(['msg' => 'stock_assigned', 'n' => 1], $back);
            } catch (SalesError $error) {
                ListPage::fail(SalesPage::reason($error));
            }
        }, $back);
    }

    public static function message(): string
    {
        $n = absint($_GET['n'] ?? 0);

        return sanitize_key((string) ($_GET['msg'] ?? '')) !== 'stock_assigned' ? '' : self::assigned($n);
    }

    private static function assigned(int $n): string
    {
        /* translators: %d: number of sold items */
        return '<div class="notice notice-success"><p>' . esc_html(sprintf(_n('Stock assigned to %d item; its recording is cancelled.', 'Stock assigned to %d items; their recordings are cancelled.', $n, 'taxmod-sales'), $n)) . '</p></div>';
    }
}
