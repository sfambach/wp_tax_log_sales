<?php declare(strict_types=1);

namespace TaxmodSales\Core;

/**
 * D-1618: one line of a sale's packaging — a material of the branch «Verpackung» and how many, chosen at «Packen».
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1618
 */
final class PackingLine
{
    public function __construct(
        public readonly int $id,
        public readonly int $material,
        public readonly float $count,
    ) {
    }
}
