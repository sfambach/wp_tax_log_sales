<?php declare(strict_types=1);

namespace TaxmodSales\Core\Channel;

/**
 * A sales channel (Shop S2, Stefan 06.12.: «Kanal-Schnittstelle im Verkauf, Anbieter eigene Plugins»): the strategy the offers
 * talk to. A channel with an interface (eBay, later Hood …) lists, updates and ends by itself; a channel without one (AmiBay,
 * Kleinanzeigen, forums) gives a finished text and leaves «einstellen»/«entfernen» to him as tasks. Every step goes back (D-1611).
 *
 * A channel is told apart from the others by its key; the offer names it through its field «Kanal» (a company, D-1487).
 */
interface Channel
{
    /** e.g. «ebay», «amibay»; lower case, no spaces. */
    public function key(): string;

    /** The name shown and matched against the company at the offer, e.g. «eBay». */
    public function label(): string;

    /** True when the channel lists, updates and ends through an interface; false when he does it by hand (tasks). */
    public function automatic(): bool;

    /** '' when the channel can take offers now, else why not, fit to show. */
    public function notReady(): string;

    /** @return list<string> the parts of a text the channel would refuse (eBay: addresses, D-1690) */
    public function offending(string $text): array;

    /**
     * The offer at the channel, unpublished — or, while listed, brought up to date.
     *
     * @return array{ref: string, category: string} the channel's own number of the offer
     */
    public function prepare(ChannelOffer $offer): array;

    /** Goes live; answers the listing's number (or, by hand, what he entered). */
    public function publish(string $ref, string $entered = ''): string;

    /** The quantity on offer, after a sale elsewhere (Mehrfachangebot) or new stock; false when the channel cannot. */
    public function quantity(string $ref, int $record, int $quantity): bool;

    /** The listing ends; the offer stays prepared (D-1611). */
    public function end(string $ref): void;

    /** A prepared offer taken back; the record is a draft again (D-1611). */
    public function withdraw(string $ref, int $record): void;

    /** Where the listing can be seen, '' when unknown. A link from the logistics, never from the offer's text. */
    public function listingAddress(string $listing): string;

    /**
     * The channel's shipping policies to name at an offer (Stefan 07.12.); empty when it has none or cannot tell.
     *
     * @return list<array{name: string, services: list<string>, default: bool}>
     */
    public function shippingPolicies(): array;

    /** The offer's text as the channel takes it (eBay: the eBay module makes HTML itself; forums: BBCode). */
    public function text(string $text): string;
}
