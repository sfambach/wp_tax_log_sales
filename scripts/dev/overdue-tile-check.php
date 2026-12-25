<?php declare(strict_types=1);
/**
 * Gesamttest 1.9.1, Hinweis B: the cockpit tile «Outbound overdue» opens «Alle» filtered to the late sales it counts — one sale
 * sold 30 days ago (late), one sold today (in time). The tile counts 1 and links to filter=overdue; the page shows only the late
 * sale, without the filter both. Runs against real WordPress with the stock module.
 *
 *     php scripts/dev/overdue-tile-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller, the stock module with its structure and a storage place (seed-stock.php). Everything written is
 * rolled back at the end.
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
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\Schema;
use TaxmodSales\Core\Stage;
use TaxmodSales\WordPress\SalesService;
use TaxmodSales\WordPress\Admin\StagePage;
use TaxmodStock\WordPress\StockService;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

wp_set_current_user(1);

if (! class_exists(StockService::class)) {
    echo "  --   the stock module is not active: nothing checked\n";
    exit(3);
}

$stock     = new StockService();
$structure = $stock->structure();
$door      = new ModelDoor();
$place     = (int) ($stock->table('location')->ids()[0] ?? 0);
$material  = (int) ($door->write([['op' => 'create_record', 'node' => $door->targetOf($structure->field('lot_thing'))]])['applied'][0]['id'] ?? 0);

if ($place === 0 || $material === 0) {
    echo "  --   no storage place or no material node in the stock structure: nothing checked\n";
    exit(3);
}


$materialNode = $door->targetOf($structure->field('lot_thing'));
$lotNode      = $door->targetOf($structure->field('line_lot'));

$text  = taxmodSaatKnoten(Branch::DataTypes, 'Text');
$model = (int) get_option('taxmod_branch_' . str_replace('-', '_', Branch::Model->value) . '_id', 0);
$line  = static fn (string $ref, string $node, string $name): array => ['op' => 'add_field', 'ref' => $ref, 'node' => $node, 'target' => $text, 'name' => $name, 'kind' => 'composition', 'multiplicity' => '0..1'];
$late  = gmdate('Y-m-d', strtotime(current_time('Y-m-d')) - 30 * 86400);
$today = current_time('Y-m-d');
$item  = static fn (string $ref): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@item'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@label' => '__ot item', '@count' => '1', '@material' => (string) $material]],
];
$sale  = static fn (string $ref, string $number, string $item, string $day): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@sale'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@number' => $number, '@platform' => 'Shop', '@buyer' => '__ot', '@date' => $day . ' 00:00:00',
        '@items' => ['values' => ['@' . $item]], '@stage' => '@' . Stage::SOLD]],
];
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'sale', 'name' => '__ot Verkäufe', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'item', 'name' => '__ot Verkaufte Artikel', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'stages', 'name' => '__ot Stufen', 'parent' => $model],
    ...array_map(static fn (string $stage): array => ['op' => 'create_record', 'ref' => $stage, 'node' => '@stages'], Stage::ALL),
    $line('label', '@item', '__ot Bezeichnung'), $line('count', '@item', '__ot Menge'),
    $line('number', '@sale', '__ot Nummer'), $line('platform', '@sale', '__ot Plattform'), $line('buyer', '@sale', '__ot Käufer'), $line('date', '@sale', '__ot Datum'),
    ['op' => 'add_field', 'ref' => 'items', 'node' => '@sale', 'target' => '@item', 'name' => '__ot Artikel', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'stage', 'node' => '@sale', 'target' => '@stages', 'name' => '__ot Stufe', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'material', 'node' => '@item', 'target' => $materialNode, 'name' => '__ot Material', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'lot', 'node' => '@item', 'target' => $lotNode, 'name' => '__ot Bestandsposten', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ...$item('i1'),
    ...$sale('s1', '__ot-late', 'i1', $late),
    ...$item('i2'),
    ...$sale('s2', '__ot-fresh', 'i2', $today),
]);
$roles = array_replace_recursive((array) get_option('taxmod_roles', []), [
    'nodes'  => ['sale' => $refs['sale'], 'sold_item' => $refs['item'], 'material' => $materialNode],
    'fields' => ['label' => $refs['label'], 'sale_number' => $refs['number'], 'sale_platform' => $refs['platform'], 'sale_buyer' => $refs['buyer'],
        'sale_date' => $refs['date'], 'sale_items' => $refs['items'], 'item_count' => $refs['count'], 'item_material' => $refs['material'],
        'item_lot' => $refs['lot'], 'sale_stage' => $refs['stage']],
    'values' => array_combine(Stage::ALL, array_map(static fn (string $stage): int => $refs[$stage], Stage::ALL)),
]);
// The sample has no packaging and no offers: roles a site may carry for them would point the sales at other nodes.
unset($roles['nodes']['packing_line'], $roles['fields']['sale_packing'], $roles['fields']['packing_part'], $roles['fields']['packing_count']);
update_option('taxmod_roles', $roles);
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);

update_option(\TaxmodSales\WordPress\Admin\SettingsTab::OVERDUE_DAYS, ['handover' => 3, 'delivery' => 14]);
(new SalesService())->sales();

echo "\n== Kachel ==\n";
$tiles = SalesService::overdueTile([]);
$tile  = $tiles[0] ?? [];
check('the tile counts the one late sale', (int) ($tile[1] ?? 0) === 1, json_encode($tiles));
check('the tile links to «Alle» with filter=overdue', str_contains((string) ($tile[2] ?? ''), 'module=' . StagePage::slug(StagePage::ALL))
    && str_contains((string) ($tile[2] ?? ''), 'filter=' . StagePage::OVERDUE), (string) ($tile[2] ?? ''));

echo "\n== Seite ==\n";
$page = static fn (): string => (new StagePage(StagePage::ALL, new SalesService()))->render();
$_GET['filter'] = StagePage::OVERDUE;
$html = $page();
check('filtered: the late sale is shown', str_contains($html, '__ot-late'));
check('filtered: the sale in time is not shown', ! str_contains($html, '__ot-fresh'));
check('filtered: the heading names the filter', str_contains($html, esc_html__('Outbound overdue', 'taxmod-sales')));
unset($_GET['filter']);
$html = $page();
check('unfiltered: both sales are shown', str_contains($html, '__ot-late') && str_contains($html, '__ot-fresh'));

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
