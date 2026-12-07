<?php declare(strict_types=1);

namespace TaxmodSales\Core\Channel;

/**
 * A channel without an interface (Shop S2: Kleinanzeigen, forums like AmiBay): «Vorbereiten» makes the finished text (BBCode)
 * and the task «einstellen»; he posts it by hand and enters where («Eingestellt»). When it is sold out or sold elsewhere, the
 * task «entfernen» appears; «Entfernt» ends it here. Nothing is sent anywhere.
 */
final class ManualChannel implements Channel
{
    public const REF = 'manual';

    public function __construct(private readonly string $key, private readonly string $label)
    {
    }

    /** A channel for a name he typed, e.g. «AmiBay» → key «amibay». */
    public static function named(string $label): self
    {
        $label = trim($label);
        $key   = strtolower((string) preg_replace('~[^A-Za-z0-9]+~', '-', $label));

        return new self(trim($key, '-'), $label);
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
        return false;
    }

    public function notReady(): string
    {
        return '';
    }

    public function offending(string $text): array
    {
        return [];
    }

    public function prepare(ChannelOffer $offer): array
    {
        return ['ref' => self::REF, 'category' => $offer->category];
    }

    public function publish(string $ref, string $entered = ''): string
    {
        $entered = trim($entered);

        if ($entered === '') {
            throw new ChannelError('Enter where the offer was posted (address or number).');
        }

        return $entered;
    }

    public function quantity(string $ref, int $record, int $quantity): bool
    {
        // By hand: the count at the offer changes; at zero the task «entfernen» shows.
        return true;
    }

    public function end(string $ref): void
    {
    }

    public function withdraw(string $ref, int $record): void
    {
    }

    public function listingAddress(string $listing): string
    {
        return preg_match('~^https://~i', $listing) === 1 ? $listing : '';
    }

    public function shippingPolicies(): array
    {
        return [];
    }

    public function text(string $text): string
    {
        return BBCode::of($text);
    }
}
