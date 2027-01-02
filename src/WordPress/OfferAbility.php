<?php declare(strict_types=1);

namespace TaxmodSales\WordPress;

/**
 * 01.01.2027 (Stefan: «du kannst es ruhig einstellen … wir wollen die ja auch vorantreiben»): an offer's way to its channel
 * over the connector — the same service calls as the offers page's «Vorbereiten» and «Einstellen», nothing of its own.
 * do=check reads only; prepare creates it unpublished at the channel; publish lists it.
 */
final class OfferAbility
{
    public const NAME = 'taxmod-sales/offer-channel';

    public function register(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        wp_register_ability(self::NAME, [
            'label'               => __('Offer to its channel', 'taxmod-sales'),
            'description'         => 'An offer (record of «Angebote») on its way to its platform, as the offers page does it. do=check (default) reads only: state (draft/prepared/listed), what is missing, why the platform is not ready, quantity, price, postage, shipping methods with today\'s price, image addresses. do=create with material (and optionally price and methods, records of «Versandarten») makes a draft offer as the page\'s «Anlegen» does, its text filled from them, and answers its check. do=refill fills the text again from the standard texts and the offer as it stands (the page\'s «Text neu füllen»; a text changed by hand is lost), the postage following its methods. do=prepare creates or updates it unpublished at the platform (eBay: inventory item + offer) and stores eBay\'s offer id. do=publish lists a prepared offer and answers the listing address. do=adopt with listing (eBay item number) takes over a listing he made by hand for a draft offer: eBay gets the SKU taxmod-<offer> and migrates it into the Inventory API, it keeps running, its quantity is then set from stock and quota. Refusals come back with the platform\'s own words. publish lists publicly at eBay: only where the owner has allowed listing (Stefan 01.01.2027), one offer first, its eBay page checked before more.',
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'offer'    => ['type' => 'integer', 'minimum' => 1, 'description' => 'the offer; not with do=create'],
                    'material' => ['type' => 'integer', 'minimum' => 1, 'description' => 'do=create: the material offered'],
                    'price'    => ['type' => 'number', 'exclusiveMinimum' => 0, 'description' => 'do=create: price per piece instead of the suggested one (e.g. the price a listing made by hand already has)'],
                    'methods'  => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'description' => 'do=create: the shipping methods (records of «Versandarten») instead of what the rules propose'],
                    'listing' => ['type' => 'string', 'description' => 'do=adopt: the eBay item number of a listing made by hand'],
                    'do'    => ['type' => 'string', 'enum' => ['check', 'create', 'refill', 'prepare', 'publish', 'adopt'], 'default' => 'check'],
                ],
                'additionalProperties' => false,
            ],
            // mixed: the Abilities API hands the input untyped (null without input), checked below.
            'execute_callback'    => static function (mixed $input = null): mixed {
                $input = is_array($input) ? $input : [];
                $id    = (int) ($input['offer'] ?? 0);

                try {
                    $service = new OfferService();

                    if (($input['do'] ?? '') === 'create') {
                        $price   = isset($input['price']) ? (float) $input['price'] : null;
                        $methods = array_values(array_filter(array_map('intval', is_array($input['methods'] ?? null) ? $input['methods'] : []), static fn (int $m): bool => $m > 0));
                        $id      = $service->createWith((int) ($input['material'] ?? 0), $price, $methods);
                    }

                    match ((string) ($input['do'] ?? 'check')) {
                        'refill'  => $service->refill($id),
                        'prepare' => $service->prepare($id),
                        'publish' => $service->publish($id),
                        'adopt'   => $service->adopt($id, (string) ($input['listing'] ?? '')),
                        default   => null,
                    };

                    return (new OfferService())->channelCheck($id);
                } catch (\RuntimeException $e) {
                    // SalesError and the channel's refusals; a TypeError or Error is a bug and goes through (CD-10).
                    return new \WP_Error('taxmod_sales_refused', $e->getMessage());
                }
            },
            // mixed: as above, the API hands the input untyped.
            'permission_callback' => static fn (mixed $input = null): bool => current_user_can(SalesRights::SELL)
                && (! is_array($input) || ($input['do'] ?? 'check') === 'check' || current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false]],
        ]);
    }
}
