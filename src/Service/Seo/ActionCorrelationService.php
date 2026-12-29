<?php

namespace App\Service\Seo;

use App\Entity\GscProperty;
use App\Entity\OptimizationAction;
use App\Repository\GscPageMetricRepository;
use App\Repository\OptimizationActionRepository;

/**
 * Corrélation déterministe : métriques GSC avant / après une action.
 */
class ActionCorrelationService
{
    public function __construct(
        private readonly OptimizationActionRepository $actionRepository,
        private readonly GscPageMetricRepository $pageMetricRepository,
        private readonly ImpactScorer $impactScorer,
    ) {
    }

    /**
     * @return list<array{
     *     action: OptimizationAction,
     *     days: int,
     *     before: array{clicks: int, impressions: int, ctr: float, position: float},
     *     after: array{clicks: int, impressions: int, ctr: float, position: float},
     *     delta_clicks: int,
     *     delta_impressions: int,
     *     delta_ctr: float,
     *     delta_position: float,
     *     sufficient_data: bool
     * }>
     */
    /**
     * @param list<string>|null $pageHashes Filtre optionnel (ex. pages suivies)
     */
    public function correlate(GscProperty $property, int $windowDays = 28, int $limit = 15, ?array $pageHashes = null): array
    {
        $windowDays = max(7, min(60, $windowDays));
        $actions = $this->actionRepository->findDoneForCorrelation($property, max($limit, 50));
        if (null !== $pageHashes) {
            if ($pageHashes === []) {
                return [];
            }
            $allowed = array_flip($pageHashes);
            $actions = array_values(array_filter(
                $actions,
                static function (OptimizationAction $action) use ($allowed): bool {
                    $hash = $action->getPageHash() !== ''
                        ? $action->getPageHash()
                        : hash('sha256', $action->getPageUrl());

                    return isset($allowed[$hash]);
                }
            ));
            $actions = \array_slice($actions, 0, $limit);
        } else {
            $actions = \array_slice($actions, 0, $limit);
        }
        if ($actions === []) {
            return [];
        }

        $windows = [];
        foreach ($actions as $index => $action) {
            $anchor = $action->getActionDate();
            $beforeEnd = $anchor->modify('-1 day');
            $beforeStart = $beforeEnd->modify(sprintf('-%d days', $windowDays - 1));
            $afterStart = $anchor->modify('+3 days');
            $afterEnd = $afterStart->modify(sprintf('+%d days', $windowDays - 1));
            $pageHash = $action->getPageHash() !== ''
                ? $action->getPageHash()
                : hash('sha256', $action->getPageUrl());

            $windows[] = [
                'key' => 'b'.$index,
                'pageHash' => $pageHash,
                'start' => $beforeStart,
                'end' => $beforeEnd,
            ];
            $windows[] = [
                'key' => 'a'.$index,
                'pageHash' => $pageHash,
                'start' => $afterStart,
                'end' => $afterEnd,
            ];
        }

        $aggregates = $this->pageMetricRepository->aggregateForPageWindows($property, $windows);
        $empty = ['clicks' => 0, 'impressions' => 0, 'ctr' => 0.0, 'position' => 0.0];
        $results = [];

        foreach ($actions as $index => $action) {
            $before = $aggregates['b'.$index] ?? $empty;
            $after = $aggregates['a'.$index] ?? $empty;

            $sufficient = ($before['impressions'] + $after['impressions']) >= 50
                || ($before['clicks'] + $after['clicks']) >= 5;

            $results[] = [
                'action' => $action,
                'days' => $windowDays,
                'before' => $before,
                'after' => $after,
                'delta_clicks' => $after['clicks'] - $before['clicks'],
                'delta_impressions' => $after['impressions'] - $before['impressions'],
                'delta_ctr' => $after['ctr'] - $before['ctr'],
                'delta_position' => $after['position'] - $before['position'],
                'sufficient_data' => $sufficient,
            ];
        }

        return $results;
    }

    public function refreshImpactScore(OptimizationAction $action, ComparisonReport $report): void
    {
        foreach ($report->all as $row) {
            if ($row->page === $action->getPageUrl()) {
                $action->setImpactScore($this->impactScorer->score($row));

                return;
            }
        }
    }
}
