<?php declare(strict_types=1);

/**
 * liste-1.0.1 (Ablauf-Test VK03, 23.12.): a bulk action of the sales names every row it left behind — sale number and reason —
 * in the modeller's error log (ListPage::reportDialog, Modeller 1.0.1), once, besides the count notice in the address.
 *
 *     php scripts/dev/bulk-report-check.php /path/to/wordpress
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

use Taxmod\WordPress\Admin\ListPage;
use TaxmodSales\WordPress\Admin\Bulk;
use TaxmodSales\WordPress\Admin\SalesPage;

$red   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$red): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $red += $ok ? 0 : 1;
};

wp_set_current_user(1);
$dialog = method_exists(ListPage::class, 'reportDialog');

// Three chosen, two refused: each() counts them and keeps every reason, not only the first.
$done = Bulk::each([11, 12, 13], static function (int $id): void {
    if ($id !== 11) {
        throw new RuntimeException('no stock for ' . $id);
    }
}, static fn (Throwable $e): string => $e->getMessage());
$check($done['ok'] === 1 && $done['err'] === 2, 'each(): 1 done, 2 not done', json_encode($done));
$check(($done['failed'] ?? []) === [12 => 'no stock for 12', 13 => 'no stock for 13'], 'each(): every failed row with its reason', json_encode($done['failed'] ?? null));

Bulk::remember('Book: not everything was booked', $done, static fn (int $id): array => ['label' => 'V-' . $id . ' · eBay 27-' . $id, 'url' => '']);
$_GET['err'] = '2';
$_GET['n']   = '1';
$_GET['why'] = '#12: no stock for 12'; // as PHP hands it over: decoded from the address
$html = Bulk::notice();
$check(str_contains($html, 'notice-error'), 'the count notice stays');

if ($dialog) {
    $check(str_contains($html, 'V-12 · eBay 27-12') && str_contains($html, 'V-13 · eBay 27-13'), 'the error log names both sales by number', substr(strip_tags($html), 0, 300));
    $check(str_contains($html, 'no stock for 13'), 'and the reason of the second, not only the first');
    $check((bool) preg_match('/1 (of|von) 3 (done|erledigt)/', strip_tags($html)), 'the summary counts done of chosen', substr(strip_tags($html), 0, 300));
    $check(! str_contains(Bulk::notice(), 'V-13'), 'shown once: the next page has no error log');
} else {
    $check(! str_contains($html, 'V-13'), 'modeller without reportDialog: notice only, nothing breaks');
}

// Nothing refused: nothing remembered.
Bulk::remember('Book: not everything was booked', Bulk::each([21], static fn (int $id): int => $id, static fn (Throwable $e): string => ''), static fn (int $id): array => ['label' => 'V-' . $id, 'url' => '']);
$_GET = [];
$check(Bulk::notice() === '', 'all done: neither notice nor error log');

// The sales page's row: a sale that is gone keeps its number, unlinked.
$row = (new ReflectionMethod(SalesPage::class, 'reportRow'))->invoke(new SalesPage(), 999999999);
$check(str_contains($row['label'], '999999999') && $row['url'] === '', 'a missing sale: its number, no link', json_encode($row));

echo $red === 0 ? "bulk-report-check: green\n" : "bulk-report-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
