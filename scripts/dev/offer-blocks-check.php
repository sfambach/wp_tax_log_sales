<?php declare(strict_types=1);
/**
 * Stefan 2026-12-22: «Angebotsbausteine bearbeiten» opened the node in the whole tree instead of the texts. The blocks now have
 * their own list in Offers (view «bausteine»), the node's home (taxmod_node_home) points there and the link on the offers page
 * too. Renders the list of two sample blocks against real WordPress.
 *
 *     php scripts/dev/offer-blocks-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller. Everything written is rolled back at the end.
 */
$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require $modeller . '/scripts/dev/lib/no-write.php';
require $modeller . '/scripts/dev/lib/beispiel.php';

use Taxmod\Core\Model\Branch;
use TaxmodSales\Core\Offers;
use TaxmodSales\WordPress\Admin\OffersPage;
use TaxmodSales\WordPress\Plugin;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

wp_set_current_user(1);

$text  = taxmodSaatKnoten(Branch::DataTypes, 'Text');
$model = (int) get_option('taxmod_branch_' . str_replace('-', '_', Branch::Model->value) . '_id', 0);
$line  = static fn (string $ref, string $node, string $name): array => ['op' => 'add_field', 'ref' => $ref, 'node' => $node, 'target' => $text, 'name' => $name, 'kind' => 'composition', 'multiplicity' => '0..1'];
$offerFields = ['offer_material', 'offer_count', 'offer_price', 'offer_postage', 'offer_text', 'offer_ebay_offer', 'offer_listing'];
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'offer', 'name' => '__ob Angebote', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'block', 'name' => '__ob Angebotsbausteine', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'other', 'name' => '__ob Anderer Knoten', 'parent' => $model],
    ...array_map(static fn (string $role): array => $line($role, '@offer', '__ob ' . $role), $offerFields),
    $line('label', '@block', '__ob Bezeichnung'), $line('block_text', '@block', '__ob Text'),
    ['op' => 'create_record', 'ref' => 'b1', 'node' => '@block'],
    ['op' => 'set_values', 'record' => '@b1', 'values' => ['@label' => '__ob Einleitung', '@block_text' => '__ob Zeile eins']],
    ['op' => 'create_record', 'ref' => 'b2', 'node' => '@block'],
    ['op' => 'set_values', 'record' => '@b2', 'values' => ['@label' => '__ob Schluss', '@block_text' => '__ob Viel Spaß']],
]);
$roles = array_replace_recursive((array) get_option('taxmod_roles', []), [
    'nodes'  => ['offer' => $refs['offer'], 'offer_block' => $refs['block']],
    'fields' => ['label' => $refs['label'], 'block_text' => $refs['block_text']] + array_combine($offerFields, array_map(static fn (string $role): int => $refs[$role], $offerFields)),
]);

foreach (Offers::OPTIONAL_ROLES['fields'] as $optional) {
    unset($roles['fields'][$optional]);
}

update_option('taxmod_roles', $roles);
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);
(new ReflectionProperty(Plugin::class, 'blockNode'))->setValue(null, null);

$list = OffersPage::url(['view' => OffersPage::BLOCKS]);

echo "\n== taxmod_node_home ==\n";
check('the blocks\' node opens on their list', apply_filters('taxmod_node_home', '', $refs['block'], 'taxmod-lager-modul') === $list, (string) apply_filters('taxmod_node_home', '', $refs['block'], 'taxmod-lager-modul'));
check('another node is left as it came', Plugin::nodeHome('', $refs['other']) === '');
check('an address already set stays', Plugin::nodeHome('https://example.org/x', $refs['block']) === 'https://example.org/x');

echo "\n== Liste ==\n";
$_GET['view'] = OffersPage::BLOCKS;
$html = (new OffersPage())->render();
unset($_GET['view']);
check('the list is headed «Offer blocks»', str_contains($html, esc_html(__('Offer blocks', 'taxmod-sales'))), substr(strip_tags($html), 0, 300));

foreach ([['__ob Einleitung', '__ob Zeile eins'], ['__ob Schluss', '__ob Viel Spaß']] as [$name, $words]) {
    $row = preg_match('#<tr[^>]*>(?:(?!</tr>).)*' . preg_quote($name, '#') . '(?:(?!</tr>).)*</tr>#su', $html, $found) ? $found[0] : '';
    check("«{$name}» stands with its text", $row !== '' && str_contains($row, esc_html($words)), strip_tags($row));
}

echo "\n== Link auf der Angebotsseite ==\n";
$notice = (string) (new ReflectionMethod(OffersPage::class, 'blocksNotice'))->invoke(new OffersPage());
check('«Edit offer blocks» leads to the list', (bool) preg_match('#<a [^>]*href="[^"]*view=' . OffersPage::BLOCKS . '[^"]*"[^>]*>[^<]*' . preg_quote(esc_html(__('Edit offer blocks', 'taxmod-sales')), '#') . '#u', $notice), $notice);

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
