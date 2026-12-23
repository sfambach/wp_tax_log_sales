<?php declare(strict_types=1);

namespace TaxmodSales\WordPress\Admin;

use TaxmodSales\Core\DeliveryNote;
use TaxmodSales\Core\SalesError;
use TaxmodSales\WordPress\SalesService;

/**
 * Stage 1.5, Frage 10 (provisional): the A4 delivery note of one sale as a page of its own, printed from the browser — the
 * fallback until the print service makes the PDF. Reads only. The texts come from the option {@see self::OPTION}.
 */
final class DeliveryNotePage
{
    public const ACTION = 'taxmod_sales_delivery_note';
    public const NONCE  = 'taxmod_sales_delivery_note';

    /** sender (lines), text (lines, placeholders {number} {platform} {buyer} {date}), link (QR target, same placeholders) */
    public const OPTION = 'taxmod_sales_delivery_note';

    public function __construct(private readonly SalesService $service = new SalesService())
    {
    }

    /** @param ''|'pdf'|'send' $as N15 (2.0): the page, the PDF, or the PDF sent to the print service */
    public static function url(int $sale, string $as = ''): string
    {
        return wp_nonce_url(add_query_arg(array_filter(['action' => self::ACTION, 'sale' => (string) $sale, 'as' => $as]), admin_url('admin-post.php')), self::NONCE);
    }

    /** N15: the print service's queue for A4 (option key «queue»); empty, the note is only downloaded as a PDF. */
    public static function queue(): string
    {
        return trim((string) (((array) get_option(self::OPTION, []))['queue'] ?? ''));
    }

    /** @return array{sender: string, text: string, link: string} */
    public static function texts(): array
    {
        $kept = (array) get_option(self::OPTION, []);

        return [
            'sender' => (string) ($kept['sender'] ?? get_bloginfo('name')),
            'text'   => (string) ($kept['text'] ?? __("Thank you for your order {number}!\nThe parts are tested and built by hand. Questions? Just write a message on {platform}.", 'taxmod-sales')),
            'link'   => (string) ($kept['link'] ?? home_url('/')),
        ];
    }

    /** admin-post (GET): capability → nonce → validate → the page; reads only. */
    public function handle(): void
    {
        if (! current_user_can(\TaxmodSales\WordPress\SalesRights::SELL)) {
            wp_die(esc_html__('No permission.', 'taxmod-sales'), '', ['response' => 403]);
        }

        check_admin_referer(self::NONCE);

        try {
            $sale = $this->service->sale(absint($_GET['sale'] ?? 0));
        } catch (SalesError $error) {
            wp_die(esc_html($error->getMessage()), '', ['response' => 404]);
        }

        $materials = array_values(array_filter(array_map(static fn ($item): ?int => $item->material, $sale->items)));
        $names     = $materials === [] ? [] : $this->service->labelsOf($materials);
        $date      = wp_date(get_option('date_format') ?: 'd.m.Y', strtotime($sale->day() !== '' ? $sale->day() : 'now') ?: time());
        $note      = DeliveryNote::of($sale, self::texts(), $names, (string) $date, self::qr());
        $as        = sanitize_key((string) ($_GET['as'] ?? ''));

        if ($as !== '' && \TaxmodSales\WordPress\DeliveryNotePdf::available()) {
            $pdf = \TaxmodSales\WordPress\DeliveryNotePdf::render($note, self::facts(), __('Delivery note', 'taxmod-sales'), __('Qty', 'taxmod-sales'), __('Item', 'taxmod-sales'));

            if ($as === 'send' && self::queue() !== '' && method_exists(\Taxmod\WordPress\ModelDoor::class, 'queuePrint')) {
                $job = \Taxmod\WordPress\ModelDoor::shared()->queuePrint($pdf, 'A4', 'V-' . $sale->id, sprintf(/* translators: %s: sale number */ __('Delivery note %s', 'taxmod-sales'), $note['title']), 1, ['queue' => self::queue()]);
                wp_die(esc_html(sprintf(/* translators: %d: print job */ __('Sent to the print service as job %d.', 'taxmod-sales'), $job)), '', ['response' => 200, 'back_link' => true]);
            }

            nocache_headers();
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="delivery-note-' . (int) $sale->id . '.pdf"');
            echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput -- a PDF
            exit;
        }

        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        echo $this->page($note, (int) $sale->id); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in page()
        exit;
    }

    /** @param array{title: string, sender: list<string>, buyer: string, facts: list<array{0: string, 1: string}>, items: list<array{0: string, 1: string}>, text: list<string>, link: string, qr: string} $note */
    /** @return array<string, string> */
    private static function facts(): array
    {
        return [
            'number'   => __('Order', 'taxmod-sales'),
            'platform' => __('Platform', 'taxmod-sales'),
            'date'     => __('Date', 'taxmod-sales'),
        ];
    }

    private function page(array $note, int $sale = 0): string
    {
        $facts = self::facts();
        $lines = static fn (array $list): string => implode('<br>', array_map('esc_html', $list));
        $rows  = implode('', array_map(static fn (array $item): string => '<tr><td class="taxmod-sales-note-count">' . esc_html($item[0]) . '</td><td>' . esc_html($item[1]) . '</td></tr>', $note['items']));
        $css   = plugins_url('assets/delivery-note.css', dirname(__DIR__, 3) . '/wp_tax_log_sales.php');

        return '<!DOCTYPE html><html lang="' . esc_attr(get_bloginfo('language')) . '"><head><meta charset="utf-8"><title>' . esc_html(sprintf(__('Delivery note %s', 'taxmod-sales'), $note['title'])) . '</title>'
            . '<link rel="stylesheet" href="' . esc_url($css) . '"></head><body class="taxmod-sales-note">'
            . '<p class="taxmod-sales-note-bar"><button type="button" data-taxmod-sales-print>' . esc_html__('Print', 'taxmod-sales') . '</button>'
            . (! \TaxmodSales\WordPress\DeliveryNotePdf::available() || $sale === 0 ? '' : ' <a href="' . esc_url(self::url($sale, 'pdf')) . '">' . esc_html__('PDF', 'taxmod-sales') . '</a>'
                . (self::queue() === '' ? '' : ' <a href="' . esc_url(self::url($sale, 'send')) . '">' . esc_html__('To the print service', 'taxmod-sales') . '</a>')) . '</p>'
            . '<div class="taxmod-sales-note-head"><div><p class="taxmod-sales-note-sender">' . $lines($note['sender']) . '</p><p>' . esc_html($note['buyer']) . '</p></div>'
            . '<dl>' . implode('', array_map(static fn (array $f): string => '<dt>' . esc_html($facts[$f[0]] ?? $f[0]) . '</dt><dd>' . esc_html($f[1]) . '</dd>', $note['facts'])) . '</dl></div>'
            . '<h1>' . esc_html__('Delivery note', 'taxmod-sales') . '</h1>'
            . '<table><thead><tr><th class="taxmod-sales-note-count">' . esc_html__('Qty', 'taxmod-sales') . '</th><th>' . esc_html__('Item', 'taxmod-sales') . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<div class="taxmod-sales-note-foot"><p>' . $lines($note['text']) . '</p>'
            . ($note['qr'] === '' ? '' : '<div class="taxmod-sales-note-qr">' . $note['qr'] . '<br><small>' . esc_html($note['link']) . '</small></div>') . '</div>'
            . '<script src="' . esc_url(plugins_url('assets/delivery-note.js', dirname(__DIR__, 3) . '/wp_tax_log_sales.php')) . '"></script></body></html>';
    }

    /** The labels module draws the QR code; without it the note has none. @return \Closure(string): string|null */
    private static function qr(): ?\Closure
    {
        if (! class_exists(\TaxmodLabel\Core\Code\QrCode::class)) {
            return null;
        }

        return static function (string $link): string {
            $code = \TaxmodLabel\Core\Code\QrCode::encode($link);
            $q    = $code->quietModules();
            $size = $code->size() + 2 * $q;
            $rect = '';

            for ($y = 0; $y < $code->size(); $y++) {
                for ($x = 0; $x < $code->size(); $x++) {
                    if ($code->isDark($x, $y)) {
                        $rect .= 'M' . ($x + $q) . ' ' . ($y + $q) . 'h1v1h-1z';
                    }
                }
            }

            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $size . ' ' . $size . '" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><path d="' . $rect . '" fill="#000"/></svg>';
        };
    }
}
