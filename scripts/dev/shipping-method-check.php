<?php declare(strict_types=1);
/**
 * 2.0 G4 (Stefan 27.12., card «Ja, in 2.0 bauen»): a sale's shipping method — chosen in the packing dialog, preset from the eBay
 * order where the eBay module kept its service, shown at «Etikett» and handed to the Versand module for «Porto kaufen».
 *
 * Builds a sample sale model against real WordPress, stands in for the Versand and eBay modules with their filters, and checks
 * the dialog, the choice and its way back, the refusal of an unknown method, the eBay preset and the filter the Versand module asks.
 *
 *     php scripts/dev/shipping-method-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller and the stock module. Everything written is rolled back at the end. On main the checks are red.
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
use TaxmodSales\Core\SalesError;
use TaxmodSales\Core\Stage;
use TaxmodSales\WordPress\Admin\StagePage;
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

if (! class_exists(StockService::class) || ! method_exists(SalesService::class, 'canMethod')) {
    echo "  FAIL the stock module is not active or the sales module has no shipping method\n";
    exit(1);
}

$stock     = new StockService();
$structure = $stock->structure();
$materials = (new \Taxmod\WordPress\ModelDoor())->targetOf($structure->field('lot_thing'));
$text      = taxmodSaatKnoten(Branch::DataTypes, 'Text');
$model     = (int) get_option('taxmod_branch_' . str_replace('-', '_', Branch::Model->value) . '_id', 0);
$line      = static fn (string $ref, string $node, string $name): array => ['op' => 'add_field', 'ref' => $ref, 'node' => $node, 'target' => $text, 'name' => $name, 'kind' => 'composition', 'multiplicity' => '0..1'];
$sale      = static fn (string $ref, string $number, string $platform, string $stage): array => [['op' => 'create_record', 'ref' => $ref, 'node' => '@sale'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@number' => $number, '@platform' => $platform, '@buyer' => '__sm', '@date' => '2026-12-27 00:00:00', '@stage' => '@' . $stage]]];
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'sale', 'name' => '__sm Verkäufe', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'item', 'name' => '__sm Verkaufte Artikel', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'stages', 'name' => '__sm Stufen', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'methods', 'name' => '__sm Versandarten', 'parent' => $model],
    // The packing model, as the site has it (pack-dialog-check): the dialog that holds the method is the packing dialog.
    ['op' => 'create_node', 'ref' => 'pline', 'name' => '__sm Verpackungsposition', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'verp', 'name' => '__sm Verpackung', 'parent' => $materials],
    ['op' => 'create_node', 'ref' => 'stueck', 'name' => '__sm Stück', 'parent' => (int) get_option(\Taxmod\WordPress\Persistence\UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0), 'class' => 'Unit'],
    ['op' => 'create_node', 'ref' => 'menge', 'name' => '__sm Menge', 'parent' => \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'set_list', 'node' => '@menge', 'attribute' => 'erlaubte_einheiten', 'members' => ['@stueck']],
    ['op' => 'add_field', 'ref' => 'ppart', 'node' => '@pline', 'target' => '@verp', 'name' => '__sm Material', 'kind' => 'aggregation', 'multiplicity' => '1..1'],
    ['op' => 'add_field', 'ref' => 'pcount', 'node' => '@pline', 'target' => '@menge', 'name' => '__sm Menge', 'kind' => 'composition', 'multiplicity' => '1..1'],
    ['op' => 'add_field', 'ref' => 'spack', 'node' => '@sale', 'target' => '@pline', 'name' => '__sm Verpackung', 'kind' => 'composition', 'multiplicity' => '0..*'],
    ...array_map(static fn (string $stage): array => ['op' => 'create_record', 'ref' => $stage, 'node' => '@stages'], Stage::ALL),
    $line('label', '@item', '__sm Bezeichnung'), $line('count', '@item', '__sm Menge'),
    $line('number', '@sale', '__sm Nummer'), $line('platform', '@sale', '__sm Plattform'), $line('buyer', '@sale', '__sm Käufer'), $line('date', '@sale', '__sm Datum'),
    ['op' => 'add_field', 'ref' => 'items', 'node' => '@sale', 'target' => '@item', 'name' => '__sm Artikel', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'stage', 'node' => '@sale', 'target' => '@stages', 'name' => '__sm Stufe', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'method', 'node' => '@sale', 'target' => '@methods', 'name' => '__sm Versandart', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'material', 'node' => '@item', 'target' => $materials, 'name' => '__sm Material', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'lot', 'node' => '@item', 'target' => (new \Taxmod\WordPress\ModelDoor())->targetOf($structure->field('line_lot')), 'name' => '__sm Bestandsposten', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'brief', 'node' => '@methods'], ['op' => 'create_record', 'ref' => 'paket', 'node' => '@methods'],
    ...$sale('s1', '__sm-1', 'Shop', Stage::PACK), ...$sale('s2', 'O-4711', 'ebay', Stage::PACK), ...$sale('s3', '__sm-3', 'Shop', Stage::LABEL),
]);
$roles = array_replace_recursive((array) get_option('taxmod_roles', []), [
    'nodes'  => ['sale' => $refs['sale'], 'sold_item' => $refs['item'], 'material' => $materials, 'packing_line' => $refs['pline']],
    'fields' => ['label' => $refs['label'], 'sale_number' => $refs['number'], 'sale_platform' => $refs['platform'], 'sale_buyer' => $refs['buyer'],
        'sale_date' => $refs['date'], 'sale_items' => $refs['items'], 'item_count' => $refs['count'], 'item_material' => $refs['material'], 'item_lot' => $refs['lot'],
        'sale_stage' => $refs['stage'], 'sale_shipping_method' => $refs['method'], 'sale_packing' => $refs['spack'], 'packing_part' => $refs['ppart'], 'packing_count' => $refs['pcount']],
    'values' => array_combine(Stage::ALL, array_map(static fn (string $stage): int => $refs[$stage], Stage::ALL)),
]);
// The sample has no sizes; a role an earlier sample left must not point the sales elsewhere.
foreach (['sale_size_class', 'sale_size_suggested'] as $key) {
    unset($roles['fields'][$key]);
}
update_option('taxmod_roles', $roles);
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);

// The Versand module and the eBay module, as their filters answer.
$brief = (int) $refs['brief'];
$paket = (int) $refs['paket'];
add_filter('taxmod_shipping_methods', static fn (): array => [
    ['id' => $brief, 'name' => '__sm Großbrief', 'service' => 'DE_DEPOST_BRIEF_GROSS', 'carrier' => 'Deutsche Post', 'price' => 1.8, 'prices' => []],
    ['id' => $paket, 'name' => '__sm DHL Paket 2 kg', 'service' => 'DHL_DE_PAKET_BIS_2', 'carrier' => 'DHL', 'price' => 6.19, 'prices' => []],
]);
add_filter('taxmod_ebay_order_service', static fn (mixed $previous, mixed $order): string => $order === 'O-4711' ? 'DHL_DE_PAKET_BIS_2' : '', 10, 2);
add_filter('taxmod_shipping_method_of_service', static fn (mixed $previous, mixed $code): int => $code === 'DHL_DE_PAKET_BIS_2' ? $paket : ($code === 'DE_DEPOST_BRIEF_GROSS' ? $brief : 0), 10, 2);

$s1 = (int) $refs['s1'];
$s2 = (int) $refs['s2'];
$s3 = (int) $refs['s3'];
$service = new SalesService();

check('a shipping method can be chosen (field at the sale, the Versand module\'s methods)', $service->canMethod());
check('a sale by hand has none yet', $service->methodOf($s1) === 0);
check('a sale from eBay is preset with the method of the service the buyer took', $service->methodOf($s2) === $paket, (string) $service->methodOf($s2));
check('… and marked as eBay\'s, not chosen', ($service->methodsOf([$service->sale($s2)])[$s2] ?? []) === ['chosen' => 0, 'ebay' => $paket]);

$html = (new StagePage(Stage::PACK, $service))->render();
check('«Packen» offers the shipping method in the packing dialog', str_contains($html, 'value="method:' . $s1 . '"') && str_contains($html, 'name="shipping_method"'));
check('… the eBay sale shows its method with «from eBay»', str_contains($html, '__sm DHL Paket 2 kg') && (str_contains($html, 'from eBay') || str_contains($html, 'aus eBay')));

echo "\n== Kanal-Module hängen eigene Knöpfe und Werkzeuge an (Stefan 28.12.) ==\n";
$asked   = [];
$buttons = static function (mixed $html, mixed $context) use (&$asked): string {
    $asked[] = $context;

    return is_array($context) && $context['platform'] === 'ebay' ? '<span class="__sm-channel">' . esc_html($context['number'] . '@' . $context['stage']) . '</span>' : (string) $html;
};
add_filter(StagePage::ROW_ACTIONS, $buttons, 10, 2);
$channel = (new StagePage(Stage::PACK, new SalesService()))->render();
remove_filter(StagePage::ROW_ACTIONS, $buttons, 10);
check('the eBay row carries the channel\'s own button, told number and step', str_contains($channel, '<span class="__sm-channel">O-4711@' . Stage::PACK . '</span>'), wp_json_encode($asked));
check('… other rows carry none', substr_count($channel, '__sm-channel') === 1);
$tools   = static fn (mixed $html, mixed $context): string => is_array($context) ? '<div class="__sm-tools">' . esc_html($context['number']) . '</div>' : (string) $html;
add_filter(StagePage::ROW_DETAILS, $tools, 10, 2);
$details = (string) (new \TaxmodSales\WordPress\Admin\SalesPage(new SalesService()))->listDetails(null, \TaxmodSales\WordPress\Admin\SalesPage::DETAILS, ['sale' => (string) $s2, 'tab' => 'all', 'stage' => Stage::PACK]);
$plain   = (string) (new \TaxmodSales\WordPress\Admin\SalesPage(new SalesService()))->listDetails(null, \TaxmodSales\WordPress\Admin\SalesPage::DETAILS, ['sale' => (string) $s2, 'tab' => 'all']);
remove_filter(StagePage::ROW_DETAILS, $tools, 10);
check('the details in a step carry the channel\'s tools', str_contains($details, '<div class="__sm-tools">O-4711</div>'), $details);
check('… the details on «Verkäufe» do not', ! str_contains($plain, '__sm-tools'));

echo "\n== Im Browser wie ein Mensch ==\n";
$dir = sys_get_temp_dir() . '/taxmod-shipping-method-' . getmypid();
@mkdir($dir);
copy($modeller . '/assets/admin.css', $dir . '/admin.css');
copy($modeller . '/assets/admin.js', $dir . '/admin.js');
file_put_contents($dir . '/page.html', '<!DOCTYPE html><html><head><meta charset="utf-8"><link rel="stylesheet" href="admin.css"></head><body class="wp-admin"><div class="wrap">'
    . $html . '</div><script src="admin.js"></script></body></html>');
$probe = <<<'JS'
const { chromium } = require('playwright');
(async () => {
  const [page_, sid, word] = process.argv.slice(2);
  const out = {};
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1920, height: 1080 } });
  let posted = null;
  await p.route('**/admin-post.php*', async r => { posted = r.request().postData() || ''; await r.fulfill({ status: 200, body: 'caught' }); });
  await p.goto('file://' + page_, { waitUntil: 'domcontentloaded' });
  await p.waitForTimeout(300);
  await p.locator(`label[for=taxmod-sales-pack-dialog-${sid}]`).first().click();
  await p.locator(`label.taxmod-pick-tree[for$="pack-${sid}shipping_method"]`).first().click({ timeout: 3000 }).catch(e => { out.openerError = e.message.split('\n')[0]; });
  await p.waitForTimeout(300);
  await p.locator('label.taxmod-record-choice', { hasText: word }).filter({ visible: true }).first().click({ timeout: 3000 }).catch(e => { out.pickError = e.message.split('\n')[0]; });
  const ok = p.locator('.taxmod-dialog-ok').filter({ visible: true });
  if (await ok.count()) await ok.last().click({ timeout: 3000 }).catch(() => {});
  await p.waitForTimeout(300);
  await p.locator(`button[name=packing_do][value='method:${sid}']`).click({ timeout: 3000 }).catch(e => { out.saveError = e.message.split('\n').find(l => /intercept/.test(l)) || e.message.split('\n')[0]; });
  await p.waitForTimeout(500);
  out.posted = posted;
  console.log(JSON.stringify(out));
  await b.close();
})();
JS;
file_put_contents($dir . '/probe.js', $probe);
$out  = shell_exec('cd ' . escapeshellarg($dir) . ' && NODE_PATH=' . escapeshellarg((string) getenv('NODE_PATH')) . ' node probe.js ' . escapeshellarg($dir . '/page.html') . ' ' . $s1 . ' ' . escapeshellarg('__sm Großbrief') . ' 2>&1');
$seen = json_decode((string) $out, true);

if (! is_array($seen)) {
    check('the browser answers (node, playwright)', false, trim((string) $out));
    $seen = [];
}

parse_str((string) ($seen['posted'] ?? ''), $form);
check('in the dialog the method is picked in the tree and «Save shipping method» sends it', ! isset($seen['openerError']) && ! isset($seen['pickError']) && ! isset($seen['saveError'])
    && ($form['packing_do'] ?? '') === 'method:' . $s1 && (int) ($form['shipping_method'] ?? 0) === $brief, wp_json_encode($seen));

$service->setMethod($s1, absint($form['shipping_method'] ?? 0));
$service = new SalesService();
check('the method chosen is kept at the sale', $service->methodOf($s1) === $brief);
check('the Versand module reads it through «taxmod_sales_shipping_method»', (int) apply_filters('taxmod_sales_shipping_method', 0, $s1) === $brief);

$service->setMethod($s2, $brief);
check('a chosen method wins over eBay\'s', (new SalesService())->methodOf($s2) === $brief);

try {
    (new SalesService())->setMethod($s1, 999999999);
    check('an unknown method is refused', false);
} catch (SalesError) {
    check('an unknown method is refused', true);
}

(new SalesService())->setMethod($s1, 0);
check('«Clear shipping method» takes it back', (new SalesService())->methodOf($s1) === 0);

(new SalesService())->setMethod($s3, $paket);
$label = (new StagePage(Stage::PACK, new SalesService()))->render();
check('a sale stored as «Etikett» stands in «Packen» with its method', str_contains($label, '__sm DHL Paket 2 kg'));

echo $bad === 0 ? "\nAll checks passed.\n" : "\n$bad check(s) failed.\n";
exit($bad === 0 ? 0 : 1);
