<?php

namespace App\Service\Seo;

use App\Entity\GscProperty;
use App\Entity\OptimizationAction;
use App\Entity\PageSeoSignal;
use App\Repository\OptimizationActionRepository;
use App\Repository\PageSeoSignalRepository;

/**
 * Freins structurels récurrents (signaux + opportunités GSC + absence d’actions).
 */
class StructuralFrictionService
{
    public function __construct(
        private readonly PageSeoSignalRepository $signalRepository,
        private readonly OptimizationActionRepository $actionRepository,
        private readonly SiteTaxonomyService $taxonomy,
        private readonly ImpactScorer $impactScorer,
    ) {
    }

    /**
     * @param list<string>|null $pageHashes
     *
     * @return array{
     *     freins: list<array{code: string, label: string, count: int}>,
     *     by_section: list<array{section: string, opportunities: int, score: float}>,
     *     uncovered_opportunities: list<array{url: string, score: float, missing_levers: list<string>}>,
     *     coverage: array{faq: int, title: int, meta: int, maillage: int, total: int, errors: int},
     *     actions_by_type: list<array{type: string, label: string, count: int}>
     * }
     */
    public function build(GscProperty $property, ComparisonReport $report, ?array $pageHashes = null): array
    {
        $signals = $this->signalRepository->findLatestForProperty($property, 200, $pageHashes);
        $freinCounts = [
            'faq_manquante' => 0,
            'title_faible' => 0,
            'meta_faible' => 0,
            'maillage_faible' => 0,
            'scan_error' => 0,
        ];
        $coverage = [
            'faq' => 0,
            'title' => 0,
            'meta' => 0,
            'maillage' => 0,
            'total' => \count($signals),
            'errors' => 0,
        ];
        $signalsByUrl = [];

        foreach ($signals as $signal) {
            $signalsByUrl[$signal->getPageUrl()] = $signal;
            foreach ($signal->freins() as $code) {
                if (isset($freinCounts[$code])) {
                    ++$freinCounts[$code];
                }
            }
            if (!$signal->isSuccessful()) {
                ++$coverage['errors'];
                continue;
            }
            if ($signal->hasFaqSchema()) {
                ++$coverage['faq'];
            }
            if ($signal->hasTitle()) {
                ++$coverage['title'];
            }
            if ($signal->hasMetaDescription()) {
                ++$coverage['meta'];
            }
            if ($signal->getInternalLinkCount() >= 3) {
                ++$coverage['maillage'];
            }
        }

        $labels = [
            'faq_manquante' => 'FAQ / schema manquant',
            'title_faible' => 'Title absent ou hors normes',
            'meta_faible' => 'Meta description absente ou hors normes',
            'maillage_faible' => 'Maillage interne faible (< 3 liens)',
            'scan_error' => 'Erreur de scan',
        ];

        $freins = [];
        foreach ($freinCounts as $code => $count) {
            if ($count > 0) {
                $freins[] = [
                    'code' => $code,
                    'label' => $labels[$code] ?? $code,
                    'count' => $count,
                ];
            }
        }
        usort($freins, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        $bySection = [];
        foreach ($report->opportunities as $row) {
            $section = $this->taxonomy->sectionFromUrl($row->page);
            if (!isset($bySection[$section])) {
                $bySection[$section] = ['section' => $section, 'opportunities' => 0, 'score' => 0.0];
            }
            ++$bySection[$section]['opportunities'];
            $bySection[$section]['score'] += $this->impactScorer->score($row);
        }
        $bySection = array_values($bySection);
        usort($bySection, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        $actions = $this->actionRepository->findFiltered($property, null, null, null, null, 200, $pageHashes);
        $actedUrls = [];
        foreach ($actions as $action) {
            if (OptimizationAction::STATUS_CANCELLED === $action->getStatus()) {
                continue;
            }
            $actedUrls[$action->getPageUrl()][$action->getType()] = true;
        }

        $uncovered = [];
        foreach (\array_slice($report->opportunities, 0, 40) as $row) {
            $missing = $this->missingLevers($row->page, $actedUrls[$row->page] ?? [], $signalsByUrl[$row->page] ?? null);
            if ($missing === []) {
                continue;
            }
            $uncovered[] = [
                'url' => $row->page,
                'score' => $this->impactScorer->score($row),
                'missing_levers' => $missing,
            ];
        }
        usort($uncovered, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        $actionsByType = [];
        foreach ($this->actionRepository->countByType($property, $pageHashes) as $row) {
            $type = (string) $row['type'];
            $actionsByType[] = [
                'type' => $type,
                'label' => OptimizationAction::TYPES[$type] ?? $type,
                'count' => (int) $row['cnt'],
            ];
        }

        return [
            'freins' => $freins,
            'by_section' => \array_slice($bySection, 0, 15),
            'uncovered_opportunities' => \array_slice($uncovered, 0, 20),
            'coverage' => $coverage,
            'actions_by_type' => $actionsByType,
        ];
    }

    /**
     * @param array<string, bool> $typesDone
     *
     * @return list<string>
     */
    private function missingLevers(string $url, array $typesDone, ?PageSeoSignal $signal): array
    {
        $missing = [];

        $needsFaq = !isset($typesDone[OptimizationAction::TYPE_FAQ])
            && (null === $signal || !$signal->hasFaqSchema());
        $needsTitle = !isset($typesDone[OptimizationAction::TYPE_TITLE_META])
            && (null === $signal || !$signal->hasTitle() || !$signal->hasMetaDescription());
        $needsMaillage = !isset($typesDone[OptimizationAction::TYPE_MAILLAGE])
            && (null === $signal || $signal->getInternalLinkCount() < 3);

        if ($needsFaq) {
            $missing[] = OptimizationAction::TYPES[OptimizationAction::TYPE_FAQ];
        }
        if ($needsTitle) {
            $missing[] = OptimizationAction::TYPES[OptimizationAction::TYPE_TITLE_META];
        }
        if ($needsMaillage) {
            $missing[] = OptimizationAction::TYPES[OptimizationAction::TYPE_MAILLAGE];
        }

        // Fallback si aucun scan : signaler les 3 leviers s’il n’y a aucune action
        if (null === $signal && $typesDone === [] && $missing === []) {
            $missing = [
                OptimizationAction::TYPES[OptimizationAction::TYPE_FAQ],
                OptimizationAction::TYPES[OptimizationAction::TYPE_TITLE_META],
                OptimizationAction::TYPES[OptimizationAction::TYPE_MAILLAGE],
            ];
        }

        return $missing;
    }
}
