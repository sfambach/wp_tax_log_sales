<?php declare(strict_types=1);

/**
 * D-1545: the offers list comes page by page through ListPage::paged, and a lot is named by its object number (D-1703), not by a
 * hand-written «P-». Draws the list with 30 made-up offers at 10 per page and reads the rows and the page links; nothing is written.
 *
 *     php scripts/dev/offers-paging-check.php [path/to/wordpress]
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require (getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

wp_set_current_user(1);

$red = 0;

function holds(string $what, bool $holds, string $detail = ''): int
{
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . ($holds || $detail === '' ? '' : ' — ' . $detail) . "\n";

    return $holds ? 0 : 1;
}

$offers = [];

for ($i = 1; $i <= 30; $i++) {
    $offers[] = new \TaxmodSales\Core\Offer($i, '__op Offer ' . $i, null, 1.0, 9.5, 2.9, '', '', '', '');
}

$draw = static function (string $page) use ($offers): string {
    $_GET['per_page'] = $_REQUEST['per_page'] = '10';
    $_GET['paged']    = $_REQUEST['paged'] = $page;
    $screen           = new \TaxmodSales\WordPress\Admin\OffersPage();

    return (string) (new ReflectionMethod($screen, 'list'))->invoke($screen, $offers, 'all');
};

$shown = static function (string $html): array {
    preg_match_all('/__op Offer (\d+)</', $html, $hits);

    return array_map('intval', $hits[1]);
};

$first = $draw('1');
$third = $draw('3');

$red += holds('page 1 shows the first 10 offers', $shown($first) === range(1, 10), implode(',', $shown($first)));
$red += holds('page 3 shows offers 21 to 30', $shown($third) === range(21, 30), implode(',', $shown($third)));
$red += holds('page 1 links to page 3', preg_match('/paged=3/', $first) === 1);

$recorded = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/RecordedPage.php');
$red     += holds('RecordedPage writes no «P-» by hand', preg_match("/'P-'\\s*\\./", $recorded) === 0);
$red     += holds('a lot reads as its object number', \Taxmod\WordPress\Admin\ObjectNumber::text('P', 12) === (array_key_exists('P', \Taxmod\WordPress\Printing\LabelKinds::all()) ? 'P-12' : '12'));

echo $red === 0 ? "offers-paging-check: ok\n" : "offers-paging-check: {$red} FAIL\n";
exit($red === 0 ? 0 : 1);
