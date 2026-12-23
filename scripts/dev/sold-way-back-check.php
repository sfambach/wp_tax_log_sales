<?php declare(strict_types=1);
/**
 * VK11 (flow test 23.12.): «Verkauft» is the first stage of the goods issue and had no way back, neither at the row nor in the
 * bar. Stefan's rule «Rückweg an Zeile, Mehrfachaktion und Übersicht»: an assigned sale offers «Release assignment», a booked
 * one «Undo booking», both at the row and as bulk actions, on «Verkauft» and on «Alle»; the row's form posts the stage so the
 * act comes back to it. Runs against real WordPress with the stock module.
 *
 *     php scripts/dev/sold-way-back-check.php [path/to/wordpress]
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
require_once ABSPATH . 'wp-admin/includes/template.php';

use Taxmod\Core\Model\Branch;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\Schema;
use TaxmodSales\Core\Stage;
use TaxmodSales\WordPress\SalesService;
use TaxmodSales\WordPress\Admin\SalesPage;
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

$stock->bookCorrection([['thing' => $material, 'place' => $place, 'quantity' => '1']], '__vk stock for the way-back check', '2026-12-18');

$materialNode = $door->targetOf($structure->field('lot_thing'));
$lotNode      = $door->targetOf($structure->field('line_lot'));

$text  = taxmodSaatKnoten(Branch::DataTypes, 'Text');
$model = (int) get_option('taxmod_branch_' . str_replace('-', '_', Branch::Model->value) . '_id', 0);
$line  = static fn (string $ref, string $node, string $name): array => ['op' => 'add_field', 'ref' => $ref, 'node' => $node, 'target' => $text, 'name' => $name, 'kind' => 'composition', 'multiplicity' => '0..1'];
$item  = static fn (string $ref): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@item'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@label' => '__vk item', '@count' => '1', '@material' => (string) $material]],
];
$sale  = static fn (string $ref, string $number, string $item): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@sale'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@number' => $number, '@platform' => 'Shop', '@buyer' => '__vk', '@date' => '2026-12-18 00:00:00',
        '@items' => ['values' => ['@' . $item]], '@stage' => '@' . Stage::SOLD]],
];
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'sale', 'name' => '__vk Verkäufe', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'item', 'name' => '__vk Verkaufte Artikel', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'stages', 'name' => '__vk Stufen', 'parent' => $model],
    ...array_map(static fn (string $stage): array => ['op' => 'create_record', 'ref' => $stage, 'node' => '@stages'], Stage::ALL),
    $line('label', '@item', '__vk Bezeichnung'), $line('count', '@item', '__vk Menge'),
    $line('number', '@sale', '__vk Nummer'), $line('platform', '@sale', '__vk Plattform'), $line('buyer', '@sale', '__vk Käufer'), $line('date', '@sale', '__vk Datum'),
    ['op' => 'add_field', 'ref' => 'items', 'node' => '@sale', 'target' => '@item', 'name' => '__vk Artikel', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'stage', 'node' => '@sale', 'target' => '@stages', 'name' => '__vk Stufe', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'material', 'node' => '@item', 'target' => $materialNode, 'name' => '__vk Material', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'lot', 'node' => '@item', 'target' => $lotNode, 'name' => '__vk Bestandsposten', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ...$item('i1'),
    ...$sale('s1', '__vk-1', 'i1'),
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

$page = static fn (string $stage): string => (string) (new StagePage($stage, new SalesService()))->render();
$back = static fn (string $html, string $do): bool => (bool) preg_match('/<form[^>]*>(?:(?!<\/form>).)*name="do" value="' . $do . '"(?:(?!<\/form>).)*name="stage" value="' . Stage::SOLD . '"/s', $html)
    || (bool) preg_match('/<form[^>]*>(?:(?!<\/form>).)*name="stage" value="' . Stage::SOLD . '"(?:(?!<\/form>).)*name="do" value="' . $do . '"/s', $html);
$bulk = static fn (string $html, string $action): bool => str_contains($html, 'value="' . $action . '"');

check('the sale can be staged and booked here', (new SalesService())->canStage() && (new SalesService())->canBook());

echo "\n== Verkauft, zugeordnet: «Zuordnung lösen» an Zeile und Leiste ==\n";
$html = $page(Stage::SOLD);
check('the row offers «Release assignment», posting the stage', $back($html, 'unassign_sale'));
check('the bar offers «Release assignment»', $bulk($html, SalesPage::BULK_UNASSIGN));
$all  = $page(StagePage::ALL);
check('«Alle» offers «Release assignment» in the bar too', $bulk($all, SalesPage::BULK_UNASSIGN) && str_contains($all, 'name="do" value="unassign_sale"'));

echo "\n== Verkauft, gebucht: «Buchung zurücknehmen» an Zeile und Leiste ==\n";
(new SalesService())->book($refs['s1']);
check('the sale is booked', array_filter((new SalesService())->sale($refs['s1'])->items, static fn ($i): bool => $i->isBooked()) !== []);
$html = $page(Stage::SOLD);
check('the row offers «Undo booking», posting the stage', $back($html, 'cancel'));
check('the bar offers «Undo booking»', $bulk($html, SalesPage::BULK_CANCEL));

// The bar of «Verkauft» posts with the stage page's nonce to the sales page's handler; the act comes back to «Verkauft».
add_filter('wp_redirect', static function (string $to): never { throw new RuntimeException('redirect:' . $to); });
$_POST = $_REQUEST = ['stage' => Stage::SOLD, 'selected' => [(string) $refs['s1']], '_wpnonce' => wp_create_nonce(StagePage::NONCE)];
try {
    (new SalesPage(new SalesService()))->handle(SalesPage::BULK_CANCEL);
    $to = '';
} catch (RuntimeException $e) {
    $to = $e->getMessage();
}
$_POST = $_REQUEST = [];
check('bulk «Undo booking» from «Verkauft» acts and comes back to «Verkauft»', str_contains($to, 'msg=cancelled') && str_contains($to, rawurlencode(StagePage::slug(Stage::SOLD))) || str_contains($to, StagePage::slug(Stage::SOLD)), $to);
check('the sale is unbooked again', array_filter((new SalesService())->sale($refs['s1'])->items, static fn ($i): bool => $i->isBooked()) === []);

echo "\n== eine spätere Stufe: weiter nur ihr eigener Rückweg ==\n";
(new SalesService())->moveStage([$refs['s1']], Stage::SOLD, Stage::PROVIDE);
$html = $page(Stage::PROVIDE);
check('«Bereitstellen» keeps «Back: Sold» and adds no sale way back', str_contains($html, 'value="back:' . $refs['s1'] . '"') && ! $bulk($html, SalesPage::BULK_CANCEL));

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
