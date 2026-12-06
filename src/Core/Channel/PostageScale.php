<?php declare(strict_types=1);

namespace TaxmodSales\Core\Channel;

/**
 * The postage scale (Shop-Konzept «Versandstaffel», Stefan): a base for the first article, a step for each further one, and a
 * cap — 2,90 € / +0,30 € / max. 5,90 €. The same rule goes to eBay as its combined shipping («Kombiversand»).
 */
final class PostageScale
{
    public function __construct(public readonly float $base, public readonly float $step, public readonly float $cap)
    {
    }

    public function forArticles(int $articles): float
    {
        if ($articles <= 0) {
            return 0.0;
        }

        $sum = $this->base + ($articles - 1) * max(0.0, $this->step);

        return round($this->cap > 0 ? min($sum, max($this->cap, $this->base)) : $sum, 2);
    }
}
