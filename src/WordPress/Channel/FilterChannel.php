<?php declare(strict_types=1);

namespace TaxmodSales\WordPress\Channel;

use TaxmodSales\Core\Channel\Channel;
use TaxmodSales\Core\Channel\ChannelError;
use TaxmodSales\Core\Channel\ChannelOffer;

/**
 * A channel whose plugin answers through filters `<prefix>ready|check|prepare|publish|quantity|end|delete` — the way the eBay
 * module talks (wp_tax_api_ebay, `TaxEbay\WordPress\Listings`). The provider plugin needs no class of this module: it
 * registers an array (key, label, prefix, address) in `taxmod_sales_channels` (Shop S2, «modular bleiben»).
 */
final class FilterChannel implements Channel
{
    public function __construct(
        private readonly string $key,
        private readonly string $label,
        private readonly string $prefix,
        private readonly string $address = '',
    ) {
    }

    /** @param array<string, mixed> $spec `['label' => …, 'prefix' => …, 'address' => 'https://…/%s']` */
    public static function of(string $key, array $spec): ?self
    {
        $prefix = (string) ($spec['prefix'] ?? '');

        return $prefix === '' ? null : new self($key, (string) ($spec['label'] ?? $key), $prefix, (string) ($spec['address'] ?? ''));
    }

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function automatic(): bool
    {
        return true;
    }

    public function notReady(): string
    {
        if (! has_filter($this->prefix . 'prepare')) {
            /* translators: %s: the channel's name */
            return sprintf(__('%s: the channel\'s module cannot list offers yet.', 'taxmod-sales'), $this->label);
        }

        $why = apply_filters($this->prefix . 'ready', null);

        return is_string($why) ? $why : '';
    }

    public function offending(string $text): array
    {
        $found = apply_filters($this->prefix . 'check', null, ['text' => $text]);

        return is_array($found) ? array_values(array_map('strval', $found)) : [];
    }

    public function prepare(ChannelOffer $offer): array
    {
        $answer = $this->ask('prepare', $offer->toArgs());

        return ['ref' => (string) ($answer['offer_id'] ?? ''), 'category' => (string) ($answer['category'] ?? $offer->category)];
    }

    public function publish(string $ref, string $entered = ''): string
    {
        return (string) ($this->ask('publish', ['offer_id' => $ref])['listing_id'] ?? '');
    }

    public function quantity(string $ref, int $record, int $quantity): bool
    {
        if (! has_filter($this->prefix . 'quantity')) {
            return false;
        }

        $this->ask('quantity', ['offer_id' => $ref, 'record' => $record, 'quantity' => $quantity]);

        return true;
    }

    public function end(string $ref): void
    {
        $this->ask('end', ['offer_id' => $ref]);
    }

    public function withdraw(string $ref, int $record): void
    {
        $this->ask('delete', ['offer_id' => $ref, 'record' => $record]);
    }

    /**
     * Stefan 02.01.2027: a listing he made by hand at the channel, taken over for the offer; it keeps running.
     *
     * @return array{ref: string, listing: string}
     */
    public function adopt(string $listing, int $record): array
    {
        $answer = $this->ask('migrate', ['record' => $record, 'listing_id' => $listing]);

        return ['ref' => (string) ($answer['offer_id'] ?? ''), 'listing' => (string) ($answer['listing_id'] ?? $listing)];
    }

    public function listingAddress(string $listing): string
    {
        return $listing === '' || $this->address === '' ? '' : sprintf($this->address, rawurlencode($listing));
    }

    public function text(string $text): string
    {
        return $text;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function ask(string $what, array $args): array
    {
        $filter = $this->prefix . $what;

        if (! has_filter($filter)) {
            throw new ChannelError($this->notReady() ?: $filter);
        }

        $answer = apply_filters($filter, null, $args);

        if ($answer instanceof \WP_Error) {
            throw new ChannelError($answer->get_error_message());
        }

        if ($answer === null) {
            throw new ChannelError($this->notReady() ?: $filter);
        }

        return is_array($answer) ? $answer : [];
    }
}
