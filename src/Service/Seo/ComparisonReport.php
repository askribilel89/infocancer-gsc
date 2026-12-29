<?php

namespace App\Service\Seo;

final class ComparisonReport
{
    /**
     * @param list<PageComparisonRow> $all
     * @param list<PageComparisonRow> $winners
     * @param list<PageComparisonRow> $losers
     * @param list<PageComparisonRow> $opportunities
     * @param list<PageComparisonRow> $toConsolidate
     * @param list<array{row: PageComparisonRow, score: float}> $impactRanked
     */
    public function __construct(
        public readonly ComparisonPeriod $period,
        public readonly array $all,
        public readonly array $winners,
        public readonly array $losers,
        public readonly array $opportunities,
        public readonly array $toConsolidate,
        public readonly array $impactRanked,
        public readonly int $totalClicksCurrent,
        public readonly int $totalClicksPrevious,
        public readonly int $totalImpressionsCurrent,
        public readonly int $totalImpressionsPrevious,
        public readonly float $avgCtrCurrent,
        public readonly float $avgCtrPrevious,
        public readonly float $avgPositionCurrent,
        public readonly float $avgPositionPrevious,
        public readonly ?string $device,
        public readonly ?string $urlPrefix,
        public readonly ?string $section = null,
        public readonly ?string $template = null,
    ) {
    }

    public function deltaClicks(): int
    {
        return $this->totalClicksCurrent - $this->totalClicksPrevious;
    }

    public function deltaImpressions(): int
    {
        return $this->totalImpressionsCurrent - $this->totalImpressionsPrevious;
    }
}
