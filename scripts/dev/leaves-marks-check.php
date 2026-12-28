<?php declare(strict_types=1);
/**
 * F62 (Stefan 28.12.2026, «hätte ich darauf hingewiesen werden müssen. Und dann noch speichern können»): the step forms of
 * Verkauf › Angebot bearbeiten and Packen carry `data-taxmod-leaves`, so the modeller's save-state.js asks «Speichern und weiter
 * / Ohne Speichern weiter / Abbrechen» before an edited offer or an unsaved shipping method goes — only from the modeller that
 * asks on it (Plugin::LEAVES_MODELLER), older ones are left as they were.
 *
 *     php scripts/dev/leaves-marks-check.php
 *
 * Reads the source and asks the gate with a stand-in modeller version; needs no WordPress.
 */

$root   = dirname(__DIR__, 2);
$offers = (string) file_get_contents($root . '/src/WordPress/Admin/OffersPage.php');
$stage  = (string) file_get_contents($root . '/src/WordPress/Admin/StagePage.php');
$plugin = (string) file_get_contents($root . '/src/WordPress/Plugin.php');
$red    = 0;
$mark   = "'\"' . \\TaxmodSales\\WordPress\\Plugin::leaves() . '";

preg_match('/public static function leaves\(\): string\s*\{\s*return .*? \? \' data-taxmod-leaves\' : \'\';\s*\}/s', $plugin, $gate);
preg_match("/LEAVES_MODELLER = '([0-9.]+)'/", $plugin, $min);
$asks = static fn (string $version): bool => version_compare($version, $min[1] ?? '99', '>=');

// Prüftor 28.12.: each marked form opener, put together as PHP builds it, read back by DOMDocument — action ends on
// admin-post.php and the fields after it stay fields (a lost quote would eat the markup up to the next one).
$code   = "\\TaxmodSales\\WordPress\\Plugin::leaves()";
$openers = [];
$question = '?';
preg_match_all("/'<form method=\"post\"[^;]*?" . preg_quote($code, '/') . "[^;]*?'>'/s", $offers . $stage, $found);

foreach ($found[0] as $one) {
    $one = preg_replace('/esc_attr\([^()]*(\([^()]*\))?[^()]*\)/', "'taxmod-x'", $one);
    $one = str_replace(["esc_url(admin_url('admin-post.php'))", $code, 'ListPage::confirm($question)'], ["'/wp-admin/admin-post.php'", "' data-taxmod-leaves'", "'data-taxmod-confirm=\"?\"'"], $one);
    $openers[] = (string) eval('return ' . $one . ';');
}

$formsHold = $openers !== [];

foreach ($openers as $opener) {
    $dom = new DOMDocument();
    @$dom->loadHTML('<html><body>' . $opener . '<input type="hidden" name="do" value="x"></form></body></html>');
    $form      = $dom->getElementsByTagName('form')->item(0);
    $formsHold = $formsHold && $form !== null && str_ends_with((string) $form->getAttribute('action'), 'admin-post.php')
        && $form->hasAttribute('data-taxmod-leaves') && $dom->getElementsByTagName('input')->length === 1;
}

foreach ([
    'every marked form keeps its action and its fields (' . count($openers) . ' read back)' => $formsHold && count($openers) >= 3,
    'the gate names the modeller with F62 and asks its version'      => ($min[1] ?? '') !== '' && isset($gate[0]) && str_contains($gate[0], 'version_compare(\\Taxmod\\WordPress\\Plugin::VERSION, self::LEAVES_MODELLER, \'>=\')'),
    'a modeller with F62 gets the mark, an older one none'           => $asks($min[1] ?? '0') && ! $asks('1.9.9'),
    'Angebot: every act button (einstellen, beenden, nachfüllen …) is marked' => str_contains($offers, "class=\"taxmod-acts\" action=\"' . esc_url(admin_url('admin-post.php')) . " . substr($mark, 0, -1) . "(\$question === '' ? '' : ' ' . ListPage::confirm(\$question))"),
    'Angebot: «Eingestellt bei …» is marked'                         => str_contains($offers, "class=\"taxmod-acts\" action=\"' . esc_url(admin_url('admin-post.php')) . " . $mark . ">'"),
    'Packen: the step form of the rows is marked'                    => str_contains($stage, "id=\"' . esc_attr(self::STEP_FORM) . '\" hidden action=\"' . esc_url(admin_url('admin-post.php')) . " . $mark . ">'"),
] as $what => $green) {
    echo ($green ? '  ok   ' : '  FAIL ') . $what . "\n";
    $red += $green ? 0 : 1;
}

echo $red === 0 ? "leaves-marks-check: green\n" : "leaves-marks-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
