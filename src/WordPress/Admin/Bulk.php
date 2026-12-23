<?php declare(strict_types=1);

namespace TaxmodSales\WordPress\Admin;

use Taxmod\WordPress\Admin\ListPage;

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
        $ok     = 0;
        $err    = 0;
        $why    = '';
        $failed = [];

        foreach ($ids as $id) {
            try {
                $work($id);
                $ok++;
            } catch (\Throwable $error) {
                error_log('Taxmod Sales bulk act failed at ' . $id . ': ' . $error::class . ': ' . $error->getMessage());
                $err++;
                $failed[$id] = $reason($error);
                $why = $why !== '' ? $why : '#' . $id . ': ' . $failed[$id];
            }
        }

        return ['ok' => $ok, 'err' => $err, 'why' => rawurlencode(mb_substr($why, 0, 300)), 'failed' => $failed];
    }

    /** Where {@see self::remember()} keeps the error log for the page the action returns to, per user. */
    private const REPORT = 'taxmod_sales_bulk_report_';

    /**
     * Stefan 22.12.2026 «popup mit fehlerprotokoll bei massenaktion» (liste-1.0.1, Ablauf-Test VK03): every row a bulk action left
     * behind, each by its own name and with its reason, kept for the page the action returns to — {@see self::notice()} shows it
     * once as the modeller's error log (Modeller 1.0.1, `ListPage::reportDialog`). The address keeps carrying count and first reason.
     *
     * @param array{ok: int, err: int, failed?: array<int, string>} $done   what {@see self::each()} returned
     * @param callable(int): array{label: string, url: string}     $row    a failed id → its name and the address of its row
     */
    public static function remember(string $title, array $done, callable $row): void
    {
        $failed = (array) ($done['failed'] ?? []);

        if ($failed === []) {
            return;
        }

        $rows = [];

        foreach ($failed as $id => $reason) {
            $rows[] = $row((int) $id) + ['reason' => (string) $reason];
        }

        set_transient(self::REPORT . get_current_user_id(), [
            'title'   => $title,
            /* translators: 1: rows done, 2: rows chosen */
            'summary' => sprintf(__('%1$d of %2$d done. Not done:', 'taxmod-sales'), (int) $done['ok'], (int) $done['ok'] + count($rows)),
            'rows'    => $rows,
        ], 60);
    }

    /** The error log {@see self::remember()} kept, once; '' without one or with a modeller that cannot draw it (before 1.0.1). */
    public static function report(): string
    {
        $key    = self::REPORT . get_current_user_id();
        $report = get_transient($key);

        if (! is_array($report) || ! is_array($report['rows'] ?? null) || ! method_exists(ListPage::class, 'reportDialog')) {
            return '';
        }

        delete_transient($key);
        $rows = array_values(array_map(static fn (array $row): array => [
            'label'  => (string) ($row['label'] ?? ''),
            'url'    => (string) ($row['url'] ?? ''),
            'reason' => (string) ($row['reason'] ?? ''),
        ], array_filter($report['rows'], 'is_array')));

        return $rows === [] ? '' : ListPage::reportDialog((string) ($report['title'] ?? ''), (string) ($report['summary'] ?? ''), $rows);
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
            return self::report();
        }

        $why = sanitize_text_field(wp_unslash((string) ($_GET['why'] ?? '')));

        /* translators: %d: number of rows that failed */
        return '<div class="notice notice-error"><p>' . esc_html(sprintf(_n('%d entry not done.', '%d entries not done.', $err, 'taxmod-sales'), $err)
            . ($why === '' ? '' : ' ' . $why)) . '</p></div>' . self::report();
    }
}
