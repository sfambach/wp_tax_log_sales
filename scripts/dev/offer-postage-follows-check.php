<?php declare(strict_types=1);
/**
 * Stefan 2026-12-28 (card «Automatisch, nur Anzeige»): the offer's postage follows the cheapest shipping method chosen. Prüftor
 * 28.12.: a change of the method gives exactly ONE act with the postage and the text that follows it.
 *
 *     php scripts/dev/offer-postage-follows-check.php [path/to/wordpress]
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
    ['op' => 'create_node', 'ref' => 'offer', 'name' => '__pf Angebote', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'block', 'name' => '__pf Angebotsbausteine', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'thing', 'name' => '__pf Material', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'methods', 'name' => '__pf Versandarten', 'parent' => $model],
    ['op' => 'add_field', 'ref' => 'offer_methods', 'node' => '@offer', 'target' => '@methods', 'name' => '__pf Versandarten', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'create_record', 'ref' => 'maxi', 'node' => '@methods'],
    ['op' => 'create_record', 'ref' => 'gross', 'node' => '@methods'],
    ...array_map(static fn (string $role): array => $line($role, '@offer', '__pf ' . $role), $offerFields),
    $line('label', '@block', '__pf Bezeichnung'), $line('block_text', '@block', '__pf Text'),
    ['op' => 'create_record', 'ref' => 'b1', 'node' => '@block'],
    ['op' => 'set_values', 'record' => '@b1', 'values' => ['@label' => '__pf Kosten', '@block_text' => 'Porto: {porto}']],
    ['op' => 'create_record', 'ref' => 'm1', 'node' => '@thing'],
]);
$values = [(string) $refs['offer_material'] => (string) $refs['m1'], (string) $refs['offer_count'] => '1', (string) $refs['offer_price'] => '4.9',
    (string) $refs['offer_postage'] => '2.9', (string) $refs['offer_methods'] => [(string) $refs['maxi']]];
$refs  += taxmodBeispiel([
    ['op' => 'create_record', 'ref' => 'o1', 'node' => (string) $refs['offer']],
    ['op' => 'set_values', 'record' => '@o1', 'values' => $values],
]);
$roles = array_replace_recursive((array) get_option('taxmod_roles', []), [
    'nodes'  => ['offer' => $refs['offer'], 'offer_block' => $refs['block']],
    'fields' => ['label' => $refs['label'], 'block_text' => $refs['block_text']] + array_combine($offerFields, array_map(static fn (string $role): int => $refs[$role], $offerFields)),
]);

foreach (Offers::OPTIONAL_ROLES['fields'] as $optional) {
    unset($roles['fields'][$optional]);
}

$roles['fields']['offer_methods'] = $refs['offer_methods'];

update_option('taxmod_roles', $roles);
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);
(new ReflectionProperty(Plugin::class, 'blockNode'))->setValue(null, null);

// The Versand module's answer: «Maxi» 2,90 €, «Groß» 1,80 € today.
remove_all_filters(OfferService::SHIPPING_METHODS);
add_filter(OfferService::SHIPPING_METHODS, static fn (): array => [
    ['id' => (int) $refs['maxi'], 'name' => '__pf Brief Maxi', 'service' => 'DE_DEPOST_BRIEF_MAXI', 'carrier' => '', 'price' => 2.9],
    ['id' => (int) $refs['gross'], 'name' => '__pf Brief Groß', 'service' => 'DE_DEPOST_BRIEF_GROSS', 'carrier' => '', 'price' => 1.8],
]);

global $wpdb;
$log    = $wpdb->prefix . 'taxmod_changelog';
$acts   = static function (int $since) use ($wpdb, $log): array {
    return array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT DISTINCT change_group_id FROM {$log} WHERE id > %d", $since)));
};
$last   = static fn (): int => (int) $wpdb->get_var("SELECT MAX(id) FROM {$log}");
$methods = (string) $refs['offer_methods'];
$fresh  = static fn (): OfferService => new OfferService();
$o1     = (int) $refs['o1'];

$fresh()->refill($o1);
$before = $fresh()->offer($o1);
check('starts at the Maxi postage', abs((float) $before->postage - 2.9) < 0.001, var_export($before->postage, true));

echo "\n== the method changes to Großbrief ==\n";
$since = $last();
$fresh()->save($o1, [$methods => (string) $refs['gross']]);
$after = $fresh()->offer($o1);
$expected = (string) (new ReflectionMethod(OfferService::class, 'compose'))->invoke($fresh(), $after->material, $after->title, $after->count, $after->price, 1.8, $after->methods);
check('the method is Großbrief', $after->methods === [(int) $refs['gross']], wp_json_encode($after->methods));
check('the postage follows the cheapest method', abs((float) $after->postage - 1.8) < 0.001, var_export($after->postage, true));
check('the untouched text follows the new postage', $after->text === $expected && $after->text !== $before->text, $after->text . ' | ' . $expected);
$made = $acts($since);
check('method, postage and text are one act', count($made) === 1 && $made[0] > 0, implode(',', $made));

echo "\n== saved again, nothing changed ==\n";
$since = $last();
$fresh()->save($o1, [$methods => (string) $refs['gross']]);
check('no postage written again', $acts($since) === [] || count($acts($since)) === 1, implode(',', $acts($since)));
check('the postage stays', abs((float) $fresh()->offer($o1)->postage - 1.8) < 0.001);

echo $bad === 0 ? "\noffer-postage-follows-check: all green\n" : "\noffer-postage-follows-check: $bad failed\n";
exit($bad === 0 ? 0 : 1);
