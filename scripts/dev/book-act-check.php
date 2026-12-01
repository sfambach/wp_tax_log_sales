<?php declare(strict_types=1);
/**
 * Booking a sale is one act (S1, D-1419): recording, goods issue and the items' lots run in one `ModelDoor::inAct`, so a failed
 * model write takes the stock's bookings back with it and a second try cannot book the sale twice.
 *
 *     php scripts/dev/book-act-check.php [path/to/wordpress]
 *
 * The bulk «Material zuordnen» (2026-12-01) runs against sample sales it lays out itself: two ticked sales get their items in one
 * write and one act that one undo takes back; a sale with two different open articles is refused without a write; an item that
 * has a material keeps it.
 *
 * Needs the Taxonomy Modeller (0.2.126 or later, for ModelDoor::inAct) active. Checks the bracket with a stock-like write that the
 * failing model write must take back, with the counter-test outside the bracket; `book()` and `cancel()` themselves are checked by
 * reading them, since a real sale needs the stock module and the sales structure on the site.
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
// Everything written below — the sample sales of the bulk assign included — is rolled back at the end.
require $modeller . '/scripts/dev/lib/no-write.php';
require $modeller . '/scripts/dev/lib/beispiel.php';

use Taxmod\Core\Model\Branch;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\Schema;
use TaxmodSales\Core\SalesError;
use TaxmodSales\WordPress\SalesService;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

wp_set_current_user(1);
$mark = '__taxmod_sales_s1_check';
$issue = static fn (): bool => (bool) $GLOBALS['wpdb']->insert($GLOBALS['wpdb']->options, ['option_name' => $mark, 'option_value' => 'issue', 'autoload' => 'no']);
$booked = static fn (): bool => $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT COUNT(*) FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s", $mark)) === '1';
$clear = static fn () => $GLOBALS['wpdb']->delete($GLOBALS['wpdb']->options, ['option_name' => $mark]);
$clear();

echo "\n== ein gescheitertes Schreiben nimmt den Abgang zurück ==\n";
check('the modeller brings ModelDoor::inAct', method_exists(ModelDoor::class, 'inAct'));

try {
    ModelDoor::inAct(static function () use ($issue): void {
        $issue();
        throw new RuntimeException('model write fails');
    });
    check('the failure comes through', false);
} catch (RuntimeException) {
    check('the failure comes through', true);
}

check('inside the act: no goods issue left behind', ! $booked());

echo "\n== Gegenprobe ==\n";
$issue();
check('outside the act the same write stays (what S1 found)', $booked());
$clear();

echo "\n== book() und cancel() buchen in einem Akt ==\n";
$source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/SalesService.php');

foreach (['book' => ['BOOK_BACKFILL', 'BOOK_SALE'], 'cancel' => ['CANCEL_SALE']] as $method => $filters) {
    preg_match('/function ' . $method . '\(.*?\n    }\n/s', $source, $body);
    $body = $body[0] ?? '';
    $act  = strpos($body, 'ModelDoor::inAct(');
    $ok   = $act !== false && str_contains(substr($body, $act), '$this->model->write(');

    foreach ($filters as $filter) {
        $at = strrpos($body, '$this->stock(self::' . $filter);
        $ok = $ok && $at !== false && $at > $act;
    }

    check($method . '(): stock bookings and model write inside ModelDoor::inAct', $ok);
}

echo "\n== Sammelaktion «Material zuordnen»: ein Schreibvorgang, ein Akt ==\n";
$text = taxmodSaatKnoten(Branch::DataTypes, 'Text');
$model = (int) get_option('taxmod_branch_' . str_replace('-', '_', Branch::Model->value) . '_id', 0);
$line = static fn (string $ref, string $node, string $name): array => ['op' => 'add_field', 'ref' => $ref, 'node' => $node, 'target' => $text, 'name' => $name, 'kind' => 'composition', 'multiplicity' => '0..1'];
$sale = static fn (string $ref, string $number, array $items): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@sale'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@number' => $number, '@platform' => 'eBay', '@buyer' => '__ba', '@date' => '2026-12-01 00:00:00',
        '@items' => ['values' => array_map(static fn (string $item): string => '@' . $item, $items)]]],
];
$item = static fn (string $ref, string $label, string $material = ''): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@item'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@label' => $label, '@count' => '1'] + ($material === '' ? [] : ['@material' => $material])],
];
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'sale', 'name' => '__ba Verkäufe', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'item', 'name' => '__ba Verkaufte Artikel', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'mat', 'name' => '__ba Material', 'parent' => $model],
    $line('label', '@item', '__ba Bezeichnung'), $line('count', '@item', '__ba Menge'),
    $line('number', '@sale', '__ba Nummer'), $line('platform', '@sale', '__ba Plattform'), $line('buyer', '@sale', '__ba Käufer'), $line('date', '@sale', '__ba Datum'),
    ['op' => 'add_field', 'ref' => 'items', 'node' => '@sale', 'target' => '@item', 'name' => '__ba Artikel', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'material', 'node' => '@item', 'target' => '@mat', 'name' => '__ba Material', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'lot', 'node' => '@item', 'target' => '@mat', 'name' => '__ba Bestandsposten', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'm1', 'node' => '@mat'],
    ['op' => 'create_record', 'ref' => 'm2', 'node' => '@mat'],
    ...$item('i1', '8-Bit Isa Reiser Karte'), ...$item('i2', '8-Bit Isa Reiser Karte …'),
    ...$item('i3', 'Joystick Tester', '@m2'), ...$item('i4', '8-Bit Isa Reiser Karte'), ...$item('i5', '16-Bit Isa Reiser Karte'),
    ...$sale('s1', '__ba-1', ['i1']), ...$sale('s2', '__ba-2', ['i2', 'i3']), ...$sale('s3', '__ba-3', ['i4', 'i5']),
]);

// The sample's ids as this site's roles for the run (rolled back with everything else).
update_option('taxmod_roles', array_replace_recursive((array) get_option('taxmod_roles', []), [
    'nodes'  => ['sale' => $refs['sale'], 'sold_item' => $refs['item'], 'material' => $refs['mat']],
    'fields' => ['label' => $refs['label'], 'sale_number' => $refs['number'], 'sale_platform' => $refs['platform'], 'sale_buyer' => $refs['buyer'],
        'sale_date' => $refs['date'], 'sale_items' => $refs['items'], 'item_count' => $refs['count'], 'item_material' => $refs['material'], 'item_lot' => $refs['lot']],
]));
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);

$materialOf = static function (int $record) use ($refs): string {
    $values = (new ModelDoor())->valuesOf([$record]);

    return (string) ($values[$record][$refs['material']][0] ?? '');
};
$acts = static fn (int $after): array => array_map('intval', $GLOBALS['wpdb']->get_col($GLOBALS['wpdb']->prepare(
    'SELECT DISTINCT change_group_id FROM ' . Schema::table('changelog') . ' WHERE id > %d', $after)));
$last = static fn (): int => (int) $GLOBALS['wpdb']->get_var('SELECT MAX(id) FROM ' . Schema::table('changelog'));

$before = $last();
$n = 0;

try {
    $n = (new SalesService())->assignToSales([$refs['s1'], $refs['s2']], [$refs['material'] => (string) $refs['m1']]);
} catch (Throwable $e) {
    check('two ticked sales are assigned', false, $e->getMessage());
}

$written = $acts($before);
check('two ticked sales: both items without material get it', $n === 2 && $materialOf($refs['i1']) === (string) $refs['m1'] && $materialOf($refs['i2']) === (string) $refs['m1'], "n=$n");
check('an item that has a material keeps it', $materialOf($refs['i3']) === (string) $refs['m2']);
check('one act for the whole step', count($written) === 1, implode(',', $written));

$undo = $written === [] ? null : wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'undo_act', 'act' => $written[0]]]]);
check('one undo takes both back', ! is_wp_error($undo) && $undo !== null && $materialOf($refs['i1']) === '' && $materialOf($refs['i2']) === ''
    && $materialOf($refs['i3']) === (string) $refs['m2'], is_wp_error($undo) ? $undo->get_error_message() : '');

$before = $last();

try {
    (new SalesService())->assignToSales([$refs['s3']], [$refs['material'] => (string) $refs['m1']]);
    check('a sale with two different open articles is refused', false);
} catch (SalesError $e) {
    check('a sale with two different open articles is refused', $e->reason === 'several_articles', $e->reason);
}

check('… and nothing is written', $acts($before) === [] && $materialOf($refs['i4']) === '' && $materialOf($refs['i5']) === '');

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
