<?php declare(strict_types=1);

namespace TaxmodSales\Core;

/**
 * N22 (2.0, provisional): what one sale earned — its revenue less fees, postage paid, refund and the purchase price of what
 * left the stock. Only from what the sale and its items hold; a part not known stays named in {@see $missing}.
 */
final class Profit
{
    public const FEES = 'fees';
    public const COST = 'cost';
    public const REVENUE = 'revenue';

    /** @param list<string> $missing what is not known: {@see FEES}, {@see COST}, {@see REVENUE} */
    private function __construct(
        public readonly float $revenue,
        public readonly float $fees,
        public readonly float $postage,
        public readonly float $refund,
        public readonly float $cost,
        public readonly array $missing,
    ) {
    }

    /**
     * @param array<string, float> $sale  role → amount of the sale: sale_total, sale_shipping_in, sale_postage, sale_fees, sale_refund
     * @param list<array{count: float, price: ?float, cost: ?float}> $items price and purchase price per piece
     */
    public static function of(array $sale, array $items): self
    {
        $missing = [];
        $revenue = $sale['sale_total'] ?? null;

        if ($revenue === null) {
            $prices = array_map(static fn (array $item): ?float => $item['price'] === null ? null : $item['price'] * $item['count'], $items);
            $revenue = in_array(null, $prices, true) || $prices === [] ? null : array_sum($prices) + ($sale['sale_shipping_in'] ?? 0.0);
        }

        if ($revenue === null) {
            $missing[] = self::REVENUE;
        }

        if (! isset($sale['sale_fees'])) {
            $missing[] = self::FEES;
        }

        $costs = array_map(static fn (array $item): ?float => $item['cost'] === null ? null : $item['cost'] * $item['count'], $items);

        if (in_array(null, $costs, true) || $costs === []) {
            $missing[] = self::COST;
        }

        return new self((float) $revenue, $sale['sale_fees'] ?? 0.0, $sale['sale_postage'] ?? 0.0, $sale['sale_refund'] ?? 0.0,
            (float) array_sum(array_filter($costs, static fn (?float $c): bool => $c !== null)), $missing);
    }

    /** Null while the revenue is not known: no number is better than a wrong one. */
    public function amount(): ?float
    {
        return in_array(self::REVENUE, $this->missing, true) ? null : round($this->revenue - $this->fees - $this->postage - $this->refund - $this->cost, 2);
    }
}
