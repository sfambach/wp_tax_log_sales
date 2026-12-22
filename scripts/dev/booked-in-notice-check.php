<?php declare(strict_types=1);

/**
 * Load time 22.12. (Slot 4: «bookedInNotice» asked for every recorded sale on every admin page, 120–150 ms): without new stock
 * booked in by this user the notice reads nothing but the user's meta; with a booked material it asks as before.
 *
 *     php scripts/dev/booked-in-notice-check.php /path/to/wordpress
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

use TaxmodSales\WordPress\Admin\RecordedPage;

$red   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$red): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $red += $ok ? 0 : 1;
};

global $wpdb;
wp_set_current_user(1);
$meta  = (new ReflectionClassConstant(RecordedPage::class, 'BOOKED_IN'))->getValue();
$asked = static function () use ($wpdb): array {
    get_user_meta(1, '__warm', true);
    $before = $wpdb->num_queries;
    $html   = (new RecordedPage())->bookedInArea();

    return [$wpdb->num_queries - $before, $html];
};

delete_user_meta(1, $meta);
[$none, $html] = $asked();
$check($none === 0 && str_contains($html, 'taxmod-sales-booked-in'), "no meta: the area stands, no statement asked ({$none})");

update_user_meta(1, $meta, '');
[$empty] = $asked();
$check($empty <= 1, "an empty meta: nothing asked for the sales ({$empty})");

update_user_meta(1, $meta, [999999999]);
[$some] = $asked();
$check($some > 1, "a booked material: the recorded sales are asked as before ({$some})");
$check(get_user_meta(1, $meta, true) === '', 'and asked once: the meta is gone after');

delete_user_meta(1, $meta);
echo $red === 0 ? "booked-in-notice-check: green\n" : "booked-in-notice-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
