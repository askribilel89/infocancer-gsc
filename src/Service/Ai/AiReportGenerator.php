<?php

namespace App\Service\Ai;

use App\Entity\AiReport;
use App\Entity\GscProperty;
use App\Message\GenerateAiReportMessage;
use App\Repository\AiReportRepository;
use App\Repository\OptimizationActionRepository;
use App\Service\Seo\ComparisonReport;
use App\Service\Seo\GscComparisonService;
use App\Service\Seo\TrackedPagesService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

class AiReportGenerator
{
    public function __construct(
        private readonly AiAdvisorInterface $advisor,
        private readonly AiReportPromptBuilder $promptBuilder,
        private readonly OptimizationActionRepository $actionRepository,
        private readonly AiReportRepository $aiReportRepository,
        private readonly GscComparisonService $comparisonService,
        private readonly TrackedPagesService $trackedPagesService,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->advisor->isConfigured();
    }

    /**
     * Enregistre le rapport avant son traitement immédiat par Messenger.
     */
    public function generateForWeb(
        GscProperty $property,
        int $days,
        ?string $device = null,
        ?string $urlPrefix = null,
        string $scope = AiReport::SCOPE_SITE,
        ?string $siteSection = null,
        ?string $pageTemplate = null,
        ?string $pageSetName = null,
        bool $steps = false,
    ): AiReport {
        $scope = \in_array($scope, [AiReport::SCOPE_SITE, AiReport::SCOPE_SUIVI], true)
            ? $scope
            : AiReport::SCOPE_SITE;

        $entity = new AiReport();
        $entity->setProperty($property);
        $entity->setScope($scope);
        $entity->setDays($days);
        $entity->setDevice($device);
        $entity->setUrlPrefix($urlPrefix);
        $entity->setModel($this->advisor->getModelName());
        $entity->setStatus(AiReport::STATUS_PENDING);
        $entity->setPromptPayload([]);
        $entity->setContentJson([]);
        $entity->setContentText('');

        $end = new \DateTimeImmutable('today -3 days');
        $start = $end->modify(sprintf('-%d days', max(0, $days - 1)));
        $prevEnd = $start->modify('-1 day');
        $prevStart = $prevEnd->modify(sprintf('-%d days', max(0, $days - 1)));
        $entity->setCurrentStart($start);
        $entity->setCurrentEnd($end);
        $entity->setPreviousStart($prevStart);
        $entity->setPreviousEnd($prevEnd);

        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        $this->messageBus->dispatch(new GenerateAiReportMessage(
            (int) $entity->getId(),
            '' !== ($siteSection ?? '') ? $siteSection : null,
            '' !== ($pageTemplate ?? '') ? $pageTemplate : null,
            $pageSetName,
            $steps,
        ));

        return $entity;
    }

    /**
     * Traitement du rapport (scrape + appel IA).
     */
    public function processQueued(
        int $aiReportId,
        ?string $siteSection = null,
        ?string $pageTemplate = null,
        ?string $pageSetName = null,
        bool $steps = false,
    ): void {
        $entity = $this->aiReportRepository->find($aiReportId);
        if (null === $entity) {
            throw new \RuntimeException(sprintf('Rapport IA #%d introuvable.', $aiReportId));
        }

        if (!$entity->isPending() && !$entity->isRunning()) {
            return;
        }

        $property = $entity->getProperty();
        if (null === $property) {
            $entity->setStatus(AiReport::STATUS_ERROR);
            $entity->setErrorMessage('Propriété GSC manquante.');
            $this->entityManager->flush();

            return;
        }

        $entity->setStatus(AiReport::STATUS_RUNNING);
        $entity->setErrorMessage(null);
        $this->entityManager->flush();

        $device = $entity->getDevice();
        $pageHashes = null;
        $pageLimit = GscComparisonService::DEFAULT_PAGE_LIMIT;

        if ($entity->isSuiviScope()) {
            $group = $this->trackedPagesService->getOrCreate($property);
            $pageHashes = $group->getPageHashes();
            $pageLimit = max(100, \count($pageHashes));
            $pageSetName = $pageSetName ?? 'Groupe suivi';
            $siteSection = null;
            $pageTemplate = null;
        }

        try {
            $report = $this->comparisonService->buildReport(
                $property,
                $entity->getDays(),
                $device,
                $entity->getUrlPrefix(),
                50,
                $siteSection,
                $pageTemplate,
                $pageLimit,
                $pageHashes,
            );

            $this->fillFromReport($entity, $report, $pageSetName, $steps);
        } catch (\Throwable $e) {
            $entity->setStatus(AiReport::STATUS_ERROR);
            $entity->setErrorMessage(mb_substr($e->getMessage(), 0, 2000));
            $entity->setContentText('');
            $entity->setContentJson([]);
            $this->entityManager->flush();
        }
    }

    /**
     * Génération synchrone (CLI).
     */
    public function generate(
        GscProperty $property,
        ComparisonReport $report,
        ?string $pageSetName = null,
        string $scope = AiReport::SCOPE_SITE,
    ): AiReport {
        $scope = \in_array($scope, [AiReport::SCOPE_SITE, AiReport::SCOPE_SUIVI], true)
            ? $scope
            : AiReport::SCOPE_SITE;

        $entity = new AiReport();
        $entity->setProperty($property);
        $entity->setScope($scope);
        $entity->setDays($report->period->days);
        $entity->setDevice($report->device);
        $entity->setUrlPrefix($report->urlPrefix);
        $entity->setModel($this->advisor->getModelName());
        $entity->setStatus(AiReport::STATUS_RUNNING);

        $this->fillFromReport($entity, $report, $pageSetName);

        return $entity;
    }

    private function fillFromReport(AiReport $entity, ComparisonReport $report, ?string $pageSetName, bool $steps = false): void
    {
        $property = $entity->getProperty();
        if (null === $property) {
            throw new \RuntimeException('Propriété GSC manquante sur le rapport IA.');
        }

        $entity->setDays($report->period->days);
        $entity->setCurrentStart($report->period->currentStart);
        $entity->setCurrentEnd($report->period->currentEnd);
        $entity->setPreviousStart($report->period->previousStart);
        $entity->setPreviousEnd($report->period->previousEnd);
        $entity->setDevice($report->device);
        $entity->setUrlPrefix($report->urlPrefix);

        $recentActions = $this->actionRepository->findRecentForPrompt($property, 20);
        $entity->setPromptPayload($this->promptBuilder->build($report, $property->getSiteUrl(), $recentActions, $pageSetName));
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
        if (!$steps) {
            // En CLI ou sans JavaScript, exécuter les mêmes étapes successivement.
            do {
                $progress = $this->advance($entity);
                if (isset($progress['error'])) {
                    $entity->setStatus(AiReport::STATUS_ERROR);
                    $this->entityManager->flush();
                    break;
                }
            } while (!isset($progress['done']));
        }
    }

    public function progress(AiReport $entity): array
    {
        return $this->promptBuilder->progress($entity->getPromptPayload());
    }

    public function advance(AiReport $entity): array
    {
        $payload = $entity->getPromptPayload();
        $retries = $payload['_automaticRetries'] ?? 0;
        $attempt = $payload['_attempt'] ?? $payload['_preferredModelIndex'] ?? 0;
        $retry = false;
        unset($payload['_attempt'], $payload['_automaticRetries']);
        $entity->setErrorMessage(null);

        if ($this->promptBuilder->remainingPages($payload)) {
            $payload = $this->promptBuilder->nextBatch($payload);
        } else {
            $batch = $this->promptBuilder->nextAnalysis($payload);
            try {
                if (null !== $batch) {
                    $audits = $this->advisor->analyzePages($batch, $attempt);
                    $payload['_audits'] = ($payload['_audits'] ?? []) + $audits;
                    // Garder le modèle qui a répondu pour les lots suivants du rapport.
                    $payload['_preferredModelIndex'] = $attempt;
                    $entity->setModel($this->advisor->getModelName());
                } else {
                    $input = $this->promptBuilder->synthesis($payload);
                    $result = $this->advisor->analyze($input, $attempt);
                    $entity->setModel($result->model);
                    $entity->setContentText($this->ensureCoverage($result->text, $input['fiches_pages']));
                    $entity->setContentJson($result->structured);
                    $entity->setStatus(AiReport::STATUS_OK);
                }
            } catch (\RuntimeException $e) {
                // Conserver les lots validés même si la synthèse échoue.
                $payload['_attempt'] = $attempt + 1;
                $retry = $retries < 3 && (
                    $e->getPrevious() instanceof TransportExceptionInterface
                    || in_array($e->getCode(), [408, 500, 502, 503, 504], true)
                );
                if ($retry) {
                    $payload['_automaticRetries'] = $retries + 1;
                }
                $entity->setErrorMessage(mb_substr($e->getMessage(), 0, 500));
            }
        }

        $entity->setPromptPayload($payload);
        $this->entityManager->flush();
        if ($entity->isOk()) {
            return ['done' => true];
        }

        return $this->progress($entity) + [
            'retry' => $retry,
            'retryAfter' => $retry ? 10 * ($retries + 1) : 0,
            'error' => $retry ? null : $entity->getErrorMessage(),
        ];
    }

    private function ensureCoverage(string $text, array $pages): string
    {
        $missing = [];
        foreach ($pages as $page) {
            if (!preg_match('~'.preg_quote($page['url'], '~').'(?=$|[\s<>)\]\x60*]|[.,;:](?:\s|$))~u', $text)) {
                $missing[] = '- '.$page['url'].' — '.implode(' ', array_filter([
                    $page['priorite'], $page['constat'], $page['preuve'], $page['action'],
                    $page['propositions'], $page['validation'],
                ]));
            }
        }

        return $missing ? $text."\n\n### Autres pages analysées\n".implode("\n", $missing) : $text;
    }
}
