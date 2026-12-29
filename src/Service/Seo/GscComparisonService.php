<?php

namespace App\Service\Seo;

use App\Entity\GscProperty;
use App\Repository\GscPageMetricRepository;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Analyse comparative déterministe (sans IA).
 */
class GscComparisonService
{
    private const MIN_IMPRESSIONS_OPPORTUNITY = 200;
    private const LOW_CTR_THRESHOLD = 0.03;
    private const POSITION_PAGE2_MIN = 8.0;
    private const POSITION_PAGE2_MAX = 20.0;
    private const POSITION_CONSOLIDATE_MAX = 5.0;
    private const MIN_CLICKS_CONSOLIDATE = 20;
    private const MIN_ABS_DELTA_CLICKS = 5;
    /** Volume max de pages agrégées par période (assez haut pour couvrir tout le site). */
    public const DEFAULT_PAGE_LIMIT = 100_000;
    private const CACHE_TTL_SECONDS = 120;

    public function __construct(
        private readonly GscPageMetricRepository $pageMetricRepository,
        private readonly SiteTaxonomyService $taxonomy,
        private readonly ImpactScorer $impactScorer,
        private readonly CacheInterface $cache,
    ) {
    }

    public function buildReport(
        GscProperty $property,
        int $days = 28,
        ?string $device = null,
        ?string $urlPrefix = null,
        int $sectionLimit = 50,
        ?string $section = null,
        ?string $template = null,
        int $pageLimit = self::DEFAULT_PAGE_LIMIT,
        ?array $pageHashes = null,
    ): ComparisonReport {
        $pageLimit = max(1, min(100_000, $pageLimit));
        $hashesKey = null === $pageHashes ? '' : implode(',', $pageHashes);
        $cacheKey = 'gsc_cmp_'.hash('xxh128', implode('|', [
            (string) $property->getId(),
            (string) $days,
            (string) ($device ?? ''),
            (string) ($urlPrefix ?? ''),
            (string) $sectionLimit,
            (string) ($section ?? ''),
            (string) ($template ?? ''),
            (string) $pageLimit,
            $hashesKey,
            // Ancre J-3 : invalide le cache au changement de jour
            (new \DateTimeImmutable('-3 days'))->format('Y-m-d'),
        ]));

        return $this->cache->get($cacheKey, function (ItemInterface $item) use (
            $property,
            $days,
            $device,
            $urlPrefix,
            $sectionLimit,
            $section,
            $template,
            $pageLimit,
            $pageHashes,
        ): ComparisonReport {
            $item->expiresAfter(self::CACHE_TTL_SECONDS);

            return $this->computeReport(
                $property,
                $days,
                $device,
                $urlPrefix,
                $sectionLimit,
                $section,
                $template,
                $pageLimit,
                $pageHashes,
            );
        });
    }

    /**
     * @param list<string>|null $pageHashes
     */
    private function computeReport(
        GscProperty $property,
        int $days,
        ?string $device,
        ?string $urlPrefix,
        int $sectionLimit,
        ?string $section,
        ?string $template,
        int $pageLimit,
        ?array $pageHashes,
    ): ComparisonReport {
        $period = ComparisonPeriod::fromDays($days);
        $hasTaxonomyFilter = (null !== $section && '' !== $section)
            || (null !== $template && '' !== $template);
        $effectiveLimit = null !== $pageHashes
            ? max($pageLimit, \count($pageHashes), 1)
            : $pageLimit;

        // KPI globaux exacts via SQL (sauf filtre section/template qui nécessite les URLs).
        if (!$hasTaxonomyFilter) {
            $totalsCurrent = $this->pageMetricRepository->aggregateTotals(
                $property,
                $period->currentStart,
                $period->currentEnd,
                $device,
                $urlPrefix,
                $pageHashes,
            );
            $totalsPrevious = $this->pageMetricRepository->aggregateTotals(
                $property,
                $period->previousStart,
                $period->previousEnd,
                $device,
                $urlPrefix,
                $pageHashes,
            );
            $totalClicksCurrent = $totalsCurrent['clicks'];
            $totalClicksPrevious = $totalsPrevious['clicks'];
            $totalImpressionsCurrent = $totalsCurrent['impressions'];
            $totalImpressionsPrevious = $totalsPrevious['impressions'];
            $avgPositionCurrent = $totalImpressionsCurrent > 0
                ? $totalsCurrent['position_weighted'] / $totalImpressionsCurrent
                : 0.0;
            $avgPositionPrevious = $totalImpressionsPrevious > 0
                ? $totalsPrevious['position_weighted'] / $totalImpressionsPrevious
                : 0.0;
        }

        $currentRows = $this->indexByPage($this->pageMetricRepository->findAggregatedByPage(
            $property,
            $period->currentStart,
            $period->currentEnd,
            $device,
            $urlPrefix,
            $effectiveLimit,
            $pageHashes,
        ));

        $previousRows = $this->indexByPage($this->pageMetricRepository->findAggregatedByPage(
            $property,
            $period->previousStart,
            $period->previousEnd,
            $device,
            $urlPrefix,
            $effectiveLimit,
            $pageHashes,
        ));

        $pages = array_values(array_unique(array_merge(array_keys($currentRows), array_keys($previousRows))));
        $all = [];

        foreach ($pages as $page) {
            if (null !== $section && '' !== $section && !$this->taxonomy->matchesSection($page, $section)) {
                continue;
            }
            if (null !== $template && '' !== $template && !$this->taxonomy->matchesTemplate($page, $template)) {
                continue;
            }

            $current = $currentRows[$page] ?? null;
            $previous = $previousRows[$page] ?? null;

            $all[] = new PageComparisonRow(
                page: $page,
                clicksCurrent: (int) ($current['clicks'] ?? 0),
                clicksPrevious: (int) ($previous['clicks'] ?? 0),
                impressionsCurrent: (int) ($current['impressions'] ?? 0),
                impressionsPrevious: (int) ($previous['impressions'] ?? 0),
                ctrCurrent: (float) ($current['ctr'] ?? 0),
                ctrPrevious: (float) ($previous['ctr'] ?? 0),
                positionCurrent: (float) ($current['position'] ?? 0),
                positionPrevious: (float) ($previous['position'] ?? 0),
            );
        }

        if ($hasTaxonomyFilter) {
            $totalClicksCurrent = array_sum(array_map(static fn (PageComparisonRow $r) => $r->clicksCurrent, $all));
            $totalClicksPrevious = array_sum(array_map(static fn (PageComparisonRow $r) => $r->clicksPrevious, $all));
            $totalImpressionsCurrent = array_sum(array_map(static fn (PageComparisonRow $r) => $r->impressionsCurrent, $all));
            $totalImpressionsPrevious = array_sum(array_map(static fn (PageComparisonRow $r) => $r->impressionsPrevious, $all));
            $avgPositionCurrent = $this->weightedAveragePosition($all, true);
            $avgPositionPrevious = $this->weightedAveragePosition($all, false);
        }

        $avgCtrCurrent = $totalImpressionsCurrent > 0 ? $totalClicksCurrent / $totalImpressionsCurrent : 0.0;
        $avgCtrPrevious = $totalImpressionsPrevious > 0 ? $totalClicksPrevious / $totalImpressionsPrevious : 0.0;

        $winners = array_values(array_filter(
            $all,
            static fn (PageComparisonRow $r) => $r->deltaClicks() >= self::MIN_ABS_DELTA_CLICKS
        ));
        usort($winners, static fn (PageComparisonRow $a, PageComparisonRow $b) => $b->deltaClicks() <=> $a->deltaClicks());
        $winners = \array_slice($winners, 0, $sectionLimit);

        $losers = array_values(array_filter(
            $all,
            static fn (PageComparisonRow $r) => $r->deltaClicks() <= -self::MIN_ABS_DELTA_CLICKS
        ));
        usort($losers, static fn (PageComparisonRow $a, PageComparisonRow $b) => $a->deltaClicks() <=> $b->deltaClicks());
        $losers = \array_slice($losers, 0, $sectionLimit);

        $opportunities = array_values(array_filter($all, function (PageComparisonRow $r): bool {
            if ($r->impressionsCurrent < self::MIN_IMPRESSIONS_OPPORTUNITY) {
                return false;
            }

            $lowCtr = $r->ctrCurrent < self::LOW_CTR_THRESHOLD;
            $page2 = $r->positionCurrent >= self::POSITION_PAGE2_MIN
                && $r->positionCurrent <= self::POSITION_PAGE2_MAX
                && $r->positionCurrent > 0;

            return $lowCtr || $page2;
        }));
        usort($opportunities, static function (PageComparisonRow $a, PageComparisonRow $b): int {
            // Priorité : beaucoup d'impressions + faible CTR / mauvaise position
            $scoreA = $a->impressionsCurrent * (1 - $a->ctrCurrent);
            $scoreB = $b->impressionsCurrent * (1 - $b->ctrCurrent);

            return $scoreB <=> $scoreA;
        });
        $opportunities = \array_slice($opportunities, 0, $sectionLimit);

        $toConsolidate = array_values(array_filter($all, static function (PageComparisonRow $r): bool {
            if ($r->positionCurrent <= 0 || $r->positionCurrent > self::POSITION_CONSOLIDATE_MAX) {
                return false;
            }
            if ($r->clicksCurrent < self::MIN_CLICKS_CONSOLIDATE) {
                return false;
            }

            // Stable ou en hausse de clics, position qui ne se dégrade pas trop
            return $r->deltaClicks() >= 0 && $r->deltaPosition() <= 1.0;
        }));
        usort($toConsolidate, static fn (PageComparisonRow $a, PageComparisonRow $b) => $b->clicksCurrent <=> $a->clicksCurrent);
        $toConsolidate = \array_slice($toConsolidate, 0, $sectionLimit);

        $impactPool = array_merge($opportunities, $losers, $winners);
        $seen = [];
        $uniquePool = [];
        foreach ($impactPool as $row) {
            if (isset($seen[$row->page])) {
                continue;
            }
            $seen[$row->page] = true;
            $uniquePool[] = $row;
        }
        $impactRanked = $this->impactScorer->rank($uniquePool, $sectionLimit);

        return new ComparisonReport(
            period: $period,
            all: $all,
            winners: $winners,
            losers: $losers,
            opportunities: $opportunities,
            toConsolidate: $toConsolidate,
            impactRanked: $impactRanked,
            totalClicksCurrent: $totalClicksCurrent,
            totalClicksPrevious: $totalClicksPrevious,
            totalImpressionsCurrent: $totalImpressionsCurrent,
            totalImpressionsPrevious: $totalImpressionsPrevious,
            avgCtrCurrent: $avgCtrCurrent,
            avgCtrPrevious: $avgCtrPrevious,
            avgPositionCurrent: $avgPositionCurrent,
            avgPositionPrevious: $avgPositionPrevious,
            device: $device,
            urlPrefix: $urlPrefix,
            section: $section,
            template: $template,
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, array<string, mixed>>
     */
    private function indexByPage(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[(string) $row['page']] = $row;
        }

        return $indexed;
    }

    /**
     * @param list<PageComparisonRow> $rows
     */
    private function weightedAveragePosition(array $rows, bool $current): float
    {
        $weighted = 0.0;
        $impressions = 0;

        foreach ($rows as $row) {
            $imp = $current ? $row->impressionsCurrent : $row->impressionsPrevious;
            $pos = $current ? $row->positionCurrent : $row->positionPrevious;
            if ($imp <= 0 || $pos <= 0) {
                continue;
            }
            $weighted += $pos * $imp;
            $impressions += $imp;
        }

        return $impressions > 0 ? $weighted / $impressions : 0.0;
    }
}
