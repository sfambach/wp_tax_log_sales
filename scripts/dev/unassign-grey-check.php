<?php declare(strict_types=1);
/**
 * Stefan 2026-12-19: a way back that cannot go now shows grey with the step back it needs, never hidden. A booked sold item keeps
 * its material: «Release assignment» stays visible but disabled, naming «Undo booking» first. An unbooked item with material has
 * the button active. Checked on the item details and on the sale's row. Runs against real WordPress with the stock module.
 *
 *     php scripts/dev/unassign-grey-check.php [path/to/wordpress]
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

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require $modeller . '/scripts/dev/lib/no-write.php';
require $modeller . '/scripts/dev/lib/beispiel.php';

use Taxmod\Core\Model\Branch;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\Schema;
use TaxmodSales\Core\Stage;
use TaxmodSales\WordPress\SalesService;
use TaxmodSales\WordPress\Admin\SalesPage;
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

$stock->bookCorrection([['thing' => $material, 'place' => $place, 'quantity' => '1']], '__ug stock for the unassign check', '2026-12-18');

$materialNode = $door->targetOf($structure->field('lot_thing'));
$lotNode      = $door->targetOf($structure->field('line_lot'));

$text  = taxmodSaatKnoten(Branch::DataTypes, 'Text');
$model = (int) get_option('taxmod_branch_' . str_replace('-', '_', Branch::Model->value) . '_id', 0);
$line  = static fn (string $ref, string $node, string $name): array => ['op' => 'add_field', 'ref' => $ref, 'node' => $node, 'target' => $text, 'name' => $name, 'kind' => 'composition', 'multiplicity' => '0..1'];
$item  = static fn (string $ref): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@item'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@label' => '__ug item', '@count' => '1', '@material' => (string) $material]],
];
$sale  = static fn (string $ref, string $number, string $item): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@sale'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@number' => $number, '@platform' => 'Shop', '@buyer' => '__ug', '@date' => '2026-12-18 00:00:00',
        '@items' => ['values' => ['@' . $item]], '@stage' => '@' . Stage::LABEL]],
];
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'sale', 'name' => '__ug Verkäufe', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'item', 'name' => '__ug Verkaufte Artikel', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'stages', 'name' => '__ug Stufen', 'parent' => $model],
    ...array_map(static fn (string $stage): array => ['op' => 'create_record', 'ref' => $stage, 'node' => '@stages'], Stage::ALL),
    $line('label', '@item', '__ug Bezeichnung'), $line('count', '@item', '__ug Menge'),
    $line('number', '@sale', '__ug Nummer'), $line('platform', '@sale', '__ug Plattform'), $line('buyer', '@sale', '__ug Käufer'), $line('date', '@sale', '__ug Datum'),
    ['op' => 'add_field', 'ref' => 'items', 'node' => '@sale', 'target' => '@item', 'name' => '__ug Artikel', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'stage', 'node' => '@sale', 'target' => '@stages', 'name' => '__ug Stufe', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'material', 'node' => '@item', 'target' => $materialNode, 'name' => '__ug Material', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'lot', 'node' => '@item', 'target' => $lotNode, 'name' => '__ug Bestandsposten', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ...$item('i1'),
    ...$sale('s1', '__ug-1', 'i1'),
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

// A fresh page and service for each look: the service keeps what it read.
$details = static fn (): string => (string) (new SalesPage(new SalesService()))->listDetails(null, SalesPage::DETAILS, ['sale' => (string) $refs['s1'], 'tab' => '']);
$row     = static function () use ($refs): string {
    $service = new SalesService();

    return (string) (new ReflectionMethod(SalesPage::class, 'unassignButton'))->invoke(new SalesPage($service), $service->sale($refs['s1']), '');
};
$hint    = __('Release assignment: the item is booked. First «Undo booking» (or move «Handed over» one stage back), then release.', 'taxmod-sales');
$grey    = static fn (string $html): bool => str_contains($html, 'disabled title="' . esc_attr($hint) . '"');
$active  = static fn (string $html): bool => (bool) preg_match('/name="do" value="unassign(_sale)?"/', $html);

check('the sale can be staged and booked here', (new SalesService())->canStage() && (new SalesService())->canBook());

echo "\n== ungebucht: «Zuordnung lösen» aktiv ==\n";
$html = $details();
check('the item offers an active «Release assignment»', $active($html) && ! $grey($html), strip_tags($html));
$html = $row();
check('the row offers an active «Release assignment»', $active($html) && ! $grey($html), $html);

echo "\n== gebucht: grau mit Rückweg-Hinweis ==\n";
(new SalesService())->moveStage([$refs['s1']], Stage::LABEL, Stage::HANDOVER);
check('the item is booked', array_filter((new SalesService())->sale($refs['s1'])->items, static fn ($i): bool => $i->isBooked()) !== []);
$html = $details();
check('the item shows «Release assignment» grey, naming «Undo booking»', $grey($html) && ! $active($html), $html);
$html = $row();
check('the row shows «Release assignment» grey, naming «Undo booking»', $grey($html) && ! $active($html), $html === '' ? '(hidden)' : $html);

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
