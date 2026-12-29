<?php

namespace App\Service\Seo;

/**
 * Scoring d’impact déterministe (sans IA).
 */
class ImpactScorer
{
    public function score(PageComparisonRow $row): float
    {
        $impressions = max(0, $row->impressionsCurrent);
        $deltaClicks = $row->deltaClicks();
        $ctrGap = max(0.0, 0.05 - $row->ctrCurrent); // écart vs CTR 5 %
        $positionBonus = 0.0;

        if ($row->positionCurrent >= 8 && $row->positionCurrent <= 20) {
            $positionBonus = (20 - $row->positionCurrent) * 8;
        } elseif ($row->positionCurrent > 0 && $row->positionCurrent <= 5) {
            $positionBonus = 15; // pages à protéger
        }

        $opportunity = $impressions * $ctrGap * 100;
        $momentum = abs($deltaClicks) * 4;

        return round($opportunity + $momentum + $positionBonus + ($impressions / 50), 2);
    }

    /**
     * @param list<PageComparisonRow> $rows
     *
     * @return list<array{row: PageComparisonRow, score: float}>
     */
    public function rank(array $rows, int $limit = 30): array
    {
        $scored = [];
        foreach ($rows as $row) {
            $scored[] = [
                'row' => $row,
                'score' => $this->score($row),
            ];
        }

        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return \array_slice($scored, 0, $limit);
    }
}
