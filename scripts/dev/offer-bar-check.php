<?php declare(strict_types=1);

/**
 * Stefan 22.12. (offer 130083, «Fällt dir was an den Knöpfen und an den Speicherknopf auf?»): the offer's bar is built like the
 * Wareneingang's — «Speichern» is the renderer's save button (Control::saving: the diskette alone, grey until its form changed), what
 * an act did is said in the message field (never an `inline` success bar), and an empty «Kanal» is named as the default in the head.
 *
 *     php scripts/dev/offer-bar-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$root = dirname(__DIR__, 2) . '/src/WordPress/Admin/';
$red  = 0;

function holds(string $what, bool $holds): int
{
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . "\n";

    return $holds ? 0 : 1;
}

$offers = (string) file_get_contents($root . 'OffersPage.php');
$red   += holds('the offer editor saves with Control::saving, for its form', str_contains($offers, "Control::saving('submit', '1', __('Save', 'taxmod-sales'), __('Save', 'taxmod-sales'), form: \$form)"));
$red   += holds('the defaults form saves with Control::saving', substr_count($offers, 'Control::saving(') === 2);
$red   += holds('no «Save» is an ordinary button with the saved icon', preg_match("/ListPage::button\\(__\\('Save|'saved'\\)/", $offers) === 0);
$red   += holds('an empty channel is named as the default in the head', str_contains($offers, "(default, field «Channel» empty)"));

foreach (glob($root . '*.php') ?: [] as $file) {
    $red += holds(basename($file) . ': no success message as an inline bar', ! str_contains((string) file_get_contents($file), 'notice-success inline'));
}

echo $red === 0 ? "offer-bar-check: green\n" : "offer-bar-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
