<?php declare(strict_types=1);
/**
 * E28 (Stefan 2026-12-18), Stefan 2026-12-28: the stock leaves at «Übergeben», the step from «Packen» to «Unterwegs». It books every
 * sale not booked yet and tells the channel modules (taxmod_sales_handed_over); the way back from «Unterwegs» to «Packen» cancels the
 * booking — stage and stock in one act. The sample sales are stored as «Etikett», as before 28.12.: they stand in «Packen». Runs against real WordPress with the stock module:
 * two sample sales (CD-7: a bulk handover moves many) take one piece each of a material that has stock.
 *
 *     php scripts/dev/handover-book-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller, the stock module with its structure and at least two pieces in stock (seed-stock.php). Everything
 * written is rolled back at the end.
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
use TaxmodSales\Core\SalesError;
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

$stock->bookCorrection([['thing' => $material, 'place' => $place, 'quantity' => '2']], '__hb stock for the handover check', '2026-12-18');

$materialNode = $door->targetOf($structure->field('lot_thing'));
$lotNode      = $door->targetOf($structure->field('line_lot'));

$text  = taxmodSaatKnoten(Branch::DataTypes, 'Text');
$model = (int) get_option('taxmod_branch_' . str_replace('-', '_', Branch::Model->value) . '_id', 0);
$line  = static fn (string $ref, string $node, string $name): array => ['op' => 'add_field', 'ref' => $ref, 'node' => $node, 'target' => $text, 'name' => $name, 'kind' => 'composition', 'multiplicity' => '0..1'];
$item  = static fn (string $ref): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@item'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@label' => '__hb item', '@count' => '1', '@material' => (string) $material]],
];
$sale  = static fn (string $ref, string $number, string $item): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@sale'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@number' => $number, '@platform' => 'Shop', '@buyer' => '__hb', '@date' => '2026-12-18 00:00:00',
        '@items' => ['values' => ['@' . $item]], '@stage' => '@' . Stage::LABEL]],
];
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'sale', 'name' => '__hb Verkäufe', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'item', 'name' => '__hb Verkaufte Artikel', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'stages', 'name' => '__hb Stufen', 'parent' => $model],
    ...array_map(static fn (string $stage): array => ['op' => 'create_record', 'ref' => $stage, 'node' => '@stages'], Stage::ALL),
    $line('label', '@item', '__hb Bezeichnung'), $line('count', '@item', '__hb Menge'),
    $line('number', '@sale', '__hb Nummer'), $line('platform', '@sale', '__hb Plattform'), $line('buyer', '@sale', '__hb Käufer'), $line('date', '@sale', '__hb Datum'),
    ['op' => 'add_field', 'ref' => 'items', 'node' => '@sale', 'target' => '@item', 'name' => '__hb Artikel', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'stage', 'node' => '@sale', 'target' => '@stages', 'name' => '__hb Stufe', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'material', 'node' => '@item', 'target' => $materialNode, 'name' => '__hb Material', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'lot', 'node' => '@item', 'target' => $lotNode, 'name' => '__hb Bestandsposten', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ...$item('i1'), ...$item('i2'),
    ...$sale('s1', '__hb-1', 'i1'), ...$sale('s2', '__hb-2', 'i2'),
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

$pieces = static fn (): float => (new StockService())->ledger()->stockOf($material);
$stages = static fn (): array => array_map(static fn ($s): string => $s->stage, array_values(array_filter((new SalesService())->sales(),
    static fn ($s): bool => in_array($s->id, [$refs['s1'], $refs['s2']], true))));
$booked = static fn (): int => count(array_filter((new SalesService())->sales(), static fn ($s): bool => in_array($s->id, [$refs['s1'], $refs['s2']], true)
    && array_filter($s->items, static fn ($i): bool => $i->isBooked()) !== []));
$last   = static fn (): int => (int) $GLOBALS['wpdb']->get_var('SELECT MAX(id) FROM ' . Schema::table('changelog'));
$acts   = static fn (int $after): array => array_map('intval', $GLOBALS['wpdb']->get_col($GLOBALS['wpdb']->prepare(
    'SELECT DISTINCT change_group_id FROM ' . Schema::table('changelog') . ' WHERE id > %d', $after)));

check('two pieces in stock', abs($pieces() - 2.0) < 1e-9, (string) $pieces());
check('the sales can be staged and booked here', (new SalesService())->canStage() && (new SalesService())->canBook());
check('two sample sales stored as «Etikett» stand in «Packen», not booked', $stages() === [Stage::LABEL, Stage::LABEL] && $booked() === 0, implode(',', $stages()));

echo "\n== ohne Buchungsrecht wird nichts gebucht ==\n";
$before  = $pieces();
$deny    = static fn (array $all): array => [\TaxmodStock\WordPress\Admin\StockRights::BOOK => false, \TaxmodStock\WordPress\Admin\StockRights::SELL => false,
    \TaxmodStock\WordPress\Admin\StockRights::SHIP => false] + $all;
add_filter('user_has_cap', $deny, PHP_INT_MAX);

try {
    (new SalesService())->moveStage([$refs['s1'], $refs['s2']], Stage::PACK, Stage::TRANSIT);
    check('the handover is refused', false);
} catch (SalesError $e) {
    check('the handover is refused', true);
}

remove_filter('user_has_cap', $deny, PHP_INT_MAX);
check('… nothing booked, the stock unchanged, both still in «Etikett»', $booked() === 0 && $pieces() === $before && $stages() === [Stage::LABEL, Stage::LABEL],
    "booked={$booked()} stock={$pieces()}/$before");

echo "\n== «Übergeben» (Packen → Unterwegs) bucht, ein Akt für beide ==\n";
$mark  = $last();
$told  = [];
$tell  = static function (array $ids) use (&$told): void {
    $told = $ids;
};
add_action(SalesService::HANDED_OVER, $tell);
$moved = (new SalesService())->moveStage([$refs['s1'], $refs['s2']], Stage::PACK, Stage::TRANSIT);
remove_action(SalesService::HANDED_OVER, $tell);
check('both sales move on to «Unterwegs»', $moved === 2 && $stages() === [Stage::TRANSIT, Stage::TRANSIT], implode(',', $stages()));
sort($told);
check('the channel modules hear of both', $told === [(int) min($refs['s1'], $refs['s2']), (int) max($refs['s1'], $refs['s2'])], implode(',', $told));
check('both are booked', $booked() === 2);
check('the stock drops by two pieces', abs($pieces() - ($before - 2.0)) < 1e-9, "{$pieces()} vs " . ($before - 2.0));
$written = $acts($mark);
check('stage and bookings are one act', count($written) === 1, implode(',', $written));

echo "\n== Rückweg storniert, ein Akt ==\n";
$mark  = $last();
$moved = (new SalesService())->moveStage([$refs['s1'], $refs['s2']], Stage::TRANSIT, Stage::PACK);
check('both sales go back to «Packen»', $moved === 2 && $stages() === [Stage::PACK, Stage::PACK], implode(',', $stages()));
check('no item is booked any more', $booked() === 0);
check('the stock is back', abs($pieces() - $before) < 1e-9, "{$pieces()} vs $before");
$written = $acts($mark);
check('stage and Storno are one act', count($written) === 1, implode(',', $written));

echo "\n== ein gebuchter Verkauf wird nicht zweimal gebucht ==\n";
(new SalesService())->moveStage([$refs['s1'], $refs['s2']], Stage::PACK, Stage::TRANSIT);
(new SalesService())->moveStage([$refs['s1'], $refs['s2']], Stage::TRANSIT, Stage::DELIVERED);
check('on to «Zugestellt» books nothing more', abs($pieces() - ($before - 2.0)) < 1e-9 && $booked() === 2, "{$pieces()}");

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
