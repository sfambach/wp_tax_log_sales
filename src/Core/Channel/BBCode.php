<?php declare(strict_types=1);

namespace TaxmodSales\Core\Channel;

/**
 * The offer's text as BBCode for forums (Shop S2, AmiBay & Co.): the same rules as the eBay text — paragraphs, **bold**,
 * lines «- » as a list, «[words](https://…)» a link.
 */
final class BBCode
{
    public static function of(string $text): string
    {
        $out = [];

        foreach (preg_split('~\R{2,}~', trim($text)) ?: [] as $block) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $block)), static fn (string $l): bool => $l !== ''));

            if ($lines === []) {
                continue;
            }

            if (array_filter($lines, static fn (string $l): bool => ! str_starts_with($l, '- ')) === []) {
                $out[] = "[list]\n" . implode("\n", array_map(static fn (string $l): string => '[*]' . self::inline(substr($l, 2)), $lines)) . "\n[/list]";
            } else {
                $out[] = implode("\n", array_map(self::inline(...), $lines));
            }
        }

        return implode("\n\n", $out);
    }

    private static function inline(string $line): string
    {
        // Stefan 28.12.: «[words](https://…)» as a forum link.
        return (string) preg_replace(['~\*\*(.+?)\*\*~u', '~\[([^\]\n]+)\]\((https://[^\s)]+)\)~u'], ['[b]$1[/b]', '[url=$2]$1[/url]'], $line);
    }
}
