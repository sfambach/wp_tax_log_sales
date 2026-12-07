<?php declare(strict_types=1);

namespace TaxmodSales\Core;

/**
 * The text of an offer from his standard texts and the facts of the offer (verkauf.md §5, his rules 2026-12-04): the blocks
 * in their order, each placeholder `{name}` filled; a line whose placeholder has no value is left out, so a missing post or
 * repository leaves no gap. The text stays editable at the offer — the blocks are only the proposal.
 *
 * His rules: name the real costs and the profit openly; «selbst aufgebaut, funktioniert» instead of a promise; a tinkering
 * project, not a product; a short, friendly close (private sale, no warranty); no link (eBay), but the project's name on
 * GitHub and the blog as words to search for, the instructions on the insert with a QR code (D-1690).
 */
final class OfferText
{
    /** The placeholders a block may use, for the hint beside the blocks. */
    public const PLACEHOLDERS = ['titel', 'beschreibung', 'projekt', 'github', 'anzahl', 'preis', 'porto', 'material', 'verpackung', 'verbrauch', 'verbrauch_inhalt', 'gewinn', 'versandarten'];

    /**
     * Stefan 05.12. (card «Kosten + Aufschlag, auf ,90»): the price a new offer proposes — landed cost per piece, packing and a
     * fixed markup, rounded up to the next ,90. Null without a landed cost: then the price is typed by hand. Stefan 06.12.: the
     * flat consumables per solder joint of a built board (frozen in its calculation) join the cost.
     */
    public static function suggestedPrice(?float $cost, float $packing, float $markup, float $consumables = 0.0): ?float
    {
        if ($cost === null || $cost <= 0) {
            return null;
        }

        $sum   = round($cost + max(0.0, $packing) + max(0.0, $markup) + max(0.0, $consumables), 2);
        $euros = floor($sum);

        return $sum <= $euros + 0.90 ? $euros + 0.90 : $euros + 1.90;
    }

    /**
     * @param list<string>          $blocks
     * @param array<string, string> $values placeholder → text, '' when unknown
     */
    public static function compose(array $blocks, array $values): string
    {
        $out = [];

        foreach ($blocks as $block) {
            $lines = [];

            foreach (preg_split('~\R~', trim($block)) ?: [] as $line) {
                $empty = false;
                $line  = (string) preg_replace_callback('~\{([a-z_]+)\}~', static function (array $m) use ($values, &$empty): string {
                    $value = trim($values[$m[1]] ?? '');
                    $empty = $empty || $value === '';

                    return $value;
                }, $line);

                if (! $empty) {
                    $lines[] = rtrim($line);
                }
            }

            $text = trim(implode("\n", $lines));

            if ($text !== '') {
                $out[] = $text;
            }
        }

        return implode("\n\n", $out);
    }

    /**
     * The facts as text: euro with a comma, the profit what is left of the price after the board, the packing and the
     * consumables (Stefan 06.12.: solder, flux, power … flat per solder joint; none for a bought item, so its line drops out).
     *
     * @return array<string, string>
     */
    public static function values(string $title, string $description, string $project, string $repository, float $count, ?float $price, ?float $postage, ?float $material, ?float $packing, ?float $consumables = null, string $contents = '', string $methods = ''): array
    {
        $euro   = static fn (?float $v): string => $v === null ? '' : number_format($v, 2, ',', '.') . ' €';
        $use    = $consumables !== null && $consumables > 0 ? $consumables : null;
        $profit = $price !== null && $material !== null ? $price - $material - ($packing ?? 0.0) - ($use ?? 0.0) : null;

        return [
            'titel'        => $title,
            'beschreibung' => $description,
            'projekt'      => $project,
            'github'       => self::repository($repository),
            'anzahl'       => $count > 0 ? (string) (int) round($count) : '',
            'preis'        => $euro($price),
            'porto'        => $euro($postage),
            'material'     => $euro($material),
            'verpackung'   => $euro($packing),
            'verbrauch'    => $euro($use),
            'verbrauch_inhalt' => $use === null ? '' : trim($contents),
            'gewinn'       => $euro($profit),
            'versandarten' => $methods,
        ];
    }

    /**
     * Stefan 07.12.: the methods offered as one line, «Großbrief 1,80 € · DHL Paket 6,19 €»; a method without a price by name only.
     *
     * @param list<array{name: string, cost: ?float}> $methods
     */
    public static function methods(array $methods): string
    {
        return implode(' · ', array_map(static fn (array $m): string => $m['name'] . ($m['cost'] === null ? '' : ' ' . number_format($m['cost'], 2, ',', '.') . ' €'), $methods));
    }

    /** «https://github.com/necroware/voltage-blaster» → «necroware/voltage-blaster»: the name, never the address (eBay). */
    public static function repository(string $repository): string
    {
        $repository = trim($repository);

        if (preg_match('~github\.com/([^/\s]+/[^/\s#?]+)~i', $repository, $m) === 1) {
            return preg_replace('~\.git$~', '', $m[1]) ?? $m[1];
        }

        return preg_match('~^[\w.-]+/[\w.-]+$~', $repository) === 1 ? $repository : '';
    }

    /** A post's words for an offer: no tags, no shortcodes, no addresses, at most `$words` words. */
    public static function excerpt(string $html, int $words = 60): string
    {
        $text = html_entity_decode(strip_tags((string) preg_replace(['~\[(\w+)[^\]]*\].*?\[/\1\]~s', '~\[[^\]]*\]~', '~<(script|style)[^>]*>.*?</\1>~is'], ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace(['~https?://\S+~i', '~\bwww\.\S+~i', '~\S+\.(?:com|net|org|de|io)\b\S*~i'], '', $text);
        $all  = preg_split('~\s+~u', trim($text)) ?: [];

        return implode(' ', array_slice($all, 0, $words)) . (count($all) > $words ? ' …' : '');
    }

    /**
     * His standard texts as he approved them on 2026-12-04 («fast wie von mir geschrieben»), the first blocks of a new model —
     * from then on his to change in «Angebotsbausteine».
     *
     * @return list<array{0: string, 1: string}> name, text
     */
    public static function defaults(): array
    {
        return [
            ['Einleitung', "**{titel}**\n\n{beschreibung}"],
            ['Zustand', 'Ich habe die Platine selbst aufgebaut, sie funktioniert.'],
            ['Lieferumfang', "**Lieferumfang:** 1 × {titel}.\nIm Paket liegt ein Zettel mit QR-Code zur Bauanleitung."],
            ['Fundstelle', "**Wo finde ich mehr?** Das Projekt heißt «{projekt}».\nAuf GitHub heißt es «{github}».\nMeine Bauanleitung mit Bildern findest du mit der Suche nach «{projekt}» und «Stefan's WebBlog»."],
            ['Kosten', "**Was kostet was? Ehrlich aufgeschlüsselt:**\n- Material (anteilig inkl. Versand und Zoll): {material}\n- Verpackung und Beileger: ca. {verpackung}\n- Verbrauchsmaterial ({verbrauch_inhalt}), pauschal je Lötstelle: ca. {verbrauch}\n- Mein Gewinn: ca. {gewinn}\n- Versand zu dir: {porto} (reine Portokosten)"],
            ['Bastelprojekt', '**Bastelprojekt, kein fertiges Produkt.** Du brauchst einen Lötkolben und etwas Erfahrung. Wenn du dir unsicher bist, lieber nicht bieten – wer sich vorher kurz einliest, schafft das aber gut.'],
            ['Versand', "**Versand:** Du wählst: {versandarten}.\nBrief ohne Sendungsverfolgung: Ab der Übergabe an die Post trägst du das Versandrisiko (Privatverkauf). Geht er verloren, erstattet die Post nichts.\nBei mehreren Artikeln fasse ich den Versand zusammen."],
            ['Schluss', "Privatverkauf, keine Garantie oder Rücknahme. Gibt es ein Problem, schreib mir einfach – ich helfe gern.\n\nViel Spaß beim Basteln!"],
        ];
    }
}
