<?php declare(strict_types=1);
/**
 * Stefan 2026-12-28 (offer 147582, price 4,90 → 4,00): a text untouched by hand follows a new price; a text changed by hand
 * stays. Prüftor 28.12.: the new price and the text that follows it are ONE act, so one «Rückgängig» takes both back.
 *
 *     php scripts/dev/offer-text-follows-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller. Everything written is rolled back at the end (no-write clamp).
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
use TaxmodSales\Core\Offers;
use TaxmodSales\WordPress\OfferService;
use TaxmodSales\WordPress\Plugin;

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
$offerFields = ['offer_material', 'offer_count', 'offer_price', 'offer_postage', 'offer_text', 'offer_ebay_offer', 'offer_listing'];
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'offer', 'name' => '__tf Angebote', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'block', 'name' => '__tf Angebotsbausteine', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'thing', 'name' => '__tf Material', 'parent' => $model],
    ...array_map(static fn (string $role): array => $line($role, '@offer', '__tf ' . $role), $offerFields),
    $line('label', '@block', '__tf Bezeichnung'), $line('block_text', '@block', '__tf Text'),
    ['op' => 'create_record', 'ref' => 'b1', 'node' => '@block'],
    ['op' => 'set_values', 'record' => '@b1', 'values' => ['@label' => '__tf Kosten', '@block_text' => 'Preis: {preis}']],
    ['op' => 'create_record', 'ref' => 'm1', 'node' => '@thing'],
]);
$values = [(string) $refs['offer_material'] => (string) $refs['m1'], (string) $refs['offer_count'] => '1', (string) $refs['offer_price'] => '4.9'];
$refs  += taxmodBeispiel([
    ['op' => 'create_record', 'ref' => 'o1', 'node' => (string) $refs['offer']],
    ['op' => 'set_values', 'record' => '@o1', 'values' => $values],
    ['op' => 'create_record', 'ref' => 'o2', 'node' => (string) $refs['offer']],
    ['op' => 'set_values', 'record' => '@o2', 'values' => $values],
]);
$roles = array_replace_recursive((array) get_option('taxmod_roles', []), [
    'nodes'  => ['offer' => $refs['offer'], 'offer_block' => $refs['block']],
    'fields' => ['label' => $refs['label'], 'block_text' => $refs['block_text']] + array_combine($offerFields, array_map(static fn (string $role): int => $refs[$role], $offerFields)),
]);

foreach (Offers::OPTIONAL_ROLES['fields'] as $optional) {
    unset($roles['fields'][$optional]);
}

update_option('taxmod_roles', $roles);
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);
(new ReflectionProperty(Plugin::class, 'blockNode'))->setValue(null, null);

global $wpdb;
$log    = $wpdb->prefix . 'taxmod_changelog';
$acts   = static function (int $since) use ($wpdb, $log): array {
    return array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT DISTINCT change_group_id FROM {$log} WHERE id > %d", $since)));
};
$last   = static fn (): int => (int) $wpdb->get_var("SELECT MAX(id) FROM {$log}");
$price  = (string) $refs['offer_price'];
$field  = (string) $refs['offer_text'];
$fresh  = static fn (): OfferService => new OfferService();
$o1     = (int) $refs['o1'];
$o2     = (int) $refs['o2'];

$fresh()->refill($o1);
$fresh()->refill($o2);
$before   = $fresh()->offer($o1)->text;
// What the blocks give for the offer at 4,00 — in the site's own money format, whatever the language.
$composed = static function (int $id, float $at) use ($fresh): string {
    $service = $fresh();
    $offer   = $service->offer($id);

    return (string) (new ReflectionMethod(OfferService::class, 'compose'))->invoke($service, $offer->material, $offer->title, $offer->count, $at, $offer->postage, $offer->methods);
};
$expected = $composed($o1, 4.0);
check('the blocks name the price', $before !== '' && $before !== $expected, $before . ' | ' . $expected);

echo "\n== untouched text ==\n";
$since = $last();
$fresh()->save($o1, [$price => '4']);
$after = $fresh()->offer($o1);
check('the price is new', abs((float) $after->price - 4.0) < 0.001, var_export($after->price, true));
check('the text follows the new price', $after->text === $expected, $after->text . ' | ' . $expected);
$made = $acts($since);
check('price and text are one act', count($made) === 1 && $made[0] > 0, implode(',', $made));

echo "\n== text changed by hand ==\n";
// The sample field is one-line text (live it is multi-line), so the own words go on the same line.
$mine = $fresh()->offer($o2)->text . " Mein eigener Satz.";
$fresh()->save($o2, [$field => $mine]);
$since = $last();
$fresh()->save($o2, [$price => '4', $field => $mine]);
$kept = $fresh()->offer($o2);
check('the price is new', abs((float) $kept->price - 4.0) < 0.001, var_export($kept->price, true));
check('the own text stays', trim(str_replace("\r\n", "\n", $kept->text)) === trim($mine), $kept->text);
check('one act', count($acts($since)) === 1, implode(',', $acts($since)));

echo $bad === 0 ? "\noffer-text-follows-check: all green\n" : "\noffer-text-follows-check: $bad failed\n";
exit($bad === 0 ? 0 : 1);
