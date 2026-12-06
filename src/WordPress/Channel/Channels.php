<?php declare(strict_types=1);

namespace TaxmodSales\WordPress\Channel;

use TaxmodSales\Core\Channel\Channel;
use TaxmodSales\Core\Channel\ManualChannel;

/**
 * The channels on this site (Shop S2): what the provider plugins register in `taxmod_sales_channels` — a {@see Channel} or an
 * array for a {@see FilterChannel} — and the channels without an interface he names in the offers' defaults.
 *
 * Until the eBay module registers itself, its listing filters are taken as the channel «ebay» (as before, nothing breaks).
 */
final class Channels
{
    public const FILTER = 'taxmod_sales_channels';
    public const DEFAULT = 'ebay';
    public const MANUAL_OPTION = 'taxmod_sales_manual_channels';

    /** @var array<string, Channel>|null */
    private static ?array $all = null;

    /** @return array<string, Channel> key → channel, eBay first */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }

        $registered = apply_filters(self::FILTER, []);
        $out        = [];

        foreach (is_array($registered) ? $registered : [] as $key => $spec) {
            $channel = $spec instanceof Channel ? $spec : (is_array($spec) ? FilterChannel::of((string) $key, $spec) : null);

            if ($channel !== null && $channel->key() !== '') {
                $out[$channel->key()] = $channel;
            }
        }

        if (! isset($out[self::DEFAULT]) && has_filter('taxmod_ebay_listing_prepare')) {
            $out[self::DEFAULT] = new FilterChannel(self::DEFAULT, 'eBay', 'taxmod_ebay_listing_', 'https://www.ebay.de/itm/%s');
        }

        foreach (self::manualNames() as $name) {
            $manual = ManualChannel::named($name);

            if ($manual->key() !== '' && ! isset($out[$manual->key()])) {
                $out[$manual->key()] = $manual;
            }
        }

        uksort($out, static fn (string $a, string $b): int => [$a !== self::DEFAULT, $a] <=> [$b !== self::DEFAULT, $b]);

        return self::$all = $out;
    }

    public static function get(string $key): ?Channel
    {
        return self::all()[$key] ?? null;
    }

    /**
     * The channel of a company named at the offer: matched by name, case and spaces aside («eBay» ↔ eBay). An offer without a
     * company is an eBay offer (as all before Shop S2).
     */
    public static function forCompany(string $company): ?Channel
    {
        $company = self::norm($company);

        if ($company === '') {
            return self::get(self::DEFAULT);
        }

        foreach (self::all() as $channel) {
            if (self::norm($channel->label()) === $company || $channel->key() === $company) {
                return $channel;
            }
        }

        return null;
    }

    /** @return list<string> his channels without an interface, e.g. AmiBay, Kleinanzeigen */
    public static function manualNames(): array
    {
        $stored = get_option(self::MANUAL_OPTION, null);

        if (! is_array($stored)) {
            return ['AmiBay', 'Kleinanzeigen'];
        }

        return array_values(array_filter(array_map(static fn ($n): string => trim((string) $n), $stored)));
    }

    /** @param list<string> $names */
    public static function saveManualNames(array $names): void
    {
        update_option(self::MANUAL_OPTION, array_values(array_unique(array_filter(array_map(static fn ($n): string => sanitize_text_field((string) $n), $names)))), false);
        self::$all = null;
    }

    /** For tests and after a registration changed. */
    public static function forget(): void
    {
        self::$all = null;
    }

    private static function norm(string $name): string
    {
        return strtolower((string) preg_replace('~[^A-Za-z0-9]+~', '', $name));
    }
}
