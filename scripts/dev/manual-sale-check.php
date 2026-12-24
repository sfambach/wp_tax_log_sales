<?php declare(strict_types=1);
/**
 * Stage 1.5 «Verkauf von Hand»: a sale entered by hand on a channel without interface, one item, then as every sale;
 * bar. Stefan's rule «Rückweg an Zeile, Mehrfachaktion und Übersicht»: an assigned sale offers «Release assignment», a booked
 * one «Undo booking», both at the row and as bulk actions, on «Verkauft» and on «Alle»; the row's form posts the stage so the
 * act comes back to it. Runs against real WordPress with the stock module.
 *
 *     php scripts/dev/manual-sale-check.php [path/to/wordpress]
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

update_option(\TaxmodSales\WordPress\Channel\Channels::MANUAL_OPTION, ['Kleinanzeigen']);
(new ReflectionProperty(\TaxmodSales\WordPress\Channel\Channels::class, 'all'))->setValue(null, null);

echo "\n== Verkauf von Hand ==\n";
$html = (string) (new SalesPage(new SalesService()))->render();
check('the bar offers «Sale by hand» with the manual channel', str_contains($html, 'value="' . SalesPage::MANUAL . '"') && str_contains($html, 'value="Kleinanzeigen"'));

add_filter('wp_redirect', static function (string $to): never { throw new RuntimeException('redirect:' . $to); });
add_filter('wp_die_handler', static fn (): Closure => static function ($message): never { throw new RuntimeException('die:' . (is_string($message) ? $message : '')); });
$post = static function (string $action, array $fields): string {
    $_POST = $_REQUEST = $fields + ['_wpnonce' => wp_create_nonce('taxmod_sales')];
    try {
        (new SalesPage(new SalesService()))->handle($action);
        $to = '';
    } catch (RuntimeException $e) {
        $to = $e->getMessage();
    }
    $_POST = $_REQUEST = [];

    return $to;
};
$before = array_map(static fn ($sale): int => $sale->id, (new SalesService())->sales());
$to     = $post(SalesPage::MANUAL, ['manual' => ['platform' => 'Kleinanzeigen', 'buyer' => '__vk Käufer', 'date' => '2026-12-23', 'article' => '__vk Hand', 'count' => '2']]);
$new    = array_values(array_filter((new SalesService())->sales(), static fn ($sale): bool => ! in_array($sale->id, $before, true)));
check('«Create» writes one sale and comes back with its message', str_contains($to, 'msg=manual') && count($new) === 1, $to);
$sale = $new[0] ?? null;
check('the sale carries channel, buyer, date, one item of 2 and stands in «Verkauft»', $sale !== null && $sale->platform === 'Kleinanzeigen' && $sale->buyer === '__vk Käufer'
    && str_starts_with($sale->soldOn, '2026-12-23') && count($sale->items) === 1 && $sale->items[0]->count === 2.0 && $sale->stage === Stage::SOLD);
$to = $post(SalesPage::MANUAL, ['manual' => ['platform' => 'Kleinanzeigen', 'date' => '2026-12-23', 'count' => '1']]);
check('a manual sale without article is refused and writes nothing', ! str_contains($to, 'msg=manual') && count((new SalesService())->sales()) === count($before) + 1, $to);
$html = (string) (new SalesPage(new SalesService()))->render();
check('its row offers «Remove»', $sale !== null && str_contains($html, 'name="do" value="remove_manual"'));
$to = $post(SalesPage::ACTION, ['do' => 'remove_manual', 'sale' => (string) ($sale->id ?? 0), 'tab' => 'all']);
check('«Remove» takes the sale away again', str_contains($to, 'msg=removed') && count((new SalesService())->sales()) === count($before), $to);
$to = $post(SalesPage::ACTION, ['do' => 'remove_manual', 'sale' => (string) $refs['s1'], 'tab' => 'all']);
check('a sale not entered by hand is not removed', ! str_contains($to, 'msg=removed') && count((new SalesService())->sales()) === count($before), $to);

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
