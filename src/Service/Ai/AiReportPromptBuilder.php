<?php

namespace App\Service\Ai;

use App\Entity\OptimizationAction;
use App\Service\Seo\ComparisonReport;
use App\Service\Seo\PageComparisonRow;
use App\Service\Seo\PageContentExtractor;

/**
 * Construit un payload compact pour l’IA (jamais tout le GSC),
 * enrichi du contenu scrapé/nettoyé des pages présentes dans le payload.
 */
class AiReportPromptBuilder
{
    public const AI_BATCH_SIZE = 3;
    private const TOP_N = 12;

    /** @var list<string> */
    private const PAGE_CATEGORIES = [
        'winners',
        'losers',
        'opportunites',
        'a_consolider',
        'impact_scored',
    ];

    public function __construct(
        private readonly PageContentExtractor $pageContentExtractor,
    ) {
    }

    /**
     * @param list<OptimizationAction> $recentActions
     *
     * @return array<string, mixed>
     */
    public function build(ComparisonReport $report, string $siteUrl, array $recentActions = [], ?string $pageSetName = null): array
    {
        $impact = [];
        foreach (\array_slice($report->impactRanked, 0, self::TOP_N) as $item) {
            /** @var PageComparisonRow $row */
            $row = $item['row'];
            $mapped = $this->mapRows([$row])[0];
            $mapped['impact_score'] = $item['score'];
            $impact[] = $mapped;
        }

        $actions = [];
        foreach (\array_slice($recentActions, 0, 15) as $action) {
            $actions[] = [
                'url' => $action->getPageUrl(),
                'type' => $action->getType(),
                'status' => $action->getStatus(),
                'date' => $action->getActionDate()->format('Y-m-d'),
                'section' => $action->getSection(),
                'notes' => $action->getNotes(),
            ];
        }

        $payload = [
            'contexte' => [
                'site' => $siteUrl,
                'marque' => 'InfoCancer',
                'objectif' => 'Reporting SEO + plan d’action priorisé pour l’équipe éditoriale',
                'ensemble_pages' => $pageSetName,
                'periode_jours' => $report->period->days,
                'periode_courante' => [
                    'debut' => $report->period->currentStart->format('Y-m-d'),
                    'fin' => $report->period->currentEnd->format('Y-m-d'),
                ],
                'periode_precedente' => [
                    'debut' => $report->period->previousStart->format('Y-m-d'),
                    'fin' => $report->period->previousEnd->format('Y-m-d'),
                ],
                'device' => $report->device,
                'url_prefix' => $report->urlPrefix,
                'section' => $report->section,
                'template' => $report->template,
                'retard_gsc_jours' => 3,
                'contenu_pages' => 'Chaque URL des listes ci-dessous inclut un bloc "contenu" complet (title, meta, headings H1–H4, FAQ avec questions/réponses, texte principal non tronqué, images avec tous leurs attributs, tableaux, listes ul/ol, citations).',
            ],
            'kpi' => [
                'clics' => [
                    'courant' => $report->totalClicksCurrent,
                    'precedent' => $report->totalClicksPrevious,
                    'delta' => $report->deltaClicks(),
                ],
                'impressions' => [
                    'courant' => $report->totalImpressionsCurrent,
                    'precedent' => $report->totalImpressionsPrevious,
                    'delta' => $report->deltaImpressions(),
                ],
                'ctr' => [
                    'courant' => round($report->avgCtrCurrent, 5),
                    'precedent' => round($report->avgCtrPrevious, 5),
                    'delta' => round($report->avgCtrCurrent - $report->avgCtrPrevious, 5),
                ],
                'position' => [
                    'courant' => round($report->avgPositionCurrent, 2),
                    'precedent' => round($report->avgPositionPrevious, 2),
                    'delta' => round($report->avgPositionCurrent - $report->avgPositionPrevious, 2),
                ],
            ],
            'winners' => $this->mapRows(\array_slice($report->winners, 0, self::TOP_N)),
            'losers' => $this->mapRows(\array_slice($report->losers, 0, self::TOP_N)),
            'opportunites' => $this->mapRows(\array_slice($report->opportunities, 0, self::TOP_N)),
            'a_consolider' => $this->mapRows(\array_slice($report->toConsolidate, 0, self::TOP_N)),
            'impact_scored' => $impact,
            'historique_actions' => $actions,
            'seuils' => [
                'winners_delta_clics_min' => 5,
                'opportunite_impressions_min' => 200,
                'opportunite_ctr_max' => 0.03,
                'opportunite_position' => '8-20',
                'consolider_position_max' => 5,
            ],
        ];

        $payload['_pages'] = [];
        return $payload;
    }

    public function progress(array $payload): array
    {
        $pages = $payload['_pages'] ?? [];
        if (!isset($payload['_pages'])) {
            // Les rapports finalisés regroupent les pages par catégorie.
            foreach (self::PAGE_CATEGORIES as $category) {
                foreach ($payload[$category] ?? [] as $row) {
                    if (isset($row['url'], $row['contenu'])) {
                        $pages[$row['url']] = $row['contenu'];
                    }
                }
            }
        }
        return [
            'total' => count($this->collectPayloadPageUrls($payload)),
            'analyzed' => count($payload['_audits'] ?? []),
            'batchSize' => self::AI_BATCH_SIZE,
            'completed' => array_map(static fn (string $url, array $page) => [
                'url' => $url, 'ok' => $page['ok'] ?? false,
            ], array_keys($pages), array_values($pages)),
        ];
    }

    public function remainingPages(array $payload): array
    {
        return array_values(array_diff($this->collectPayloadPageUrls($payload), array_keys($payload['_pages'])));
    }

    public function nextBatch(array $payload): array
    {
        $urls = array_slice($this->remainingPages($payload), 0, 5);
        $payload['_pages'] += $this->pageContentExtractor->extractMany($urls);

        return $payload;
    }

    public function nextAnalysis(array $payload): ?array
    {
        $remaining = array_diff($this->collectPayloadPageUrls($payload), array_keys($payload['_audits'] ?? []));
        if (!$remaining) {
            return null;
        }

        $pages = [];
        foreach (array_slice($remaining, 0, self::AI_BATCH_SIZE) as $url) {
            $page = ['url' => $url, 'contenu' => $payload['_pages'][$url]];
            foreach (self::PAGE_CATEGORIES as $category) {
                foreach ($payload[$category] ?? [] as $row) {
                    if ($row['url'] === $url) {
                        $page['categories'][] = $category;
                        $page['indicateurs'] ??= $row;
                        if (isset($row['impact_score'])) {
                            $page['impact_score'] = $row['impact_score'];
                        }
                    }
                }
            }
            $pages[] = $page;
        }

        return [
            'contexte' => $payload['contexte'],
            'seuils' => $payload['seuils'],
            'pages' => $pages,
        ];
    }

    public function synthesis(array $payload): array
    {
        $urls = $this->collectPayloadPageUrls($payload);
        $audits = $payload['_audits'] ?? [];
        if (count($audits) !== count($urls) || array_diff($urls, array_keys($audits))) {
            throw new \LogicException('La synthèse nécessite une fiche par URL.');
        }
        $payload['fiches_pages'] = [];
        foreach ($urls as $url) {
            $payload['fiches_pages'][] = [
                'url' => $url,
                'lecture_ok' => $payload['_pages'][$url]['ok'] ?? false,
                'elements_originaux' => array_intersect_key(
                    $payload['_pages'][$url],
                    array_flip(['title', 'meta_description', 'h1', 'canonical', 'robots'])
                ),
            ] + $audits[$url];
        }
        unset($payload['_pages'], $payload['_audits'], $payload['_attempt'], $payload['_preferredModelIndex'], $payload['contexte']['contenu_pages']);

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private function collectPayloadPageUrls(array $payload): array
    {
        $urls = [];
        foreach (self::PAGE_CATEGORIES as $category) {
            if (!isset($payload[$category]) || !\is_array($payload[$category])) {
                continue;
            }
            foreach ($payload[$category] as $row) {
                if (!\is_array($row)) {
                    continue;
                }
                $url = $row['url'] ?? null;
                if (\is_string($url) && '' !== $url) {
                    $urls[] = $url;
                }
            }
        }

        return array_values(array_unique($urls));
    }

    /**
     * @param list<PageComparisonRow> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function mapRows(array $rows): array
    {
        return array_map(static function (PageComparisonRow $row): array {
            return [
                'url' => $row->page,
                'clics' => [
                    'courant' => $row->clicksCurrent,
                    'precedent' => $row->clicksPrevious,
                    'delta' => $row->deltaClicks(),
                ],
                'impressions' => [
                    'courant' => $row->impressionsCurrent,
                    'precedent' => $row->impressionsPrevious,
                    'delta' => $row->deltaImpressions(),
                ],
                'ctr' => [
                    'courant' => round($row->ctrCurrent, 5),
                    'precedent' => round($row->ctrPrevious, 5),
                    'delta' => round($row->deltaCtr(), 5),
                ],
                'position' => [
                    'courant' => round($row->positionCurrent, 2),
                    'precedent' => round($row->positionPrevious, 2),
                    'delta' => round($row->deltaPosition(), 2),
                ],
            ];
        }, $rows);
    }
}
