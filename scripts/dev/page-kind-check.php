<?php declare(strict_types=1);

/**
 * Stefan 21.12. «same look = same building block» (G23, G17): every sales page is the modeller's page kind Screen::list, none is
 * put together from ListPage::page; the list «Ready for the shop» stands under the one bar like every other list.
 *
 *     php scripts/dev/page-kind-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$root = dirname(__DIR__, 2) . '/src/WordPress/Admin/';
$red  = 0;

foreach (['RecordedPage', 'SalesPage', 'OffersPage', 'StagePage'] as $page) {
    $code  = (string) file_get_contents($root . $page . '.php');
    $holds = ! str_contains($code, 'ListPage::page(') && str_contains($code, 'Screen::list(');
    echo ($holds ? 'ok   ' : 'FAIL ') . $page . " is Screen::list\n";
    $red += $holds ? 0 : 1;
}

$offers = (string) file_get_contents($root . 'OffersPage.php');
$holds  = str_contains($offers, "return Bar::list('') . Table::list([");
echo ($holds ? 'ok   ' : 'FAIL ') . "«Ready for the shop» stands under the bar\n";
$red += $holds ? 0 : 1;

echo $red === 0 ? "page-kind-check: green\n" : "page-kind-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
