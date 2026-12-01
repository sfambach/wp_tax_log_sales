<?php declare(strict_types=1);

/**
 * His report 2026-12-01: a change in a sale's details under «Unterwegs» went back to «Verkäufe». A stage page hands its stage
 * to the details, the details' forms post it, and every act of the sales page returns through `back()`, which honours it.
 * Finds a break in that chain, without WordPress.
 *
 *     php scripts/dev/stage-return-check.php
 */

$admin = dirname(__DIR__, 2) . '/src/WordPress/Admin/';
$stage = (string) file_get_contents($admin . 'StagePage.php');
$sales = (string) file_get_contents($admin . 'SalesPage.php');
$red   = [];

if (! preg_match("/lazyDetails\(SalesPage::DETAILS, \[[^\]]*'stage' => \\\$this->stage/", $stage)) {
    $red[] = 'StagePage: the details do not carry the stage';
}

preg_match('/public function handle\(.*?\n    }\n/s', $sales, $handle);
$body = $handle[0] ?? '';

if ($body === '' || str_contains($body, 'self::url(') || ! str_contains($body, 'self::back(')) {
    $red[] = 'SalesPage::handle: an act returns past back()';
}

preg_match('/private function done\(.*?\n    }\n/s', $sales, $done);

if (! str_contains($done[0] ?? '', 'self::back(')) {
    $red[] = 'SalesPage::done: returns past back()';
}

if (! str_contains($sales, "name=\"stage\"") || ! str_contains($sales, "['stage' => \$stage]")) {
    $red[] = 'SalesPage: the details\' forms do not post the stage';
}

foreach ($red as $line) {
    echo 'RED  ' . $line . "\n";
}

echo $red === [] ? "GREEN acts from a stage page go back to that stage\n" : "RED\n";
exit($red === [] ? 0 : 1);
