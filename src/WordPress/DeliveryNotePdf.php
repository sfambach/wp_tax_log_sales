<?php declare(strict_types=1);

namespace TaxmodSales\WordPress;

/**
 * N15 (2.0, provisional): the A4 delivery note as a PDF, drawn with the label module's PDF writer and QR code — so the print
 * service can print it like a label. Without the label module there is no PDF.
 */
final class DeliveryNotePdf
{
    public static function available(): bool
    {
        return class_exists(\TaxmodLabel\Core\Pdf\PdfDocument::class);
    }

    /**
     * @param array{title: string, sender: list<string>, buyer: string, facts: list<array{0: string, 1: string}>, items: list<array{0: string, 1: string}>, text: list<string>, link: string, qr: string} $note
     * @param array<string, string> $facts fact key → its word
     */
    public static function render(array $note, array $facts, string $heading, string $qty, string $item): string
    {
        $pdf = new \TaxmodLabel\Core\Pdf\PdfDocument();
        $pdf->addPage(210.0, 297.0);
        $y = 25.0;

        foreach ($note['sender'] as $i => $line) {
            $pdf->text(20.0, $y, $line, $i === 0 ? 11.0 : 9.0, $i === 0);
            $y += 5.0;
        }

        $pdf->text(20.0, $y + 8.0, $note['buyer'], 11.0);
        $factY = 25.0;

        foreach ($note['facts'] as [$key, $value]) {
            $pdf->text(130.0, $factY, ($facts[$key] ?? $key) . ':', 9.0, true);
            $pdf->text(155.0, $factY, $value, 9.0);
            $factY += 5.0;
        }

        $y = max($y + 25.0, $factY + 15.0);
        $pdf->text(20.0, $y, $heading, 16.0, true);
        $y += 10.0;
        $pdf->text(20.0, $y, $qty, 9.0, true);
        $pdf->text(40.0, $y, $item, 9.0, true);
        $pdf->rectangles([[20.0, $y + 1.5, 170.0, 0.3]]);
        $y += 7.0;

        foreach ($note['items'] as [$count, $name]) {
            $pdf->text(20.0, $y, $count, 10.0);

            foreach (self::wrap($name, 85) as $line) {
                $pdf->text(40.0, $y, $line, 10.0);
                $y += 5.5;
            }

            $y += 1.0;
        }

        $y = max($y + 10.0, 230.0);

        foreach ($note['text'] as $paragraph) {
            foreach (self::wrap($paragraph, 70) as $line) {
                $pdf->text(20.0, $y, $line, 9.0);
                $y += 4.5;
            }
        }

        if ($note['link'] !== '' && class_exists(\TaxmodLabel\Core\Code\QrCode::class)) {
            $code   = \TaxmodLabel\Core\Code\QrCode::encode($note['link']);
            $module = 30.0 / max(1, $code->size());
            $boxes  = [];

            for ($row = 0; $row < $code->size(); $row++) {
                for ($column = 0; $column < $code->size(); $column++) {
                    if ($code->isDark($column, $row)) {
                        $boxes[] = [160.0 + $column * $module, 230.0 + $row * $module, $module, $module];
                    }
                }
            }

            $pdf->rectangles($boxes);
            $pdf->text(150.0, 266.0, $note['link'], 7.0);
        }

        return $pdf->render();
    }

    /** @return list<string> */
    private static function wrap(string $text, int $width): array
    {
        return explode("\n", wordwrap($text, $width, "\n", true)) ?: [''];
    }
}
