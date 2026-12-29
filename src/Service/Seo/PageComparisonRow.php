<?php

namespace App\Service\Seo;

final class PageComparisonRow
{
    public function __construct(
        public readonly string $page,
        public readonly int $clicksCurrent,
        public readonly int $clicksPrevious,
        public readonly int $impressionsCurrent,
        public readonly int $impressionsPrevious,
        public readonly float $ctrCurrent,
        public readonly float $ctrPrevious,
        public readonly float $positionCurrent,
        public readonly float $positionPrevious,
    ) {
    }

    public function deltaClicks(): int
    {
        return $this->clicksCurrent - $this->clicksPrevious;
    }

    public function deltaImpressions(): int
    {
        return $this->impressionsCurrent - $this->impressionsPrevious;
    }

    public function deltaCtr(): float
    {
        return $this->ctrCurrent - $this->ctrPrevious;
    }

    public function deltaPosition(): float
    {
        // Négatif = amélioration (meilleure position)
        return $this->positionCurrent - $this->positionPrevious;
    }
}
