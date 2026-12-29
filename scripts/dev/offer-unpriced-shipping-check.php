<?php declare(strict_types=1);
/**
 * 29.12. (Angebot 147961): a chosen shipping method without a price never reaches the channel as 0,00 € — «vorbereiten» and
 * «einstellen» stop with the method's name; a price entered as 0 (free shipping) goes as it is.
 *
 *     php scripts/dev/offer-unpriced-shipping-check.php [path/to/wordpress]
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
    ['op' => 'create_node', 'ref' => 'offer', 'name' => '__up Angebote', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'block', 'name' => '__up Angebotsbausteine', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'thing', 'name' => '__up Material', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'methods', 'name' => '__up Versandarten', 'parent' => $model],
    ['op' => 'add_field', 'ref' => 'offer_methods', 'node' => '@offer', 'target' => '@methods', 'name' => '__up Versandarten', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'create_record', 'ref' => 'maxi', 'node' => '@methods'],
    ['op' => 'create_record', 'ref' => 'gross', 'node' => '@methods'],
    ['op' => 'create_record', 'ref' => 'free', 'node' => '@methods'],
    ...array_map(static fn (string $role): array => $line($role, '@offer', '__up ' . $role), $offerFields),
    $line('label', '@block', '__up Bezeichnung'), $line('block_text', '@block', '__up Text'),
    ['op' => 'create_record', 'ref' => 'b1', 'node' => '@block'],
    ['op' => 'set_values', 'record' => '@b1', 'values' => ['@label' => '__up Kosten', '@block_text' => 'Porto: {porto}']],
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

// The Versand module's answer: «Maxi» 2,90 €, «Groß» without a price, «Abholung» 0 € entered.
remove_all_filters(OfferService::SHIPPING_METHODS);
add_filter(OfferService::SHIPPING_METHODS, static fn (): array => [
    ['id' => (int) $refs['maxi'], 'name' => '__up Brief Maxi', 'service' => 'DE_DEPOST_BRIEF_MAXI', 'carrier' => '', 'price' => 2.9],
    ['id' => (int) $refs['gross'], 'name' => '__up Brief Groß', 'service' => 'DE_DEPOST_BRIEF_GROSS', 'carrier' => '', 'price' => null],
    ['id' => (int) $refs['free'], 'name' => '__up Abholung', 'service' => 'DE_Pickup', 'carrier' => '', 'price' => 0.0],
]);

$service = new OfferService();
$refuse  = new ReflectionMethod(OfferService::class, 'refuseUnpriced');
$reason  = static function (array $ids) use ($service, $refuse): string {
    try {
        $refuse->invoke($service, $ids);

        return '';
    } catch (\TaxmodSales\Core\SalesError $e) {
        return $e->reason . ':' . $e->detail;
    }
};

$both = $reason([(int) $refs['maxi'], (int) $refs['gross']]);
check('Maxi + Großbrief without a price stops', str_starts_with($both, 'shipping_without_price:'), $both);
check('and names the method', str_contains($both, '__up Brief Groß') && ! str_contains($both, 'Maxi'), $both);
check('a method with a price goes', $reason([(int) $refs['maxi']]) === '');
check('0 € entered is a price (free shipping) and goes', $reason([(int) $refs['maxi'], (int) $refs['free']]) === '');

$code = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/OfferService.php');
check('«vorbereiten» and «einstellen» both ask before the channel', substr_count($code, '$this->refuseUnpriced($offer->methods);') === 2);
check('no missing price is turned into 0 on the way to the channel', ! str_contains($code, '(float) ($m[\'cost\'] ?? 0)'));

check('the channel gets today\'s cheapest method as its first price', str_contains($code, 'self::cheapest($this->methodsOf($offer->methods)) ?? $offer->postage,'));

$page = (string) (new ReflectionMethod(\TaxmodSales\WordPress\Admin\OffersPage::class, 'reason'))->invoke(null, (new ReflectionMethod(\TaxmodSales\Core\SalesError::class, 'shippingWithoutPrice'))->invoke(null, '__up Brief Groß'));
check('the page names the method in the reader\'s words', str_contains($page, '__up Brief Groß') && str_contains($page, '0,00'), $page);

echo $bad === 0 ? "\noffer-unpriced-shipping-check: all green\n" : "\noffer-unpriced-shipping-check: $bad failed\n";
exit($bad === 0 ? 0 : 1);
