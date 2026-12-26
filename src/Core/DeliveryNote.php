<?php declare(strict_types=1);

namespace TaxmodSales\Core;

/**
 * Stage 1.5, Frage 10 (provisional after the recommendation «PDF über Druckdienst, Browser-Druck als Rückfall»): the A4 delivery
 * note and insert of one sale — sender, buyer, number, date, the items, a text with placeholders and a QR code. This is the
 * browser print, the fallback; the PDF over the print service follows. Nothing is stored.
 *
 * Placeholders in the texts: {number} {platform} {buyer} {date}.
 */
final class DeliveryNote
{
    /**
     * @param array{sender: string, text: string, link: string} $texts
     * @param array<int, string> $names material → its own name, for items with a material
     * @param \Closure(string): string|null $qr link → the QR code as SVG markup, or null without one
     * @param \Closure(float): string|null $number a count as the reader sees it; without one, decimal comma and no trailing zeros
     * @param array<int, string> $units material → the word of its unit (R9 2.0, B14 «Einheit an allen Mengen»); none = number only
     * @return array{title: string, sender: list<string>, buyer: string, facts: list<array{0: string, 1: string}>, items: list<array{0: string, 1: string}>, text: list<string>, link: string, qr: string}
     */
    public static function of(Sale $sale, array $texts, array $names, string $date, ?\Closure $qr = null, ?\Closure $number = null, array $units = []): array
    {
        // Design-Nachtcheck 25.12.: the page passes the one number formatter of the module pages (ListPage::number).
        $number ??= self::count(...);
        $fill = static fn (string $text): string => strtr($text, ['{number}' => $sale->number, '{platform}' => $sale->platform, '{buyer}' => $sale->buyer, '{date}' => $date]);
        $lines = static fn (string $text): array => array_values(array_filter(array_map('trim', preg_split('/\R/', $fill($text)) ?: []), static fn (string $l): bool => $l !== ''));
        $link  = trim($fill($texts['link']));

        return [
            'title'  => trim($sale->platform . ' ' . $sale->number),
            'sender' => $lines($texts['sender']),
            'buyer'  => $sale->buyer,
            'facts'  => array_values(array_filter([['number', trim($sale->number)], ['platform', trim($sale->platform)], ['date', $date]], static fn (array $f): bool => $f[1] !== '')),
            'items'  => array_map(static fn (SoldItem $item): array => [trim($number($item->count) . ' ' . ($item->material !== null ? trim((string) ($units[$item->material] ?? '')) : '')), $item->material !== null && isset($names[$item->material]) ? $names[$item->material] : $item->label], $sale->items),
            'text'   => $lines($texts['text']),
            'link'   => preg_match('#^https?://#i', $link) === 1 ? $link : '',
            'qr'     => $qr !== null && preg_match('#^https?://#i', $link) === 1 ? $qr($link) : '',
        ];
    }

    private static function count(float $count): string
    {
        return rtrim(rtrim(number_format($count, 3, ',', ''), '0'), ',');
    }
}
