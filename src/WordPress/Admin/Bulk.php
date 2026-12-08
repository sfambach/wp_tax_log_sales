<?php declare(strict_types=1);

namespace TaxmodSales\WordPress\Admin;

/**
 * A bulk action over the ticked rows (D-1254, D-1611): each row on its own, so one failing row (an eBay error) neither hides the
 * others nor comes back without a word — the count of failures and the first reason travel in the address back to the page.
 */
final class Bulk
{
    /**
     * @param list<int>                    $ids
     * @param callable(int): mixed         $work
     * @param callable(\Throwable): string $reason
     * @return array{ok: int, err: int, why: string} the address arguments for the way back; `why` url-encoded (add_query_arg does not)
     */
    public static function each(array $ids, callable $work, callable $reason): array
    {
        $ok  = 0;
        $err = 0;
        $why = '';

        foreach ($ids as $id) {
            try {
                $work($id);
                $ok++;
            } catch (\Throwable $error) {
                error_log('Taxmod Sales bulk act failed at ' . $id . ': ' . $error::class . ': ' . $error->getMessage());
                $err++;
                $why = $why !== '' ? $why : '#' . $id . ': ' . $reason($error);
            }
        }

        return ['ok' => $ok, 'err' => $err, 'why' => rawurlencode(mb_substr($why, 0, 300))];
    }

    /** Whether the last bulk action did nothing at all: then its success line stays away. */
    public static function nothingDone(): bool
    {
        return absint($_GET['err'] ?? 0) > 0 && absint($_GET['n'] ?? 0) === 0;
    }

    /** The failures of the last bulk action as a notice, read from the address. */
    public static function notice(): string
    {
        $err = absint($_GET['err'] ?? 0);

        if ($err === 0) {
            return '';
        }

        $why = sanitize_text_field(wp_unslash((string) ($_GET['why'] ?? '')));

        /* translators: %d: number of rows that failed */
        return '<div class="notice notice-error inline"><p>' . esc_html(sprintf(_n('%d Eintrag nicht ausgeführt.', '%d Einträge nicht ausgeführt.', $err, 'taxmod-sales'), $err)
            . ($why === '' ? '' : ' ' . $why)) . '</p></div>';
    }
}
