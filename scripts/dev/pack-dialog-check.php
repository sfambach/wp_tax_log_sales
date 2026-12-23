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
use TaxmodSales\Core\Packing;
use TaxmodSales\WordPress\SalesService;
use Taxmod\WordPress\ModelDoor;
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

// Shaped like the site's model (read 23.12.): the sale holds its packaging lines as PARTS («Verpackung», composition 0..*); a line
// names its packaging by reference (aggregation 1..1 into the branch «Verpackung» of the materials) and its quantity as a unit value
// («Menge», composition 1..1). The packaging lies in stock like any material, so the goods issue takes it along.
$stock     = new StockService();
$structure = $stock->structure();
$door      = new ModelDoor();
$place     = (int) ($stock->table('location')->ids()[0] ?? 0);
$materials = $door->targetOf($structure->field('lot_thing'));
$labelRole = $structure->field('label');

if ($place === 0 || $materials === 0) {
    echo "  --   no storage place or material node in the stock structure: nothing checked\n";
    exit(3);
}

$text  = taxmodSaatKnoten(Branch::DataTypes, 'Text');
$model = (int) get_option('taxmod_branch_' . str_replace('-', '_', Branch::Model->value) . '_id', 0);
$line  = static fn (string $ref, string $node, string $name): array => ['op' => 'add_field', 'ref' => $ref, 'node' => $node, 'target' => $text, 'name' => $name, 'kind' => 'composition', 'multiplicity' => '0..1'];
$item  = static fn (string $ref): array => [['op' => 'create_record', 'ref' => $ref, 'node' => '@item'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@label' => '__pd Artikel', '@count' => '1', '@material' => '@m1']]];
$sale  = static fn (string $ref, string $number, string $item): array => [['op' => 'create_record', 'ref' => $ref, 'node' => '@sale'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@number' => $number, '@platform' => 'Shop', '@buyer' => '__pd', '@date' => '2026-12-23 00:00:00',
        '@items' => ['values' => ['@' . $item]], '@stage' => '@' . Stage::PACK]]];
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'sale', 'name' => '__pd Verkäufe', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'item', 'name' => '__pd Verkaufte Artikel', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'stages', 'name' => '__pd Stufen', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'pline', 'name' => '__pd Verpackungsposition', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'verp', 'name' => '__pd Verpackung', 'parent' => $materials],
    ['op' => 'create_node', 'ref' => 'versand', 'name' => '__pd Versandverpackungen', 'parent' => '@verp'],
    ['op' => 'create_node', 'ref' => 'stueck', 'name' => '__pd Stück', 'parent' => (int) get_option(\Taxmod\WordPress\Persistence\UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0), 'class' => 'Unit'],
    ['op' => 'create_node', 'ref' => 'menge', 'name' => '__pd Menge', 'parent' => \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'set_list', 'node' => '@menge', 'attribute' => 'erlaubte_einheiten', 'members' => ['@stueck']],
    ...array_map(static fn (string $stage): array => ['op' => 'create_record', 'ref' => $stage, 'node' => '@stages'], Stage::ALL),
    $line('label', '@item', '__pd Bezeichnung'), $line('count', '@item', '__pd Menge'),
    $line('number', '@sale', '__pd Nummer'), $line('platform', '@sale', '__pd Plattform'), $line('buyer', '@sale', '__pd Käufer'), $line('date', '@sale', '__pd Datum'),
    ['op' => 'add_field', 'ref' => 'items', 'node' => '@sale', 'target' => '@item', 'name' => '__pd Artikel', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'stage', 'node' => '@sale', 'target' => '@stages', 'name' => '__pd Stufe', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'material', 'node' => '@item', 'target' => $materials, 'name' => '__pd Material', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'lot', 'node' => '@item', 'target' => $door->targetOf($structure->field('line_lot')), 'name' => '__pd Bestandsposten', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'ppart', 'node' => '@pline', 'target' => '@verp', 'name' => '__pd Material', 'kind' => 'aggregation', 'multiplicity' => '1..1'],
    ['op' => 'add_field', 'ref' => 'pcount', 'node' => '@pline', 'target' => '@menge', 'name' => '__pd Menge', 'kind' => 'composition', 'multiplicity' => '1..1'],
    ['op' => 'add_field', 'ref' => 'spack', 'node' => '@sale', 'target' => '@pline', 'name' => '__pd Verpackung', 'kind' => 'composition', 'multiplicity' => '0..*'],
    ['op' => 'create_record', 'ref' => 'k1', 'node' => '@versand'], ['op' => 'set_values', 'record' => '@k1', 'values' => [(string) $labelRole => '__pd Maxibriefkarton 150x150x50 mm']],
    ['op' => 'create_record', 'ref' => 'k2', 'node' => '@versand'], ['op' => 'set_values', 'record' => '@k2', 'values' => [(string) $labelRole => '__pd Päckchenkarton 250x175x100 mm']],
    ['op' => 'create_record', 'ref' => 'm1', 'node' => $materials], ['op' => 'set_values', 'record' => '@m1', 'values' => [(string) $labelRole => '__pd Widerstandsnetzwerk']],
    ...$item('i1'), ...$item('i2'), ...$item('i3'),
    ...$sale('s1', '__pd-1', 'i1'), ...$sale('s2', '__pd-2', 'i2'), ...$sale('s3', '__pd-3', 'i3'),
]);
$stock->bookCorrection([['thing' => (int) $refs['m1'], 'place' => $place, 'quantity' => '5'], ['thing' => (int) $refs['k1'], 'place' => $place, 'quantity' => '5']], '__pd stock', '2026-12-22');
// The stock takes a goods issue only for a sale of its sale node.
update_option(StockService::OPTION, array_replace_recursive((array) get_option(StockService::OPTION, []), ['nodes' => ['sale' => (int) $refs['sale']]]));
$roles = array_replace_recursive((array) get_option('taxmod_roles', []), [
    'nodes'  => ['sale' => $refs['sale'], 'sold_item' => $refs['item'], 'material' => $materials, 'packing_line' => $refs['pline']],
    'fields' => ['label' => $refs['label'], 'sale_number' => $refs['number'], 'sale_platform' => $refs['platform'], 'sale_buyer' => $refs['buyer'],
        'sale_date' => $refs['date'], 'sale_items' => $refs['items'], 'item_count' => $refs['count'], 'item_material' => $refs['material'], 'item_lot' => $refs['lot'],
        'sale_stage' => $refs['stage'], 'sale_packing' => $refs['spack'], 'packing_part' => $refs['ppart'], 'packing_count' => $refs['pcount']],
    'values' => array_combine(Stage::ALL, array_map(static fn (string $stage): int => $refs[$stage], Stage::ALL)),
]);
update_option('taxmod_roles', $roles);
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);
$packed = static fn (int $sale): array => array_map(static fn ($l): array => [$l->material, $l->count], (new SalesService())->sale($sale)->packing);
$pieces = static fn (int $thing): float => (new StockService())->ledger()->stockOf($thing);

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
    && str_contains((string) wp_json_encode($form['packing'] ?? []), '"' . $refs['k1'] . '"'), ($seen['addError'] ?? '') . ' ' . (string) ($seen['posted'] ?? 'nothing sent'));

echo "\n== Speichern, wie der Knopf es schickt (Modell wie die Website: Teile) ==\n";
$why = static function (callable $act): string {
    try {
        $act();

        return 'accepted';
    } catch (SalesError $e) {
        return SalesPage::reason($e);
    }
};
$added = $why(static fn () => (new SalesService())->addPacking($sid, (array) ($form['packing'] ?? [])));
check('«Hinzufügen» with what the browser sent saves', $added === 'accepted', $added);
check('the sale holds one line: the chosen packaging, 1 piece', $packed($sid) === [[(int) $refs['k1'], 1.0]], wp_json_encode($packed($sid)));
$again = (new StagePage(Stage::PACK, new SalesService()))->render();
$row   = preg_match('#<tr[^>]*>(?:(?!</tr>).)*taxmod-sales-pack-dialog-' . $sid . '(?:(?!</tr>).)*</tr>#s', $again, $m) ? $m[0] : '';
check('the packaging stands at the row', str_contains(strip_tags($row), '__pd Maxibriefkarton'), substr(trim(preg_replace('/\s+/', ' ', strip_tags($row))), 0, 300));

$s3      = (int) $refs['s3'];
$all     = new SalesService();
$offered = Packing::suggest($all->sales(), $all->sale($s3));
check('the next sale of the same material is offered the last packaging', array_map(static fn ($l): int => $l->material, $offered) === [(int) $refs['k1']], wp_json_encode($offered));
$taken = $why(static fn () => (new SalesService())->takeSuggestion($s3, $offered));
check('«Übernehmen» saves the offered line with its quantity', $taken === 'accepted' && $packed($s3) === [[(int) $refs['k1'], 1.0]], $taken . ' ' . wp_json_encode($packed($s3)));
$lineId  = (int) ((new SalesService())->sale($s3)->packing[0]->id ?? 0);
$dropped = $why(static fn () => (new SalesService())->dropPacking($s3, $lineId));
check('«Zeile entfernen» takes the line off again (way back)', $dropped === 'accepted' && $packed($s3) === [], $dropped . ' ' . wp_json_encode($packed($s3)));

echo "\n== Verbrauch bei «Übergeben» ==\n";
[$material, $box] = [$pieces((int) $refs['m1']), $pieces((int) $refs['k1'])];
$moved = $why(static function () use ($sid): void {
    (new SalesService())->moveStage([$sid], Stage::PACK, Stage::LABEL);
    (new SalesService())->moveStage([$sid], Stage::LABEL, Stage::HANDOVER);
});
check('the sale goes on to «Übergeben»', $moved === 'accepted' && (new SalesService())->sale($sid)->stage === Stage::HANDOVER, $moved);
check('the goods issue takes the item and the packaging along (−1 each)', $pieces((int) $refs['m1']) === $material - 1.0 && $pieces((int) $refs['k1']) === $box - 1.0,
    'material ' . $material . '→' . $pieces((int) $refs['m1']) . ', packaging ' . $box . '→' . $pieces((int) $refs['k1']));

$back = $why(static fn () => (new SalesService())->moveStage([$sid], Stage::HANDOVER, Stage::LABEL));
check('one stage back undoes the goods issue: item and packaging are back', $back === 'accepted' && $pieces((int) $refs['m1']) === $material && $pieces((int) $refs['k1']) === $box,
    $back . ' material ' . $pieces((int) $refs['m1']) . ', packaging ' . $pieces((int) $refs['k1']));

echo "\n== Ablehnungen ==\n";
$none = $why(static fn () => (new SalesService())->addPacking((int) $refs['s2'], []));
check('«Hinzufügen» with nothing chosen says so', $none === __('No packaging material chosen.', 'taxmod-sales'), $none);
(new SalesService())->book((int) $refs['s2']);
$booked = $why(static fn () => (new SalesService())->addPacking((int) $refs['s2'], [(string) $refs['ppart'] => (string) $refs['k1']]));
check('a booked-out sale says to undo its booking first, not «not at Packen»',
    method_exists(SalesError::class, 'packedAfterBooking') && $booked === SalesPage::reason(SalesError::packedAfterBooking('__pd-2')), $booked);
$inner = SalesPage::reason(SalesError::fromModel('Change 2 (set_values) refused, nothing was written: «Verpackung» holds parts: write each as {part key: {inner field: value}}'));
check('a refusal of the model reaches the user in plain words, not its inner English', ! str_contains($inner, 'set_values') && ! str_contains($inner, 'holds parts'), $inner);

array_map('unlink', glob($dir . '/*') ?: []);
@rmdir($dir);
echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
