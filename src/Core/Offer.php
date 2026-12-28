<?php declare(strict_types=1);

namespace TaxmodSales\Core;

/**
 * One offer (INF-074, D-976 V3): a material offered at a price on a channel (Shop S2: the field «Kanal», a company; none = eBay). Its state follows from what eBay
 * answered, so there is no field to keep in step: no eBay offer yet → Entwurf, an unpublished offer → Vorbereitet, a listing
 * → Eingestellt. Each step goes back (D-1611): Beenden → Vorbereitet, Zurücknehmen → Entwurf.
 */
final class Offer
{
    public const DRAFT = 'draft';
    public const PREPARED = 'prepared';
    public const LISTED = 'listed';

    /** @var list<string> in the order of the process */
    public const STATES = [self::DRAFT, self::PREPARED, self::LISTED];

    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly ?int $material,
        public readonly float $count,
        public readonly ?float $price,
        public readonly ?float $postage,
        public readonly string $text,
        public readonly string $category,
        public readonly string $ebayOffer,
        public readonly string $listing,
        public readonly ?int $company = null,
        /** Stefan 07.12.: the shipping methods offered (records of «Versandarten»), preselected by the shipping rules. */
        public readonly array $methods = [],
        /**
         * Stefan 28.12. (Mehrfachangebot): the offer this one is a platform row of — material, quantity, text, postage and
         * methods come from there, the price too unless the row has its own. Null for an offer of its own (the head).
         */
        public readonly ?int $main = null,
        /** Whether the price is the row's own (a platform row with a price differing from the head's). */
        public readonly bool $ownPrice = true,
        /** Manual platforms: the quantity he last set there by hand; null when not known (then no task «Menge anpassen»). */
        public readonly ?float $shown = null,
        /** Stefan 28.12. (card): at most this many pieces shown on the platform; null = all that is free. */
        public readonly ?float $cap = null,
    ) {
    }

    /** The offer whose quantity, reservation and text this one shares: its head, or itself. */
    public function head(): int
    {
        return $this->main ?? $this->id;
    }

    public function state(): string
    {
        return match (true) {
            $this->listing !== ''   => self::LISTED,
            $this->ebayOffer !== '' => self::PREPARED,
            default                 => self::DRAFT,
        };
    }

    /** What is missing before eBay can be asked; empty when it can. */
    public function missing(): array
    {
        return array_values(array_filter([
            $this->title === '' ? 'title' : '',
            $this->material === null ? 'material' : '',
            $this->count < 1 ? 'count' : '',
            $this->price === null || $this->price <= 0 ? 'price' : '',
            trim($this->text) === '' ? 'text' : '',
        ]));
    }

    /** Whether it runs or is made ready at its channel — what the quantity check (Shop S2) looks after. */
    public function isOut(): bool
    {
        return $this->state() !== self::DRAFT;
    }

    /** eBay's address of the listing; a link from the logistics, never from the offer's text (D-1690). */
    public function listingAddress(): string
    {
        return $this->listing === '' ? '' : 'https://www.ebay.de/itm/' . rawurlencode($this->listing);
    }
}
