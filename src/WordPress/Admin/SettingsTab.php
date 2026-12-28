<?php declare(strict_types=1);

namespace TaxmodSales\WordPress\Admin;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use TaxmodSales\Core\Stage;
use TaxmodSales\WordPress\Plugin;

/**
 * The module's tab of the modeller's Configuration, shown under Logistik › Einstellungen › Module (D-1741): the deadlines of the
 * cockpit tile «Outbound overdue» (2026-12-24), defaults {@see Stage::HANDOVER_DAYS} and {@see Stage::DELIVERY_DAYS}.
 */
final class SettingsTab
{
    public const SLUG = 'sales';

    /** [days until handover, days until delivered], both counted from the day of the sale. */
    public const OVERDUE_DAYS = 'taxmod_sales_overdue_days';

    /**
     * @param array<string, mixed> $tabs
     * @return array<string, mixed>
     */
    public static function register(mixed $tabs): array
    {
        return (is_array($tabs) ? $tabs : []) + [self::SLUG => [
            // Stefan 28.12.2026 (card «Ja, 6 Seiten»): «Verkauf» under Einstellungen › Prozesse.
            'title'   => __('Sale', 'taxmod-sales'),
            'process' => 'sales',
            'version' => Plugin::VERSION,
            'render'  => self::render(...),
            'save'    => self::save(...),
        ]];
    }

    /** @return array{0: int, 1: int} */
    public static function overdueDays(): array
    {
        $stored = get_option(self::OVERDUE_DAYS, []);
        $stored = is_array($stored) ? $stored : [];

        return [self::days($stored['handover'] ?? null, Stage::HANDOVER_DAYS), self::days($stored['delivery'] ?? null, Stage::DELIVERY_DAYS)];
    }

    public static function render(): string
    {
        [$handover, $delivery] = self::overdueDays();

        return Screen::title(__('Outbound overdue', 'taxmod-sales')) . ListPage::settings([
            ['label' => __('Days until handed over', 'taxmod-sales'), 'for' => 'taxmod-sales-overdue-handover',
                'control' => ListPage::field(InputKind::Number, 'taxmod_sales_overdue[handover]', (string) $handover, ['id' => 'taxmod-sales-overdue-handover', 'min' => '1', 'size' => 4]),
                'hint' => __('A sale not handed over this many days after the sale shows red in the cockpit.', 'taxmod-sales')],
            ['label' => __('Days until delivered', 'taxmod-sales'), 'for' => 'taxmod-sales-overdue-delivery',
                'control' => ListPage::field(InputKind::Number, 'taxmod_sales_overdue[delivery]', (string) $delivery, ['id' => 'taxmod-sales-overdue-delivery', 'min' => '1', 'size' => 4]),
                'hint' => __('A parcel handed over but not delivered this many days after the sale shows red in the cockpit.', 'taxmod-sales')],
        ]);
    }

    /** @param array<string, mixed> $post already unslashed by the modeller */
    public static function save(array $post): void
    {
        if (! is_array($post['taxmod_sales_overdue'] ?? null)) {
            return;
        }

        $days = $post['taxmod_sales_overdue'];
        update_option(self::OVERDUE_DAYS, [
            'handover' => self::days($days['handover'] ?? null, Stage::HANDOVER_DAYS),
            'delivery' => self::days($days['delivery'] ?? null, Stage::DELIVERY_DAYS),
        ], false);
    }

    private static function days(mixed $value, int $default): int
    {
        $days = is_numeric($value) ? (int) $value : 0;

        return $days > 0 ? $days : $default;
    }
}
