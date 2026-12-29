<?php declare(strict_types=1);

namespace TaxmodSales\Core;

/**
 * Why the sales module refused, with a reason key the boundary turns into a sentence.
 */
final class SalesError extends \RuntimeException
{
    private function __construct(public readonly string $reason, public readonly string $detail, string $message)
    {
        parent::__construct($message);
    }

    public static function fromModel(string $message): self
    {
        return new self('model', $message, $message);
    }

    public static function fromStock(string $message): self
    {
        return new self('stock', $message, $message);
    }

    /** Stage 1.5: «Verkauf von Hand» without channel, article, count or date. */
    public static function manualIncomplete(): self
    {
        return new self('manual_incomplete', '', 'A sale by hand needs a channel, the article, a count above 0 and the date.');
    }

    /** Stage 1.5: only a sale entered by hand and not booked is removed. */
    public static function notRemovable(string $sale): self
    {
        return new self('not_removable', $sale, 'Sale ' . $sale . ' was not entered by hand or is booked; it is not removed.');
    }

    public static function noSuchSale(int $sale): self
    {
        return new self('no_such_sale', (string) $sale, 'There is no sale ' . $sale . '.');
    }

    /** Nacht-Review 12.12., A12: a bulk action over «Alle» meets a sale in another state — refused with the state as reason. */
    public static function saleState(string $state): self
    {
        return new self('sale_state', $state, sprintf('Not possible while the sale is «%s».', $state));
    }

    public static function noMaterial(string $item): self
    {
        return new self('no_material', $item, 'The sold item «' . $item . '» has no material yet.');
    }

    public static function severalArticles(string $sale): self
    {
        return new self('several_articles', $sale, 'Sale ' . $sale . ' has several different articles without a material; assign them one by one.');
    }

    public static function nothingChosen(): self
    {
        return new self('nothing_chosen', '', 'No material was chosen.');
    }

    public static function nothingToAssign(): self
    {
        return new self('nothing_to_assign', '', 'None of the ticked sales has an item without a material.');
    }

    public static function noStockModule(): self
    {
        return new self('no_stock', '', 'Taxmod Stock does not offer the bookings a sale needs.');
    }

    public static function noStageField(): self
    {
        return new self('no_stage', '', 'The model has no field «Stufe» with its stages yet (D-1528).');
    }

    public static function notEnoughStock(string $item, float $missing): self
    {
        return new self('not_enough_stock', $item, 'Not enough free stock for «' . $item . '»: ' . $missing . ' missing.');
    }

    /** Stefan 20.12.2026: a sale from that day on sells only what lies in stock. */
    public static function noStockToSell(string $item, float $missing): self
    {
        return new self('no_stock_to_sell', $item, 'No stock for «' . $item . '»: ' . $missing . ' missing; book it in first.');
    }

    public static function noOutboundPlace(): self
    {
        return new self('no_outbound_place', '', 'There is no place with the function «Warenausgang» yet (D-1528).');
    }

    public static function noPackingModel(): self
    {
        return new self('no_packing_model', '', 'The model has no packaging at the sale yet (D-1618).');
    }

    public static function noPackingMaterial(): self
    {
        return new self('no_packing_material', '', 'No packaging material chosen.');
    }

    /** Ablauf-Test VK06: a sale booked out already takes no more packaging — its goods issue went without it. */
    public static function packedAfterBooking(string $sale): self
    {
        return new self('packed_after_booking', $sale, 'Sale ' . $sale . ' is booked out already; undo its booking first, then pack.');
    }

    public static function notPackable(string $sale): self
    {
        return new self('not_packable', $sale, 'Sale ' . $sale . ' is not at «Packen».');
    }

    public static function noOfferModel(): self
    {
        return new self('no_offer_model', '', 'The model has no offers yet (INF-074): the nodes «Angebote» and «Angebotsbausteine» are missing.');
    }

    public static function noSuchOffer(int $offer): self
    {
        return new self('no_such_offer', (string) $offer, sprintf('Offer %d does not exist.', $offer));
    }

    public static function offerIncomplete(string $missing): self
    {
        return new self('offer_incomplete', $missing, sprintf('The offer lacks: %s.', $missing));
    }

    /** 29.12. (Angebot 147961): a shipping method without a price never goes to the channel as 0,00 € — only a price entered as 0 does. */
    public static function shippingWithoutPrice(string $methods): self
    {
        return new self('shipping_without_price', $methods, sprintf('These shipping methods have no price: %s.', $methods));
    }

    public static function offerState(string $state): self
    {
        return new self('offer_state', $state, sprintf('Not possible while the offer is «%s».', $state));
    }

    public static function fromChannel(string $message): self
    {
        return new self('channel', '', $message);
    }

    public static function noChannel(): self
    {
        return new self('no_channel', '', 'The eBay module (wp_tax_api_ebay) does not offer listing yet.');
    }

    public static function unknownChannel(string $company): self
    {
        return new self('unknown_channel', $company, sprintf('No channel answers for «%s» (Shop S2): its plugin is not active, or name it among the channels without an interface.', $company));
    }

    /** Stefan 28.12. (Mehrfachangebot): the offer still has platform rows; they go first. */
    public static function hasPlatforms(): self
    {
        return new self('has_platforms', '', 'The offer still has further platforms; delete them first.');
    }

    public static function platformTwice(): self
    {
        return new self('platform_twice', '', 'The offer already runs on this platform.');
    }
}
