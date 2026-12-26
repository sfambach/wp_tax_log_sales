<?php declare(strict_types=1);

namespace TaxmodSales\WordPress\Admin;

use Taxmod\WordPress\Admin\ListPage;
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

    public static function url(int $sale): string
    {
        return wp_nonce_url(add_query_arg(['action' => self::ACTION, 'sale' => (string) $sale], admin_url('admin-post.php')), self::NONCE);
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
            // D-1254: back to the page with the message in its message field, never a bare error page.
            ListPage::fail(__('No permission.', 'taxmod-sales'));
        }

        check_admin_referer(self::NONCE);

        try {
            $sale = $this->service->sale(absint($_GET['sale'] ?? 0));
        } catch (SalesError $error) {
            ListPage::fail($error->getMessage());
        }

        $materials = array_values(array_filter(array_map(static fn ($item): ?int => $item->material, $sale->items)));
        $names     = $materials === [] ? [] : $this->service->labelsOf($materials);
        $date      = wp_date(get_option('date_format') ?: 'd.m.Y', strtotime($sale->day() !== '' ? $sale->day() : 'now') ?: time());
        // R9 (Earth 26.12.): the quantity says its unit, read from the stock in one call (D-1298: «Stück» where none is set).
        $units     = $materials === [] || ! has_filter('taxmod_stock_units_of') ? null : apply_filters('taxmod_stock_units_of', null, ['things' => $materials]);
        $note      = DeliveryNote::of($sale, self::texts(), $names, (string) $date, self::qr(), static fn (float $count): string => ListPage::number($count),
            is_array($units) ? array_map('strval', $units) : []);

        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        echo $this->page($note); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in page()
        exit;
    }

    /** @param array{title: string, sender: list<string>, buyer: string, facts: list<array{0: string, 1: string}>, items: list<array{0: string, 1: string}>, text: list<string>, link: string, qr: string} $note */
    private function page(array $note): string
    {
        $facts = [
            'number'   => __('Order', 'taxmod-sales'),
            'platform' => __('Platform', 'taxmod-sales'),
            'date'     => __('Date', 'taxmod-sales'),
        ];
        $lines = static fn (array $list): string => implode('<br>', array_map('esc_html', $list));
        $rows  = implode('', array_map(static fn (array $item): string => '<tr><td class="taxmod-sales-note-count">' . esc_html($item[0]) . '</td><td>' . esc_html($item[1]) . '</td></tr>', $note['items']));
        $css   = plugins_url('assets/delivery-note.css', dirname(__DIR__, 3) . '/wp_tax_log_sales.php');

        return '<!DOCTYPE html><html lang="' . esc_attr(get_bloginfo('language')) . '"><head><meta charset="utf-8"><title>' . esc_html(sprintf(__('Delivery note %s', 'taxmod-sales'), $note['title'])) . '</title>' // S5: print sheet, its own document
            . '<link rel="stylesheet" href="' . esc_url($css) . '"></head><body class="taxmod-sales-note">'
            . '<p class="taxmod-sales-note-bar"><button type="button" data-taxmod-sales-print>' . esc_html__('Print', 'taxmod-sales') . '</button></p>' // S5: print sheet, its own document
            . '<div class="taxmod-sales-note-head"><div><p class="taxmod-sales-note-sender">' . $lines($note['sender']) . '</p><p>' . esc_html($note['buyer']) . '</p></div>'
            . '<dl>' . implode('', array_map(static fn (array $f): string => '<dt>' . esc_html($facts[$f[0]] ?? $f[0]) . '</dt><dd>' . esc_html($f[1]) . '</dd>', $note['facts'])) . '</dl></div>'
            . '<h1>' . esc_html__('Delivery note', 'taxmod-sales') . '</h1>' // S5: print sheet, its own document
            . '<table><thead><tr><th class="taxmod-sales-note-count">' . esc_html__('Qty', 'taxmod-sales') . '</th><th>' . esc_html__('Item', 'taxmod-sales') . '</th></tr></thead><tbody>' . $rows . '</tbody></table>' // S5: print sheet, its own document
            . '<div class="taxmod-sales-note-foot"><p>' . $lines($note['text']) . '</p>'
            . ($note['qr'] === '' ? '' : '<div class="taxmod-sales-note-qr">' . $note['qr'] . '<br><small>' . esc_html($note['link']) . '</small></div>') . '</div>'
            . '<script src="' . esc_url(plugins_url('assets/delivery-note.js', dirname(__DIR__, 3) . '/wp_tax_log_sales.php')) . '"></script></body></html>'; // S5: print sheet, its own document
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
