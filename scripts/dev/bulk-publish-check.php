<?php declare(strict_types=1);

/**
 * 2.0 item 65: «Einstellen» for many prepared offers, as the row's — in the bulk choice under «Vorbereitet» and «Alle» with a
 * warning that it goes live, not under «Entwurf» or «Eingestellt»; every offer it could not list is named, never left out silently.
 *
 *     php scripts/dev/bulk-publish-check.php [path/to/wordpress]
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require (getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use TaxmodSales\Core\Offer;
use TaxmodSales\WordPress\Admin\OffersPage;

wp_set_current_user(1);

$red = 0;

function holds(string $what, bool $holds, string $detail = ''): int
{
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . ($holds || $detail === '' ? '' : ' — ' . $detail) . "\n";

    return $holds ? 0 : 1;
}

$offers = [new Offer(1, '__bp Offer', null, 1.0, 9.5, 2.9, '', '', '', '')];
$draw   = static function (string $tab) use ($offers): string {
    $screen = new OffersPage();

    return (string) (new ReflectionMethod($screen, 'list'))->invoke($screen, $offers, $tab);
};
$offered = static fn (string $html): bool => str_contains($html, 'value="' . OffersPage::BULK_PUBLISH . '"');

$red += holds('«Einstellen» stands in the bulk choice under «Vorbereitet»', $offered($draw(Offer::PREPARED)));
$red += holds('… and under «Alle»', $offered($draw('all')));
$red += holds('… not under «Entwurf» or «Eingestellt»', ! $offered($draw(Offer::DRAFT)) && ! $offered($draw(Offer::LISTED)));
$red += holds('it warns that the offers go live', str_contains($draw(Offer::PREPARED), esc_html__('The ticked prepared offers go live at their channel now. Drafts, listed offers and channels that need a typed address are reported as not done.', 'taxmod-sales')));
$red += holds('the action is registered', in_array(OffersPage::BULK_PUBLISH, OffersPage::ACTIONS, true));

final class BulkPublishRedirect extends RuntimeException
{
}

add_filter('wp_redirect', static function (string $to): never {
    throw new BulkPublishRedirect($to);
}, 1);

$_POST = $_REQUEST = ['action' => OffersPage::BULK_PUBLISH, '_wpnonce' => wp_create_nonce('taxmod_offers'), 'tab' => Offer::PREPARED, 'selected' => ['999999901', '999999902']];
$went  = '';

try {
    (new OffersPage())->handle(OffersPage::BULK_PUBLISH);
} catch (BulkPublishRedirect $redirect) {
    $went = $redirect->getMessage();
}

parse_str((string) parse_url($went, PHP_URL_QUERY), $query);
$red += holds('two offers that cannot be listed: none done, both named', ($query['n'] ?? '0') === '0' && ($query['err'] ?? '') === '2' && ($query['why'] ?? '') !== '', $went);

echo $red === 0 ? "bulk-publish-check: green\n" : "bulk-publish-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
