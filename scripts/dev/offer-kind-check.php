<?php declare(strict_types=1);
/**
 * E14/E24 (live 22.12., offer 140868 «Mega-Shield · 1.2»): the offer reads in WordPress what the material is — a bare board, a
 * built board or a bought part — and what the Fertigung did not supply, and the text follows it.
 *
 *     php scripts/dev/offer-kind-check.php path/to/wordpress
 *
 * ```mermaid
 * flowchart LR
 *   M["material: bare_board_revision / assembled_revision"] --> K["kindOf: BARE · BUILT · ''"]
 *   F["filter taxmod_…_not_supplied: «Auftrag 1: Nicht im Lieferumfang: …»"] --> N["notSupplied: the parts after the last «: »"]
 *   K --> T["OfferText: Zustand, Lieferumfang"]
 *   N --> T
 * ```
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

use TaxmodSales\Core\OfferText;
use TaxmodSales\WordPress\OfferService;
use TaxmodSales\WordPress\SalesService;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

wp_set_current_user(1);

$model = (int) get_option('taxmod_branch_model_id', 0);

if ($model === 0) {
    echo "  --   no model branch: nothing checked\n";
    exit(3);
}

// A material node with the two revision fields, and three materials: a bare board, a built board, a bought part (rolled back).
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'rev', 'name' => '__ok Revisionen', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'mat', 'name' => '__ok Material', 'parent' => $model],
    ['op' => 'add_field', 'ref' => 'built', 'node' => '@mat', 'target' => '@rev', 'name' => '__ok Bestückte Revision', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'bare', 'node' => '@mat', 'target' => '@rev', 'name' => '__ok Leerplatine von', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'r1', 'node' => '@rev'],
    ['op' => 'create_record', 'ref' => 'm_bare', 'node' => '@mat'],
    ['op' => 'create_record', 'ref' => 'm_built', 'node' => '@mat'],
    ['op' => 'create_record', 'ref' => 'm_bought', 'node' => '@mat'],
    ['op' => 'set_values', 'record' => '@m_bare', 'values' => ['@bare' => '@r1']],
    ['op' => 'set_values', 'record' => '@m_built', 'values' => ['@built' => '@r1']],
]);
$roles = array_replace_recursive((array) get_option('taxmod_roles', []), [
    'fields' => ['assembled_revision' => $refs['built'], 'bare_board_revision' => $refs['bare']],
]);
update_option('taxmod_roles', $roles);
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);

$offers      = new OfferService();
$kindOf      = new ReflectionMethod(OfferService::class, 'kindOf');
$notSupplied = new ReflectionMethod(OfferService::class, 'notSupplied');

echo "\n== was das Material ist ==\n";
check('a bare board (bare_board_revision set) is BARE', $kindOf->invoke($offers, $refs['m_bare']) === OfferText::BARE, var_export($kindOf->invoke($offers, $refs['m_bare']), true));
check('a built board (assembled_revision set) is BUILT', $kindOf->invoke($offers, $refs['m_built']) === OfferText::BUILT, var_export($kindOf->invoke($offers, $refs['m_built']), true));
check('a bought part is neither', $kindOf->invoke($offers, $refs['m_bought']) === '', var_export($kindOf->invoke($offers, $refs['m_bought']), true));

echo "\n== was nicht dabei ist ==\n";
remove_all_filters(SalesService::NOT_SUPPLIED);
check('without the Fertigung nothing is named', $notSupplied->invoke($offers, $refs['m_built']) === []);

add_filter(SalesService::NOT_SUPPLIED, static fn ($answer, array $args): array => array_fill_keys(array_map('intval', (array) ($args['materials'] ?? [])), [
    'Auftrag 1: Nicht im Lieferumfang: JP1 (Jumper), C1 (100 nF, X7R)',
    'Auftrag 2: Nicht im Lieferumfang: JP1 (Jumper)',
]), 10, 2);
$parts = $notSupplied->invoke($offers, $refs['m_built']);
check('the parts after the last «: », split between positions only, each once', $parts === ['JP1 (Jumper)', 'C1 (100 nF, X7R)'], json_encode($parts, JSON_UNESCAPED_UNICODE));

echo "\n== der Text ==\n";
$blocks = array_map(static fn (array $b): string => $b[1], OfferText::defaults());
$bare   = OfferText::compose($blocks, OfferText::values('Mega-Shield 1.2', '', '', '', 1.0, 4.9, 1.8, 1.0, 0.5, null, '', '', $kindOf->invoke($offers, $refs['m_bare'])));
$built  = OfferText::compose($blocks, OfferText::values('VB', '', '', '', 1.0, 9.9, 1.8, 2.0, 0.5, 0.2, '', '', $kindOf->invoke($offers, $refs['m_built']), $parts));
check('the bare board reads «einmal für mich aufgebaut und getestet», not «sie funktioniert»', str_contains($bare, 'einmal für mich aufgebaut und getestet') && ! str_contains($bare, 'sie funktioniert'));
check('the built board names what is not supplied', str_contains($built, '**Nicht im Lieferumfang:** JP1 (Jumper), C1 (100 nF, X7R).'));

echo "\n" . ($bad === 0 ? 'ok' : 'FAIL') . " offer kind: $bad failed\n";
exit($bad === 0 ? 0 : 1);
