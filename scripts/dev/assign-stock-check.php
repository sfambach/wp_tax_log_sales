<?php declare(strict_types=1);
/**
 * Stefan 2026-12-20 «der manuell angelegte Bestand wird storniert und der reelle Bestand wird zugewiesen … kapseln»: a sold item
 * booked from a recording («Nacherfassung», D-1260) gets real stock by SalesService::assignStock — the recording goes back, the
 * pieces leave the real lot and the item names that lot, in one act. A wrong lot is refused and nothing changes.
 *
 *     php scripts/dev/assign-stock-check.php [path/to/wordpress]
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
require_once ABSPATH . 'wp-admin/includes/template.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require $modeller . '/scripts/dev/lib/no-write.php';
require $modeller . '/scripts/dev/lib/beispiel.php';

use Taxmod\Core\Model\Branch;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\Schema;
use TaxmodSales\Core\Stage;
use TaxmodSales\WordPress\SalesService;
use TaxmodStock\Core\InventoryRow;
use TaxmodStock\WordPress\Plugin as Stock;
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

// A material of its own, without stock (rolled back with the rest).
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
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@label' => '__as item', '@count' => '1', '@material' => (string) $material]],
];
$sale  = static fn (string $ref, string $number, string $item, string $day): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@sale'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@number' => $number, '@platform' => 'Shop', '@buyer' => '__as', '@date' => $day . ' 00:00:00',
        '@items' => ['values' => ['@' . $item]], '@stage' => '@' . Stage::LABEL]],
];
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'sale', 'name' => '__as Verkäufe', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'item', 'name' => '__as Verkaufte Artikel', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'stages', 'name' => '__as Stufen', 'parent' => $model],
    ...array_map(static fn (string $stage): array => ['op' => 'create_record', 'ref' => $stage, 'node' => '@stages'], Stage::ALL),
    $line('label', '@item', '__as Bezeichnung'), $line('count', '@item', '__as Menge'),
    $line('number', '@sale', '__as Nummer'), $line('platform', '@sale', '__as Plattform'), $line('buyer', '@sale', '__as Käufer'), $line('date', '@sale', '__as Datum'),
    ['op' => 'add_field', 'ref' => 'items', 'node' => '@sale', 'target' => '@item', 'name' => '__as Artikel', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'stage', 'node' => '@sale', 'target' => '@stages', 'name' => '__as Stufe', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'material', 'node' => '@item', 'target' => $materialNode, 'name' => '__as Material', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'lot', 'node' => '@item', 'target' => $lotNode, 'name' => '__as Bestandsposten', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ...$item('i1'),
    ...$sale('s1', '__as-alt', 'i1', '2026-11-01'),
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

$last   = static fn (): int => (int) $GLOBALS['wpdb']->get_var('SELECT MAX(id) FROM ' . Schema::table('changelog'));
$sales  = static fn (): SalesService => new SalesService();
$itemOf = static function (int $sale) use ($sales) { return $sales()->sale($sale)->items[0]; };

check('stock can be assigned here', $sales()->canAssignStock());

echo "\n== Verkauf mit Nacherfassung ==\n";
update_option(StockService::LOCATIONS, ['unreferenced' => $place] + (array) get_option(StockService::LOCATIONS, []));
// The booking of an old sale as the sales module does it: the stock records the lot and books it out for the sale.
$recorded = apply_filters(Stock::BOOK_BACKFILL, null, ['material' => $material, 'quantity' => '1', 'date' => '2026-11-01', 'reference' => $refs['s1'], 'place' => $place, 'title' => '__as sale']);
check('the sale is booked with a recording', is_int($recorded) && $recorded > 0, is_wp_error($recorded) ? $recorded->get_error_message() : '');
$door->write([['op' => 'set_values', 'record' => (string) $refs['i1'], 'values' => [(string) $refs['lot'] => (string) $recorded]]]);
$rows = $sales()->recordedItems();
check('the cleanup lists the item, without stock yet', count($rows) === 1 && $rows[0]['item']->id === $refs['i1'] && $rows[0]['lots'] === [], json_encode($rows));

echo "\n== Bestand kommt (Inventur) ==\n";
// The sales module hooks in whatever request books in; a logistics page removes every admin notice (stock design 7.3).
check('the sales module listens to booking in', has_action('taxmod_stock_booked_in', [\TaxmodSales\WordPress\Admin\RecordedPage::class, 'rememberBookedIn']) !== false);
Stock::booking(static fn () => (new StockService())->bookInventory([new InventoryRow($material, null, '__as', '1', null, '')], gmdate('Y-m-d'), 'Inventur'));
$rows = $sales()->recordedItems();
$real = (int) array_key_first($rows[0]['lots'] ?? []);
check('the cleanup offers the real lot', $real > 0 && $real !== $recorded, json_encode($rows));
// e2e 20.12.: the question never showed — the logistics pages strip admin_notices. Drawn as such a page draws its head.
$page = static function (): string {
    remove_all_actions('admin_notices');
    remove_all_actions('all_admin_notices');
    ob_start();
    do_action('in_admin_header');

    return (string) ob_get_clean();
};
$notice = $page();
check('booking in asks on the next logistics page, with the form for the item', str_contains($notice, 'name="item" value="' . $refs['i1'] . '"') && str_contains($notice, 'value="' . $real . '"'), $notice === '' ? 'no notice' : '');
// e2e 20.12.: a logistics page's script puts in place only the .wrap and parts with an id and data-taxmod-morph.
check('… drawn in a part the page script puts in place (id + data-taxmod-morph)', (bool) preg_match('/<div id="taxmod-sales-booked-in" data-taxmod-morph>.*name="item" value="' . $refs['i1'] . '"/s', $notice));
$again = $page();
check('… and asks only once', ! str_contains($again, 'name="item" value="' . $refs['i1'] . '"'));
check('… its place stays on the page, empty, for the next answer', str_contains($again, '<div id="taxmod-sales-booked-in" data-taxmod-morph></div>'));

echo "\n== Design-Nachtcheck 21.12.: Bausteine statt Handarbeit ==\n";
$form = \TaxmodSales\WordPress\Admin\RecordedPage::assignForm($itemOf($refs['s1']), [$real => 1.0, $real + 1000 => 2.0]);
check('the lot choice is the modeller\'s select (SelectMarkup)', str_contains($form, 'class="taxmod-choice') && str_contains($form, 'name="lot"'), $form);
check('… the oldest lot is chosen', (bool) preg_match('/<option value="' . $real . '" selected>/', $form), $form);
$list = (new \TaxmodSales\WordPress\Admin\RecordedPage())->render();
$bulk = preg_match('/<form[^>]*>(?:(?!<\/form>).)*value="' . \TaxmodSales\WordPress\Admin\RecordedPage::BULK . '"(?:(?!<\/form>).)*<\/form>/s', $list, $hit) ? $hit[0] : '';
check('the bulk button stands in the list', $bulk !== '');
check('… and is not blue (D-1683)', $bulk !== '' && ! str_contains($bulk, 'button-primary'), $bulk);
\TaxmodSales\WordPress\Admin\RecordedPage::rememberBookedIn([$material]);
$down = static fn (): \WP_Error => new \WP_Error('down', '__as stock down');
add_filter(SalesService::RECORDED_LOTS, $down, 999);
$failed = (new \TaxmodSales\WordPress\Admin\RecordedPage())->bookedInNotice();
remove_filter(SalesService::RECORDED_LOTS, $down, 999);
check('a stock error in the booked-in question shows, with its reason (not silent)', str_contains($failed, 'notice-error') && str_contains($failed, '__as stock down'), $failed === '' ? 'empty' : $failed);

echo "\n== falscher Posten: abgelehnt, nichts geändert ==\n";
$mark = $last();
try {
    $sales()->assignStock($refs['i1'], (int) $recorded);
    check('the recorded lot itself is refused', false);
} catch (\TaxmodSales\Core\SalesError $e) {
    check('the recorded lot itself is refused', true);
}
check('… nothing written, the item keeps its recording', $last() === $mark && $itemOf($refs['s1'])->lot === $recorded);

echo "\n== Bestand zuweisen ==\n";
$issue = $sales()->assignStock($refs['i1'], $real);
check('assignStock answers the new goods out', $issue > 0);
check('the item names the real lot', $itemOf($refs['s1'])->lot === $real, (string) $itemOf($refs['s1'])->lot);
check('the stock of the material is 0', (new StockService())->ledger()->stockOf($material) < 1e-9, (string) (new StockService())->ledger()->stockOf($material));
check('no recording left in the cleanup', $sales()->recordedItems() === []);
check('… all in one act', (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(DISTINCT change_group_id) FROM ' . Schema::table('changelog') . ' WHERE id > ' . $mark) === 1);

echo "\n== Meldung nach dem Zuweisen aus dem Hinweis ==\n";
// e2e 20.12.: assigned from the question on a stock page, the stock page knew no «stock_assigned» — the sales' place says it.
update_user_meta(get_current_user_id(), 'taxmod_sales_stock_assigned', 1);
// Stefan 22.12. (G29): a success message is no inline bar; the message field beside the heading takes it.
check('the page it returns to says the stock is assigned, in the sales\' place', (bool) preg_match('/<div id="taxmod-sales-booked-in" data-taxmod-morph><div class="notice notice-success">/', $page()));
check('… once', ! str_contains($page(), 'notice-success'));

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
