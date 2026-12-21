<?php declare(strict_types=1);
/**
 * Stefan 2026-12-20: in the sales list the sale's own number and the platform's number each stand in a column of their own, and
 * a sold item with an assigned material keeps the text it was sold under, with the material's own name beneath it as a link —
 * so a wrong assignment shows (V-41857). Renders the list of one sample sale against real WordPress.
 *
 *     php scripts/dev/sales-list-columns-check.php [path/to/wordpress]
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
// The list draws WordPress' bulk bar (get_submit_button), an admin template function.
require_once ABSPATH . 'wp-admin/includes/template.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require $modeller . '/scripts/dev/lib/no-write.php';
require $modeller . '/scripts/dev/lib/beispiel.php';

use Taxmod\Core\Model\Branch;
use TaxmodSales\Core\Stage;
use TaxmodSales\WordPress\Admin\SalesPage;
use TaxmodSales\WordPress\SalesService;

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
// The material is a record with a name of its own; a node of the sample carries it, so no stock structure is needed.
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'sale', 'name' => '__sl Verkäufe', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'item', 'name' => '__sl Verkaufte Artikel', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'stages', 'name' => '__sl Stufen', 'parent' => $model],
    ...array_map(static fn (string $stage): array => ['op' => 'create_record', 'ref' => $stage, 'node' => '@stages'], Stage::ALL),
    $line('label', '@item', '__sl Bezeichnung'), $line('count', '@item', '__sl Menge'),
    $line('number', '@sale', '__sl Nummer'), $line('platform', '@sale', '__sl Plattform'), $line('buyer', '@sale', '__sl Käufer'), $line('date', '@sale', '__sl Datum'),
    ['op' => 'add_field', 'ref' => 'items', 'node' => '@sale', 'target' => '@item', 'name' => '__sl Artikel', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'stage', 'node' => '@sale', 'target' => '@stages', 'name' => '__sl Stufe', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'material', 'node' => '@item', 'target' => '@item', 'name' => '__sl Material', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'lot', 'node' => '@item', 'target' => '@item', 'name' => '__sl Bestandsposten', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'm1', 'node' => '@item'],
    ['op' => 'set_values', 'record' => '@m1', 'values' => ['@label' => '__sl Stiftleiste 1x40']],
    ['op' => 'create_record', 'ref' => 'i1', 'node' => '@item'],
    ['op' => 'set_values', 'record' => '@i1', 'values' => ['@label' => '__sl eBay Buchsenleiste 2x20', '@count' => '1', '@material' => '@m1']],
    ['op' => 'create_record', 'ref' => 's1', 'node' => '@sale'],
    ['op' => 'set_values', 'record' => '@s1', 'values' => ['@number' => '17-14747-01781', '@platform' => 'eBay', '@buyer' => '__sl', '@date' => '2026-12-18 00:00:00',
        '@items' => ['values' => ['@i1']], '@stage' => '@' . Stage::LABEL]],
]);
$roles = array_replace_recursive((array) get_option('taxmod_roles', []), [
    'nodes'  => ['sale' => $refs['sale'], 'sold_item' => $refs['item'], 'material' => $refs['item']],
    'fields' => ['label' => $refs['label'], 'sale_number' => $refs['number'], 'sale_platform' => $refs['platform'], 'sale_buyer' => $refs['buyer'],
        'sale_date' => $refs['date'], 'sale_items' => $refs['items'], 'item_count' => $refs['count'], 'item_material' => $refs['material'], 'item_lot' => $refs['lot'], 'sale_stage' => $refs['stage']],
    'values' => array_combine(Stage::ALL, array_map(static fn (string $stage): int => $refs[$stage], Stage::ALL)),
]);
unset($roles['nodes']['packing_line'], $roles['fields']['sale_packing'], $roles['fields']['packing_part'], $roles['fields']['packing_count']);
update_option('taxmod_roles', $roles);
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);

$service = new SalesService();
$shown   = array_values(array_filter($service->sales(), static fn ($sale): bool => $sale->id === $refs['s1']));
check('the sample sale is read', count($shown) === 1);

$html  = (string) (new ReflectionMethod(SalesPage::class, 'list'))->invoke(new SalesPage($service), $shown, '');
$row   = preg_match('#<tr[^>]*>(?:(?!</tr>).)*17-14747-01781(?:(?!</tr>).)*</tr>#s', $html, $found) ? $found[0] : '';
$cells = preg_match_all('#<td[^>]*>(.*?)</td>#s', $row, $m) ? $m[1] : [];

echo "\n== Spalten ==\n";
check('the list has a column «External number»', str_contains($html, esc_html(__('External number', 'taxmod-sales'))), strip_tags($html));
check('the platform\'s number stands in a cell of its own', in_array('eBay 17-14747-01781', array_map(static fn (string $c): string => trim(strip_tags($c)), $cells), true), implode(' | ', array_map('strip_tags', $cells)));

echo "\n== Zugeordneter Artikel ==\n";
check('the sold text stays as it came', str_contains($row, '__sl eBay Buchsenleiste 2x20'), strip_tags($row));
check('the material follows under it by its own name, as a link', (bool) preg_match('#→\s*<a [^>]*href="[^"]+"[^>]*>__sl Stiftleiste 1x40</a>#u', $row), $row);

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
