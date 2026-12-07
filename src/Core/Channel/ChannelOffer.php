<?php declare(strict_types=1);

namespace TaxmodSales\Core\Channel;

/** What a channel is handed of an offer (Shop S2). */
final class ChannelOffer
{
    /** @param list<string> $images HTTPS addresses, the title picture first */
    public function __construct(
        public readonly int $record,
        public readonly string $title,
        public readonly string $text,
        public readonly int $quantity,
        public readonly float $price,
        public readonly ?float $postage,
        public readonly array $images,
        public readonly string $category,
        /** @var list<array{name: string, service: string, carrier: string, cost: float}> Stefan 07.12.: the methods offered, cheapest first */
        public readonly array $shipping = [],
    ) {
    }

    /** @return array<string, mixed> the arguments of the eBay module's filters (`taxmod_ebay_listing_prepare`) */
    public function toArgs(): array
    {
        return [
            'record'   => $this->record,
            'title'    => $this->title,
            'text'     => $this->text,
            'quantity' => $this->quantity,
            'price'    => $this->price,
            'postage'  => $this->postage,
            'images'   => $this->images,
            'category' => $this->category,
            'shipping' => $this->shipping,
        ];
    }
}
