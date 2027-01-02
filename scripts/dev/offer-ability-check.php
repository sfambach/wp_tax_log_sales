<?php declare(strict_types=1);
/**
 * 01.01.2027: the connector ability taxmod-sales/offer-channel — registered; do=check answers the offer's shape and writes
 * nothing; prepare and publish are refused without the configure right. No call to eBay.
 * 02.01.2027 (Stefan: «bei der ESP 8266 R232 hast du 2,90 als Versand wieder reingenommen»): do=create with methods and
 * do=refill leave a text that names the methods' postage, never the default 2,90 €.
 *
 *     php scripts/dev/offer-ability-check.php [path/to/wordpress]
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

// Earth 29.12. (20261229-222053-s3): a copy without the option of the branch data-types has no «Text» by name there — the check finds the
// type by what it is, not where it hangs.
$text  = (int) ((new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->byImplementations([\Taxmod\Core\Model\Type\TextType::class])[\Taxmod\Core\Model\Type\TextType::class] ?? null)?->id;

if ($text === 0) {
    fwrite(STDERR, "No text data type in this installation.\n");
    exit(2);
}
$model = (int) get_option('taxmod_branch_' . str_replace('-', '_', Branch::Model->value) . '_id', 0);
$line  = static fn (string $ref, string $node, string $name): array => ['op' => 'add_field', 'ref' => $ref, 'node' => $node, 'target' => $text, 'name' => $name, 'kind' => 'composition', 'multiplicity' => '0..1'];
$offerFields = ['offer_material', 'offer_count', 'offer_price', 'offer_postage', 'offer_text', 'offer_ebay_offer', 'offer_listing'];
$refs = taxmodBeispiel([
    // 02.01.2027: «Bezeichnung» on a common parent, inherited — do=create names the offer after its material.
    ['op' => 'create_node', 'ref' => 'sales', 'name' => '__up Verkauf', 'parent' => $model],
    $line('label', '@sales', '__up Bezeichnung'),
    ['op' => 'create_node', 'ref' => 'offer', 'name' => '__up Angebote', 'parent' => '@sales'],
    ['op' => 'create_node', 'ref' => 'block', 'name' => '__up Angebotsbausteine', 'parent' => '@sales'],
    ['op' => 'create_node', 'ref' => 'thing', 'name' => '__up Material', 'parent' => '@sales'],
    ['op' => 'create_node', 'ref' => 'methods', 'name' => '__up Versandarten', 'parent' => $model],
    ['op' => 'add_field', 'ref' => 'offer_methods', 'node' => '@offer', 'target' => '@methods', 'name' => '__up Versandarten', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'create_record', 'ref' => 'maxi', 'node' => '@methods'],
    ['op' => 'create_record', 'ref' => 'gross', 'node' => '@methods'],
    ['op' => 'create_record', 'ref' => 'free', 'node' => '@methods'],
    ...array_map(static fn (string $role): array => $line($role, '@offer', '__up ' . $role), $offerFields),
    $line('block_text', '@block', '__up Text'),
    ['op' => 'create_record', 'ref' => 'b1', 'node' => '@block'],
    ['op' => 'set_values', 'record' => '@b1', 'values' => ['@label' => '__up Kosten', '@block_text' => 'Porto: {porto}']],
    ['op' => 'create_record', 'ref' => 'm1', 'node' => '@thing'],
    ['op' => 'set_values', 'record' => '@m1', 'values' => ['@label' => '__up Platine']],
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

// The Versand module's answer: «Maxi» 2,90 €, «Groß» without a price, «Abholung» 0 € entered.
remove_all_filters(OfferService::SHIPPING_METHODS);
add_filter(OfferService::SHIPPING_METHODS, static fn (): array => [
    ['id' => (int) $refs['maxi'], 'name' => '__up Brief Maxi', 'service' => 'DE_DEPOST_BRIEF_MAXI', 'carrier' => '', 'price' => 2.9],
    ['id' => (int) $refs['gross'], 'name' => '__up Brief Groß', 'service' => 'DE_DEPOST_BRIEF_GROSS', 'carrier' => '', 'price' => null],
    ['id' => (int) $refs['free'], 'name' => '__up Abholung', 'service' => 'DE_Pickup', 'carrier' => '', 'price' => 0.0],
]);

$ability = function_exists('wp_get_ability') ? wp_get_ability(\TaxmodSales\WordPress\OfferAbility::NAME) : null;
check('the ability is registered', $ability !== null);

if ($ability !== null) {
    global $wpdb;
    $before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options}") . '/' . md5((string) wp_json_encode(get_option('taxmod_roles')));
    $seen   = $ability->execute(['offer' => (int) $refs['o1']]);
    check('do=check answers, no error', is_array($seen), is_wp_error($seen) ? $seen->get_error_message() : gettype($seen));
    $seen = is_array($seen) ? $seen : [];

    foreach (['state', 'missing', 'not_ready', 'quantity', 'price', 'postage', 'methods', 'images', 'ebay_offer', 'listing'] as $key) {
        check("do=check names $key", array_key_exists($key, $seen));
    }

    check('the seeded offer is a draft', ($seen['state'] ?? '') === \TaxmodSales\Core\Offer::DRAFT, (string) ($seen['state'] ?? ''));
    check('its methods carry today\'s price', ($seen['methods'][0]['cost'] ?? null) === 2.9, wp_json_encode($seen['methods'] ?? []));
    check('do=check writes nothing', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options}") . '/' . md5((string) wp_json_encode(get_option('taxmod_roles'))) === $before);

    $made = $ability->execute(['do' => 'create', 'material' => (int) $refs['m1'], 'price' => 3.9, 'methods' => [(int) $refs['free']]]);
    check('do=create with methods answers, no error', is_array($made), is_wp_error($made) ? $made->get_error_message() : gettype($made));
    $made  = is_array($made) ? $made : [];
    $madeText = (int) ($made['offer'] ?? 0) > 0 ? (new OfferService())->offer((int) $made['offer'])->text : '';
    check('the new offer has the price given', ($made['price'] ?? null) === 3.9, wp_json_encode($made['price'] ?? null));
    check('its postage follows the methods given', ($made['postage'] ?? null) === 0.0, wp_json_encode($made['postage'] ?? null));
    check('its text names the methods\' postage, not the default', str_contains($madeText, 'Porto: 0,00') && ! str_contains($madeText, '2,90'), $madeText);

    taxmodBeispiel([['op' => 'set_values', 'record' => (string) $refs['o1'], 'values' => [(string) $refs['offer_methods'] => [(string) $refs['free']]]]]);
    $filled = $ability->execute(['offer' => (int) $refs['o1'], 'do' => 'refill']);
    $filledText = (new OfferService())->offer((int) $refs['o1'])->text;
    check('do=refill answers, no error', is_array($filled), is_wp_error($filled) ? $filled->get_error_message() : gettype($filled));
    check('do=refill lets the postage follow methods written past the page', is_array($filled) && ($filled['postage'] ?? null) === 0.0, wp_json_encode(is_array($filled) ? ($filled['postage'] ?? null) : null));
    check('do=refill names that postage in the text', str_contains($filledText, 'Porto: 0,00'), $filledText);

    $seller = wp_insert_user(['user_login' => '__up_seller_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
    (new WP_User($seller))->add_cap(\TaxmodSales\WordPress\SalesRights::SELL);
    wp_set_current_user($seller);

    foreach (['prepare', 'publish', 'adopt', 'create', 'refill'] as $do) {
        $answer = $ability->execute(['offer' => (int) $refs['o1'], 'do' => $do]);
        check("$do without the configure right is refused", is_wp_error($answer));
    }

    check('a seller may still check', is_array($ability->execute(['offer' => (int) $refs['o1']])));
    wp_set_current_user(1);
}

$code = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/OfferAbility.php');
check('only refusals are caught, errors go through', ! str_contains($code, 'catch (\\Throwable') && str_contains($code, 'catch (\\RuntimeException'));

echo $bad === 0 ? "\noffer-ability-check: all green\n" : "\noffer-ability-check: $bad failed\n";
exit($bad === 0 ? 0 : 1);
