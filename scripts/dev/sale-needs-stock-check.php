<?php declare(strict_types=1);
/**
 * Stefan 2026-12-20 «wenn es keinen Bestand gibt, kann ich ja auch nichts verkaufen … machen wir das ab jetzt»: a sale dated from
 * SalesService::RECORD_UNTIL on is booked only from stock — without a lot it is refused and nothing is written. An older sale
 * still records its lot first («Nacherfassung», D-1260). Runs against real WordPress with the stock module.
 *
 *     php scripts/dev/sale-needs-stock-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller and the stock module with its structure (seed-stock.php). Everything written is rolled back.
 */
$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require $modeller . '/scripts/dev/lib/no-write.php';
require $modeller . '/scripts/dev/lib/beispiel.php';

use Taxmod\Core\Model\Branch;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\Schema;
use TaxmodSales\Core\Stage;
use TaxmodSales\WordPress\SalesService;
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

// A material of its own with two pieces in stock, booked in as a correction at the first place (rolled back with the rest).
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
$item  = static fn (string $ref): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@item'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@label' => '__ns item', '@count' => '1', '@material' => (string) $material]],
];
$sale  = static fn (string $ref, string $number, string $item, string $day): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@sale'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@number' => $number, '@platform' => 'Shop', '@buyer' => '__ns', '@date' => $day . ' 00:00:00',
        '@items' => ['values' => ['@' . $item]], '@stage' => '@' . Stage::LABEL]],
];
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'sale', 'name' => '__ns Verkäufe', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'item', 'name' => '__ns Verkaufte Artikel', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'stages', 'name' => '__ns Stufen', 'parent' => $model],
    ...array_map(static fn (string $stage): array => ['op' => 'create_record', 'ref' => $stage, 'node' => '@stages'], Stage::ALL),
    $line('label', '@item', '__ns Bezeichnung'), $line('count', '@item', '__ns Menge'),
    $line('number', '@sale', '__ns Nummer'), $line('platform', '@sale', '__ns Plattform'), $line('buyer', '@sale', '__ns Käufer'), $line('date', '@sale', '__ns Datum'),
    ['op' => 'add_field', 'ref' => 'items', 'node' => '@sale', 'target' => '@item', 'name' => '__ns Artikel', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'stage', 'node' => '@sale', 'target' => '@stages', 'name' => '__ns Stufe', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'material', 'node' => '@item', 'target' => $materialNode, 'name' => '__ns Material', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'lot', 'node' => '@item', 'target' => $lotNode, 'name' => '__ns Bestandsposten', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ...$item('i1'), ...$item('i2'),
    ...$sale('s1', '__ns-alt', 'i1', '2026-12-19'),
    ...$sale('s2', '__ns-neu', 'i2', SalesService::RECORD_UNTIL),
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

$booked = static fn (int $sale): bool => array_filter((new SalesService())->sale($sale)->items, static fn ($i): bool => $i->isBooked()) !== [];
$last   = static fn (): int => (int) $GLOBALS['wpdb']->get_var('SELECT MAX(id) FROM ' . Schema::table('changelog'));

check('the sales can be booked here', (new SalesService())->canBook());
check('no stock for the material', (new StockService())->ledger()->stockOf($material) < 1e-9);

echo "\n== ab dem Stichtag: ohne Bestand abgelehnt ==\n";
$mark = $last();

try {
    (new SalesService())->book($refs['s2']);
    check('a sale dated ' . SalesService::RECORD_UNTIL . ' without stock is refused', false);
} catch (\TaxmodSales\Core\SalesError $e) {
    check('a sale dated ' . SalesService::RECORD_UNTIL . ' without stock is refused', $e->reason === 'no_stock_to_sell', $e->reason);
}

check('… nothing written, the item not booked', $last() === $mark && ! $booked($refs['s2']));

echo "\n== davor: Nacherfassung wie bisher ==\n";
// The recording needs a place; the sample's material has none of its own (rolled back with the rest).
update_option(StockService::LOCATIONS, ['unreferenced' => $place] + (array) get_option(StockService::LOCATIONS, []));
try {
    (new SalesService())->book($refs['s1']);
    check('a sale dated the day before is booked, its lot recorded first', $booked($refs['s1']));
} catch (\TaxmodSales\Core\SalesError $e) {
    check('a sale dated the day before is booked, its lot recorded first', false, $e->reason . ': ' . $e->getMessage());
}

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
