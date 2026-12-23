<?php declare(strict_types=1);
/**
 * Ablauf-Test VK06 (Slot 4, 23.12., Blocker): «Packen …» — choose the packaging in the tree chooser, OK, «Hinzufügen». On Slot 4
 * a person could not go on: the chooser's tree is made of <div>s, the cell wrapped it in a <p>, the browser closed the <p> at the
 * first <div> and with it the dialog's spans — «Hinzufügen» fell out of the panel, under the chooser's shade.
 *
 * Renders the stage «Packen» of a sample sale against real WordPress, opens it in a browser and clicks like a person: the opener,
 * the tree button, the packaging, OK, then «Hinzufügen» at the point where it is seen. The submission is caught, not sent. Then the
 * refusals through the service: nothing chosen says so (not «not at Packen»), a booked sale says to undo its booking first.
 *
 *     php scripts/dev/pack-dialog-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller, node and playwright. Everything written is rolled back at the end. On main the first checks are red.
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
use TaxmodSales\WordPress\Admin\SalesPage;
use TaxmodSales\WordPress\Admin\StagePage;
use TaxmodSales\WordPress\SalesService;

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
$item  = static fn (string $ref, string $lot): array => [['op' => 'create_record', 'ref' => $ref, 'node' => '@item'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@label' => '__pd Artikel', '@count' => '1', '@material' => '@m1'] + ($lot === '' ? [] : ['@lot' => $lot])]];
$sale  = static fn (string $ref, string $number, string $item): array => [['op' => 'create_record', 'ref' => $ref, 'node' => '@sale'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@number' => $number, '@platform' => 'Shop', '@buyer' => '__pd', '@date' => '2026-12-23 00:00:00',
        '@items' => ['values' => ['@' . $item]], '@stage' => '@' . Stage::PACK]]];
// The packaging is a small branch of its own, as on the site («Verpackung» › «Versandverpackungen»): its chooser opens as a tree.
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'sale', 'name' => '__pd Verkäufe', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'item', 'name' => '__pd Verkaufte Artikel', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'stages', 'name' => '__pd Stufen', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'pline', 'name' => '__pd Verpackungszeilen', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'verp', 'name' => '__pd Verpackung', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'versand', 'name' => '__pd Versandverpackungen', 'parent' => '@verp'],
    ...array_map(static fn (string $stage): array => ['op' => 'create_record', 'ref' => $stage, 'node' => '@stages'], Stage::ALL),
    $line('label', '@item', '__pd Bezeichnung'), $line('count', '@item', '__pd Menge'), $line('pcount', '@pline', '__pd Anzahl'), $line('vname', '@verp', '__pd Name'),
    $line('number', '@sale', '__pd Nummer'), $line('platform', '@sale', '__pd Plattform'), $line('buyer', '@sale', '__pd Käufer'), $line('date', '@sale', '__pd Datum'),
    ['op' => 'add_field', 'ref' => 'items', 'node' => '@sale', 'target' => '@item', 'name' => '__pd Artikel', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'stage', 'node' => '@sale', 'target' => '@stages', 'name' => '__pd Stufe', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'material', 'node' => '@item', 'target' => '@item', 'name' => '__pd Material', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'lot', 'node' => '@item', 'target' => '@item', 'name' => '__pd Bestandsposten', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'ppart', 'node' => '@pline', 'target' => '@verp', 'name' => '__pd Verpackung', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'spack', 'node' => '@sale', 'target' => '@pline', 'name' => '__pd Verpackungen', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'create_record', 'ref' => 'k1', 'node' => '@versand'], ['op' => 'set_values', 'record' => '@k1', 'values' => ['@vname' => '__pd Maxibriefkarton 150x150x50 mm']],
    ['op' => 'create_record', 'ref' => 'k2', 'node' => '@versand'], ['op' => 'set_values', 'record' => '@k2', 'values' => ['@vname' => '__pd Päckchenkarton 250x175x100 mm']],
    ['op' => 'create_record', 'ref' => 'm1', 'node' => '@item'], ['op' => 'set_values', 'record' => '@m1', 'values' => ['@label' => '__pd Widerstandsnetzwerk']],
    ...$item('i1', ''), ...$item('i2', '@m1'),
    ...$sale('s1', '__pd-1', 'i1'), ...$sale('s2', '__pd-2', 'i2'),
]);
$roles = array_replace_recursive((array) get_option('taxmod_roles', []), [
    'nodes'  => ['sale' => $refs['sale'], 'sold_item' => $refs['item'], 'material' => $refs['item'], 'packing_line' => $refs['pline']],
    'fields' => ['label' => $refs['label'], 'sale_number' => $refs['number'], 'sale_platform' => $refs['platform'], 'sale_buyer' => $refs['buyer'],
        'sale_date' => $refs['date'], 'sale_items' => $refs['items'], 'item_count' => $refs['count'], 'item_material' => $refs['material'], 'item_lot' => $refs['lot'],
        'sale_stage' => $refs['stage'], 'sale_packing' => $refs['spack'], 'packing_part' => $refs['ppart'], 'packing_count' => $refs['pcount']],
    'values' => array_combine(Stage::ALL, array_map(static fn (string $stage): int => $refs[$stage], Stage::ALL)),
]);
update_option('taxmod_roles', $roles);
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);

$service = new SalesService();
check('the sample can be packed (packing roles set)', $service->canPack());
$sid  = (int) $refs['s1'];
$html = (new StagePage(Stage::PACK, $service))->render();
check('the stage «Packen» shows the sample sale with its «Pack …» dialog', str_contains($html, 'taxmod-sales-pack-dialog-' . $sid));

echo "\n== Im Browser wie ein Mensch ==\n";
$dir = sys_get_temp_dir() . '/taxmod-pack-dialog-' . getmypid();
@mkdir($dir);
copy($modeller . '/assets/admin.css', $dir . '/admin.css');
copy($modeller . '/assets/admin.js', $dir . '/admin.js');
file_put_contents($dir . '/page.html', '<!DOCTYPE html><html><head><meta charset="utf-8"><link rel="stylesheet" href="' . esc_url(includes_url('css/dashicons.min.css')) . '">'
    . '<link rel="stylesheet" href="admin.css"></head><body class="wp-admin"><div class="wrap">' . $html . '</div><script src="admin.js"></script></body></html>');
$probe = <<<'JS'
const { chromium } = require('playwright');
(async () => {
  const [page_, sid, word] = process.argv.slice(2);
  const out = {};
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1920, height: 1080 } });
  let posted = null;
  await p.route('**/admin-post.php*', async r => { posted = r.request().postData() || ''; await r.fulfill({ status: 200, body: 'caught' }); });
  await p.goto('file://' + page_, { waitUntil: 'domcontentloaded' }); // the site's dashicons may not be served
  await p.waitForTimeout(300);
  const add = p.locator(`button[name=packing_do][value='add:${sid}']`);
  out.addInPanel = await add.evaluate(e => !!e.closest('.taxmod-dialog-panel'));
  await p.locator(`label[for=taxmod-sales-pack-dialog-${sid}]`).first().click();
  const panel = add.locator('xpath=ancestor::*[contains(concat(" ",@class," ")," taxmod-dialog-panel ")][1]');
  const scope = (await panel.count()) ? panel : p.locator('body');
  await scope.locator('.taxmod-record-dialog-open, label.taxmod-dialog-open').filter({ visible: true }).first().click({ timeout: 3000 }).catch(e => { out.openerError = e.message.split('\n')[0]; });
  await p.waitForTimeout(300);
  await p.locator('label', { hasText: word }).filter({ visible: true }).first().click({ timeout: 3000 }).catch(e => { out.pickError = e.message.split('\n')[0]; });
  // D-1467: inside a dialog the chooser stands in place, without OK; where it opens as a window of its own, its OK closes it.
  const ok = p.locator('.taxmod-dialog-ok').filter({ visible: true });
  out.okShown = await ok.count();
  if (out.okShown) await ok.last().click({ timeout: 3000 }).catch(e => { out.okError = e.message.split('\n')[0]; });
  await p.waitForTimeout(300);
  out.chooserOpen = await p.evaluate(() => [...document.querySelectorAll('.taxmod-dialog-switch')].filter(s => s.checked && s.id.startsWith('taxmod-record-dialog-')).length);
  out.packOpen = await p.evaluate(sid => document.getElementById('taxmod-sales-pack-dialog-' + sid).checked, sid);
  if (process.env.PD_SHOT) await p.screenshot({ path: process.env.PD_SHOT });
  out.topAtAdd = await add.evaluate(e => { const r = e.getBoundingClientRect(); const t = document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2); return t === e || e.contains(t) ? 'add' : (t ? t.tagName + '.' + t.className : 'nothing'); });
  await add.click({ timeout: 3000 }).catch(e => { out.addError = e.message.split('\n').find(l => /intercept/.test(l)) || e.message.split('\n')[0]; });
  await p.waitForTimeout(500);
  out.posted = posted;
  console.log(JSON.stringify(out));
  await b.close();
})();
JS;
file_put_contents($dir . '/probe.js', $probe);
$word = '__pd Maxibriefkarton';
$out  = shell_exec('cd ' . escapeshellarg($dir) . ' && NODE_PATH=' . escapeshellarg((string) getenv('NODE_PATH')) . ' node probe.js ' . escapeshellarg($dir . '/page.html') . ' ' . $sid . ' ' . escapeshellarg($word) . ' 2>&1');
$seen = json_decode((string) $out, true);

if (! is_array($seen)) {
    echo "  --   the browser did not answer (node, playwright?): " . trim((string) $out) . "\n";
    exit(3);
}

parse_str((string) ($seen['posted'] ?? ''), $form);
check('«Hinzufügen» stands inside the dialog\'s panel', $seen['addInPanel'] === true);
check('the chooser opens, the packaging is picked (D-1467: in place in the dialog, no OK of its own)', ($seen['okShown'] ?? 1) === 0 && ! isset($seen['openerError']) && ! isset($seen['pickError']) && ! isset($seen['okError']),
    implode(' / ', array_filter([$seen['openerError'] ?? '', $seen['pickError'] ?? '', $seen['okError'] ?? ''])));
check('after OK the chooser is closed, the «Pack …» dialog still open', $seen['chooserOpen'] === 0 && $seen['packOpen'] === true, wp_json_encode($seen));
check('at its point «Hinzufügen» is what a person clicks (nothing over it)', $seen['topAtAdd'] === 'add', (string) $seen['topAtAdd']);
check('the click sends the sale\'s «add» with the chosen packaging', ! isset($seen['addError']) && ($form['packing_do'] ?? '') === 'add:' . $sid
    && in_array((string) $refs['k1'], array_map('strval', (array) ($form['packing'] ?? [])), true), ($seen['addError'] ?? '') . ' ' . (string) ($seen['posted'] ?? 'nothing sent'));

echo "\n== Ablehnungen ==\n";
$why = static function (callable $act): string {
    try {
        $act();

        return 'accepted';
    } catch (SalesError $e) {
        return SalesPage::reason($e);
    }
};
$none = $why(static fn () => (new SalesService())->addPacking($sid, []));
check('«Hinzufügen» with nothing chosen says so', $none === __('No packaging material chosen.', 'taxmod-sales'), $none);
$booked = $why(static fn () => (new SalesService())->addPacking((int) $refs['s2'], [(string) $refs['ppart'] => (string) $refs['k1']]));
check('a booked-out sale says to undo its booking first, not «not at Packen»',
    method_exists(SalesError::class, 'packedAfterBooking') && $booked === SalesPage::reason(SalesError::packedAfterBooking('__pd-2')), $booked);
$ok = $why(static fn () => (new SalesService())->addPacking($sid, [(string) $refs['ppart'] => (string) $refs['k1']]));
check('with the packaging chosen the line is added', $ok === 'accepted', $ok);

array_map('unlink', glob($dir . '/*') ?: []);
@rmdir($dir);
echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
