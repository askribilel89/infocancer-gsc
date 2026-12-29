<?php

namespace App\Service\Google;

use App\Entity\GscPageMetric;
use App\Entity\GscProperty;
use App\Entity\GscSyncRun;
use App\Repository\GscPageMetricRepository;
use App\Repository\GscPropertyRepository;
use App\Repository\GscSyncRunRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Google\Service\SearchConsole\SearchAnalyticsQueryRequest;
use Psr\Log\LoggerInterface;

class GscSyncService
{
    private const API_PAGE_SIZE = 5000;
    private const INSERT_BATCH_SIZE = 250;

    public function __construct(
        private readonly GoogleOAuthService $googleOAuthService,
        private readonly GscPageMetricRepository $pageMetricRepository,
        private readonly GscPropertyRepository $propertyRepository,
        private readonly GscSyncRunRepository $syncRunRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function createDefaultDateRange(): array
    {
        // Couvrir 2 × 28 jours + marge (retard GSC ~3j) pour la comparaison Phase 2.
        $end = new \DateTimeImmutable('-3 days');
        $start = $end->modify('-55 days');

        return [$start, $end];
    }

    public function sync(
        GscProperty $property,
        ?\DateTimeImmutable $startDate = null,
        ?\DateTimeImmutable $endDate = null,
        ?GscSyncRun $syncRun = null,
    ): GscSyncRun {
        // La sync peut charger beaucoup de lignes GSC : ne pas dépendre du php.ini Apache.
        if (\function_exists('ini_set')) {
            @ini_set('memory_limit', '1024M');
            @ini_set('max_execution_time', '600');
        }

        if (null === $startDate || null === $endDate) {
            [$startDate, $endDate] = $this->createDefaultDateRange();
        }

        $propertyId = $property->getId();
        if (null === $propertyId) {
            throw new \RuntimeException('La propriété GSC doit être persistée avant sync.');
        }

        $syncRun ??= new GscSyncRun();
        $syncRun->setProperty($property);
        $syncRun->setStartDate($startDate);
        $syncRun->setEndDate($endDate);
        $syncRun->setStatus(GscSyncRun::STATUS_RUNNING);
        $syncRun->setStartedAt(new \DateTimeImmutable());
        $syncRun->setErrorMessage(null);
        $syncRun->setRowsImported(0);

        $this->entityManager->persist($syncRun);
        $this->entityManager->flush();
        $syncRunId = $syncRun->getId();

        try {
            $connectionEntity = $property->getConnection();
            if (null === $connectionEntity) {
                throw new \RuntimeException('La propriété GSC n’a pas de connexion OAuth associée.');
            }

            $searchConsole = $this->googleOAuthService->createSearchConsole($connectionEntity);
            $this->pageMetricRepository->deleteForPropertyAndPeriod($property, $startDate, $endDate);
            $this->entityManager->clear();

            $rowsImported = 0;
            $startRow = 0;
            $siteUrl = $this->propertyRepository->find($propertyId)?->getSiteUrl();
            if (null === $siteUrl) {
                throw new \RuntimeException('Propriété GSC introuvable après clear.');
            }

            do {
                $request = new SearchAnalyticsQueryRequest();
                $request->setStartDate($startDate->format('Y-m-d'));
                $request->setEndDate($endDate->format('Y-m-d'));
                $request->setDimensions(['date', 'page', 'device']);
                $request->setRowLimit(self::API_PAGE_SIZE);
                $request->setStartRow($startRow);
                $request->setDataState('final');

                $response = $searchConsole->searchanalytics->query($siteUrl, $request);
                $rows = $response->getRows() ?? [];
                $batchCount = \count($rows);

                $buffer = [];
                foreach ($rows as $row) {
                    $keys = $row->getKeys() ?? [];
                    if (\count($keys) < 3) {
                        continue;
                    }

                    $page = (string) $keys[1];
                    $buffer[] = [
                        'property_id' => $propertyId,
                        'date' => $keys[0],
                        'page' => $page,
                        'page_hash' => hash('sha256', $page),
                        'device' => strtoupper((string) $keys[2]),
                        'clicks' => (int) $row->getClicks(),
                        'impressions' => (int) $row->getImpressions(),
                        'ctr' => (float) $row->getCtr(),
                        'position' => (float) $row->getPosition(),
                    ];

                    if (\count($buffer) >= self::INSERT_BATCH_SIZE) {
                        $this->insertMetricBatch($buffer);
                        $rowsImported += \count($buffer);
                        $buffer = [];
                    }
                }

                if ($buffer !== []) {
                    $this->insertMetricBatch($buffer);
                    $rowsImported += \count($buffer);
                }

                unset($rows, $response, $buffer);
                $startRow += $batchCount;
            } while ($batchCount === self::API_PAGE_SIZE);

            $property = $this->propertyRepository->find($propertyId);
            $syncRun = $this->syncRunRepository->find($syncRunId);
            if (null === $property || null === $syncRun) {
                throw new \RuntimeException('Impossible de finaliser la sync : entités introuvables.');
            }

            $property->setLastSyncedAt(new \DateTimeImmutable());
            $syncRun->setRowsImported($rowsImported);
            $syncRun->setStatus(GscSyncRun::STATUS_SUCCESS);
            $syncRun->setFinishedAt(new \DateTimeImmutable());
            $this->entityManager->flush();

            $this->logger->info('GSC sync completed', [
                'property' => $property->getSiteUrl(),
                'rows' => $rowsImported,
                'start' => $startDate->format('Y-m-d'),
                'end' => $endDate->format('Y-m-d'),
            ]);

            return $syncRun;
        } catch (\Throwable $e) {
            $this->entityManager->clear();
            $syncRun = $this->syncRunRepository->find($syncRunId);
            if (null !== $syncRun) {
                $syncRun->setStatus(GscSyncRun::STATUS_FAILED);
                $syncRun->setErrorMessage(mb_substr($e->getMessage(), 0, 4000));
                $syncRun->setFinishedAt(new \DateTimeImmutable());
                $this->entityManager->flush();
            }

            $this->logger->error('GSC sync failed', [
                'propertyId' => $propertyId,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * @param list<array{
     *     property_id: int,
     *     date: string,
     *     page: string,
     *     page_hash: string,
     *     device: string,
     *     clicks: int,
     *     impressions: int,
     *     ctr: float,
     *     position: float
     * }> $rows
     */
    private function insertMetricBatch(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $placeholders = [];
        $params = [];

        foreach ($rows as $i => $row) {
            $placeholders[] = sprintf(
                '(:property_id_%1$d, :date_%1$d, :page_%1$d, :page_hash_%1$d, :device_%1$d, :clicks_%1$d, :impressions_%1$d, :ctr_%1$d, :position_%1$d)',
                $i
            );
            $params['property_id_'.$i] = $row['property_id'];
            $params['date_'.$i] = $row['date'];
            $params['page_'.$i] = $row['page'];
            $params['page_hash_'.$i] = $row['page_hash'];
            $params['device_'.$i] = $row['device'];
            $params['clicks_'.$i] = $row['clicks'];
            $params['impressions_'.$i] = $row['impressions'];
            $params['ctr_'.$i] = $row['ctr'];
            $params['position_'.$i] = $row['position'];
        }

        $table = $this->entityManager->getClassMetadata(GscPageMetric::class)->getTableName();
        $sql = sprintf(
            'INSERT INTO %s (property_id, date, page, page_hash, device, clicks, impressions, ctr, position) VALUES ',
            $table
        ).implode(', ', $placeholders);

        $this->connection->executeStatement($sql, $params);
    }
}
