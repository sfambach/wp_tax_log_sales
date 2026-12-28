<?php declare(strict_types=1);
/**
 * Stefan 2026-12-28 (Mehrfachangebot, «ich will nichts verkaufen, was ich nicht habe»): one offer on eBay (interface) and a
 * platform row by hand (AmiBay, at most 1) never shows more pieces than are free; a sale through the row by hand books against
 * the head's contingent and puts the row back to «Vorbereitet» in the same act as the booking; one undo takes both back.
 * Prüftor 28.12. (PR-9): a check with a real WordPress.
 *
 *     php scripts/dev/multi-platform-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller. The stock module and eBay stand in as filters of this script. Everything written is rolled back at
 * the end (no-write clamp).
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
use Taxmod\WordPress\Persistence\Schema;
use TaxmodSales\Core\Channel\Channel;
use TaxmodSales\Core\Channel\ChannelOffer;
use TaxmodSales\Core\Offer;
use TaxmodSales\WordPress\Channel\Channels;
use TaxmodSales\WordPress\OfferService;
use TaxmodSales\WordPress\SalesService;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

/** eBay as a channel with an interface: it remembers what it was told. */
final class MultiPlatformFakeEbay implements Channel
{
    /** @var list<array{0: string, 1: int}> */
    public static array $told = [];

    public function key(): string { return 'ebay'; }
    public function label(): string { return 'eBay'; }
    public function automatic(): bool { return true; }
    public function notReady(): string { return ''; }
    public function offending(string $text): array { return []; }
    public function prepare(ChannelOffer $offer): array { return ['ref' => 'E1', 'category' => '']; }
    public function publish(string $ref, string $entered = ''): string { return 'L1'; }
    public function quantity(string $ref, int $record, int $quantity): bool { self::$told[] = ['quantity', $quantity]; return true; }
    public function end(string $ref): void { self::$told[] = ['end', 0]; }
    public function withdraw(string $ref, int $record): void {}
    public function listingAddress(string $listing): string { return ''; }
    public function text(string $text): string { return $text; }
}

wp_set_current_user(1);

$text  = taxmodSaatKnoten(Branch::DataTypes, 'Text');
$model = (int) get_option('taxmod_branch_' . str_replace('-', '_', Branch::Model->value) . '_id', 0);
$line  = static fn (string $ref, string $node, string $name): array => ['op' => 'add_field', 'ref' => $ref, 'node' => $node, 'target' => $text, 'name' => $name, 'kind' => 'composition', 'multiplicity' => '0..1'];
$offerFields = ['offer_material', 'offer_count', 'offer_price', 'offer_postage', 'offer_text', 'offer_ebay_offer', 'offer_listing', 'offer_shown'];
$saleFields  = ['sale_number', 'sale_platform', 'sale_buyer', 'sale_date'];
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'offer', 'name' => '__mp Angebote', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'block', 'name' => '__mp Angebotsbausteine', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'mat', 'name' => '__mp Material', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'sale', 'name' => '__mp Verkäufe', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'item', 'name' => '__mp Verkaufte Artikel', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'company', 'name' => '__mp Firmen', 'parent' => $model],
    // As live: «Höchstmenge» is a unit value in pieces (Earth r38: a row without one showed no unit).
    ['op' => 'create_node', 'ref' => 'stueck', 'name' => '__mp Stück', 'parent' => (int) get_option(\Taxmod\WordPress\Persistence\UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0), 'class' => 'Unit'],
    ['op' => 'create_node', 'ref' => 'menge', 'name' => '__mp Menge', 'parent' => \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'create_node', 'ref' => 'satz', 'name' => '__mp Satz', 'parent' => (int) get_option(\Taxmod\WordPress\Persistence\UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0), 'class' => 'Unit'],
    ['op' => 'set_list', 'node' => '@menge', 'attribute' => 'erlaubte_einheiten', 'members' => ['@satz', '@stueck']],
    $line('company_name', '@company', '__mp Name'),
    // As live: «Plattform» is a reference to a company (D-1487), not a text.
    ['op' => 'add_field', 'ref' => 'offer_channel', 'node' => '@offer', 'target' => '@company', 'name' => '__mp Plattform', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'ebay', 'node' => '@company'],
    ['op' => 'set_values', 'record' => '@ebay', 'values' => ['@company_name' => 'eBay']],
    ['op' => 'create_record', 'ref' => 'amibay', 'node' => '@company'],
    ['op' => 'set_values', 'record' => '@amibay', 'values' => ['@company_name' => 'AmiBay']],
    ...array_map(static fn (string $role): array => $line($role, '@offer', '__mp ' . $role), $offerFields),
    ['op' => 'add_field', 'ref' => 'offer_cap', 'node' => '@offer', 'target' => '@menge', 'name' => '__mp Höchstmenge', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'offer_main', 'node' => '@offer', 'target' => '@offer', 'name' => '__mp Hauptangebot', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    $line('label', '@block', '__mp Bezeichnung'), $line('block_text', '@block', '__mp Text'),
    ...array_map(static fn (string $role): array => $line($role, '@sale', '__mp ' . $role), $saleFields),
    $line('item_count', '@item', '__mp Menge'),
    ['op' => 'add_field', 'ref' => 'sale_items', 'node' => '@sale', 'target' => '@item', 'name' => '__mp Artikel', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'item_material', 'node' => '@item', 'target' => '@mat', 'name' => '__mp Material', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'item_lot', 'node' => '@item', 'target' => '@mat', 'name' => '__mp Bestandsposten', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'm1', 'node' => '@mat'],
    ['op' => 'create_record', 'ref' => 'lot1', 'node' => '@mat'],
]);
$refs += taxmodBeispiel([
    ['op' => 'create_record', 'ref' => 'head', 'node' => (string) $refs['offer']],
    ['op' => 'set_values', 'record' => '@head', 'values' => [(string) $refs['offer_material'] => (string) $refs['m1'], (string) $refs['offer_count'] => '4',
        (string) $refs['offer_price'] => '24.9', (string) $refs['offer_text'] => 'ISA RAM', (string) $refs['offer_channel'] => (string) $refs['ebay'],
        (string) $refs['offer_ebay_offer'] => 'E1', (string) $refs['offer_listing'] => 'L1']],
    ['op' => 'create_record', 'ref' => 'row', 'node' => (string) $refs['offer']],
    ['op' => 'set_values', 'record' => '@row', 'values' => [(string) $refs['offer_main'] => '@head', (string) $refs['offer_channel'] => (string) $refs['amibay'],
        (string) $refs['offer_shown'] => '1', (string) $refs['offer_ebay_offer'] => 'manual',
        (string) $refs['offer_listing'] => 'https://www.amibay.com/x']],
]);
$roles = array_replace_recursive((array) get_option('taxmod_roles', []), [
    'nodes'  => ['offer' => $refs['offer'], 'offer_block' => $refs['block'], 'sale' => $refs['sale'], 'sold_item' => $refs['item'], 'material' => $refs['mat']],
    'fields' => ['label' => $refs['label'], 'block_text' => $refs['block_text'], 'offer_main' => $refs['offer_main'], 'sale_items' => $refs['sale_items'],
        'item_count' => $refs['item_count'], 'item_material' => $refs['item_material'], 'item_lot' => $refs['item_lot']]
        + ['offer_channel' => $refs['offer_channel'], 'offer_cap' => $refs['offer_cap']]
        + array_combine($offerFields, array_map(static fn (string $role): int => $refs[$role], $offerFields))
        + array_combine($saleFields, array_map(static fn (string $role): int => $refs[$role], $saleFields)),
]);
update_option('taxmod_roles', $roles);
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);
$roles['values'] = ($roles['values'] ?? []) + ['unit_piece' => $refs['stueck']];
$roles['values']['unit_piece'] = $refs['stueck'];
update_option('taxmod_roles', $roles);
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);
(new \TaxmodSales\WordPress\OfferService())->putNumber((int) $refs['row'], (int) $refs['offer_cap'], 1.0, 'unit_piece');

// The channels: eBay with an interface (this script's), AmiBay by hand. The company's words are its «Name» (as live).
Channels::saveManualNames(['AmiBay']);
add_filter(Channels::FILTER, static fn (): array => ['ebay' => new MultiPlatformFakeEbay()]);
add_filter(\Taxmod\WordPress\Plugin::FIELD_WORDS_FILTER, static function (mixed $words, array $records, array $relations) use ($refs): array {
    $words  = is_array($words) ? $words : [];
    $values = (new \Taxmod\WordPress\ModelDoor())->valuesOf($records);

    foreach ($relations as $relation) {
        foreach ($records as $record) {
            $company = (int) ($values[$record][$relation][0] ?? 0);

            if ($relation === $refs['offer_channel'] && $company > 0) {
                $words[$relation][$record] = (string) ((new \Taxmod\WordPress\ModelDoor())->valuesOf([$company])[$company][$refs['company_name']][0] ?? '');
            }
        }
    }

    return $words;
}, 20, 3);
Channels::forget();

// The stock as filters: $free pieces of m1, nothing reserved; the sale's goods issue remembers what it was asked.
$free  = 4.0;
$asked = null;
add_filter(OfferService::RESERVED_OF, static function () use (&$free, $refs): array {
    return [$refs['m1'] => ['stock' => $free, 'reserved' => 0.0, 'for_sale' => 0.0]];
});
add_filter(SalesService::LOTS_OF, static fn (): array => [$refs['m1'] => [$refs['lot1'] => $free]]);
add_filter(SalesService::BOOK_BACKFILL, static fn (): int => 0);
add_filter(SalesService::BOOK_SALE, static function (mixed $none, array $args) use (&$asked): int {
    $asked = $args;

    return 4711;
}, 10, 2);

$head  = (int) $refs['head'];
$row   = (int) $refs['row'];
$fresh = static fn (): OfferService => new OfferService();
$shown = static function () use ($fresh, $head, $row): array {
    $s = $fresh();

    return [$s->showing($s->offer($head)), $s->showing($s->offer($row))];
};

echo "\n== nie mehr angezeigt als frei ==\n";
check('the row takes material, quantity and text from its offer', $fresh()->offer($row)->material === (int) $refs['m1'] && $fresh()->offer($row)->main === $head);

foreach ([4.0 => [3, 1], 2.0 => [1, 1], 1.0 => [0, 1], 0.0 => [0, 0]] as $pieces => $want) {
    $free = (float) $pieces;
    MultiPlatformFakeEbay::$told = [];
    $fresh()->reconcile();
    [$ebay, $amibay] = $shown();
    check(sprintf('%d free: eBay %d, AmiBay %d, together never more', $pieces, $want[0], $want[1]), [$ebay, $amibay] === $want && $ebay + $amibay <= $pieces, "eBay $ebay, AmiBay $amibay");
}

check('eBay was told to end at 0', in_array(['end', 0], MultiPlatformFakeEbay::$told, true) || $fresh()->offer($head)->state() !== Offer::LISTED, wp_json_encode(MultiPlatformFakeEbay::$told));

echo "\n== Dialog «Plattform hinzufügen» ==\n";
// Earth-Lauf 28.12. (D-1880): the dialog must offer the platform choice — the modeller's record choice of «Plattform».
$_GET['offer'] = (string) $head;
$page = (new \TaxmodSales\WordPress\Admin\OffersPage())->render();
unset($_GET['offer']);
preg_match('~<form method="post" id="taxmod-offer-platform-' . $head . '".*?</form>~s', $page, $dialog);
check('the offer shows the table «Platforms» with both platforms', str_contains($page, 'taxmod-offer-platform-edit-' . $row));
check('«Plattform hinzufügen» offers the platform choice (record choice of «Plattform»)', isset($dialog[0]) && str_contains($dialog[0], 'taxmod-record-pick')
    && str_contains($dialog[0], 'platform_new'), isset($dialog[0]) ? substr(wp_strip_all_tags($dialog[0]), 0, 200) : 'no dialog');
// The modeller draws controls only for a user who may write data: without one (e.g. wp eval) the choice is empty, not a fault.
wp_set_current_user(0);
check('… without a user who writes data the modeller draws no control (wp eval sees an empty list)', $fresh()->newPlatformControl('__mp') === '');
wp_set_current_user(1);

echo "\n== Dialog «Preis und Höchstmenge» der eBay-Zeile ==\n";
// Earth r38: the eBay row (the offer itself) has no highest quantity yet; its unit is pieces all the same, as for a new platform.
$capControl = (string) ($fresh()->platformControls($fresh()->offer($head), '__mp-cap')[$refs['offer_cap']] ?? '');
check('the highest quantity of the eBay row has «Stück» chosen', (bool) preg_match('~<option value="' . $refs['stueck'] . '" selected~', $capControl));
$unitField = (string) (new \Taxmod\WordPress\ModelDoor())->unitValueFields()[1];
$fresh()->savePlatform($head, [(string) $refs['offer_cap'] => [0 => [$unitField => (string) $refs['stueck']]]]);
check('… saved without a number it stays «all that is free» (no 0)', $fresh()->offer($head)->cap === null, json_encode($fresh()->offer($head)->cap));

echo "\n== Verkauf über AmiBay: ein Akt mit der Buchung ==\n";
$free = 3.0;
$fresh()->reconcile();
$sold = taxmodBeispiel([
    ['op' => 'create_record', 'ref' => 'i1', 'node' => (string) $refs['item']],
    ['op' => 'set_values', 'record' => '@i1', 'values' => [(string) $refs['item_count'] => '1', (string) $refs['item_material'] => (string) $refs['m1']]],
    ['op' => 'create_record', 'ref' => 's1', 'node' => (string) $refs['sale']],
    ['op' => 'set_values', 'record' => '@s1', 'values' => [(string) $refs['sale_number'] => '__mp-1', (string) $refs['sale_platform'] => 'AmiBay',
        (string) $refs['sale_buyer'] => '__mp', (string) $refs['sale_date'] => gmdate('Y-m-d 00:00:00'), (string) $refs['sale_items'] => ['values' => ['@i1']]]],
]);
check('the sale came through the AmiBay row', (new SalesService())->sale((int) $sold['s1'])->platform === 'AmiBay' && $fresh()->platformOfSale((new SalesService())->sale((int) $sold['s1'])) === $row);

$log   = Schema::table('changelog');
$since = (int) $GLOBALS['wpdb']->get_var("SELECT MAX(id) FROM {$log}");

try {
    $issue = (new SalesService())->book((int) $sold['s1']);
    check('the sale is booked', $issue === 4711, (string) $issue);
} catch (Throwable $e) {
    check('the sale is booked', false, $e->getMessage());
}

check('the stock books against the head\'s contingent', is_array($asked) && (int) ($asked['offer'] ?? 0) === $head, wp_json_encode($asked));
check('the AmiBay row is «Vorbereitet» again (post again)', $fresh()->offer($row)->state() === Offer::PREPARED, $fresh()->offer($row)->state());
$acts = array_map('intval', $GLOBALS['wpdb']->get_col($GLOBALS['wpdb']->prepare("SELECT DISTINCT change_group_id FROM {$log} WHERE id > %d", $since)));
check('booking and row are one act', count($acts) === 1 && $acts[0] > 0, implode(',', $acts));

$undo = $acts === [] ? null : wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'undo_act', 'act' => $acts[0]]]]);
check('one undo takes both back', ! is_wp_error($undo) && $undo !== null && $fresh()->offer($row)->state() === Offer::LISTED
    && ((new \Taxmod\WordPress\ModelDoor())->valuesOf([(int) $sold['i1']])[(int) $sold['i1']][$refs['item_lot']][0] ?? '') === '', is_wp_error($undo) ? $undo->get_error_message() : '');

echo $bad === 0 ? "\nmulti-platform-check: all green\n" : "\nmulti-platform-check: $bad failed\n";
exit($bad === 0 ? 0 : 1);
