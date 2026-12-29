<?php

namespace App\Repository;

use App\Entity\GscPageMetric;
use App\Entity\GscProperty;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GscPageMetric>
 */
class GscPageMetricRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GscPageMetric::class);
    }

    public function deleteForPropertyAndPeriod(
        GscProperty $property,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
    ): int {
        return $this->createQueryBuilder('m')
            ->delete()
            ->andWhere('m.property = :property')
            ->andWhere('m.date >= :start')
            ->andWhere('m.date <= :end')
            ->setParameter('property', $property)
            ->setParameter('start', $startDate)
            ->setParameter('end', $endDate)
            ->getQuery()
            ->execute();
    }

    /**
     * @return list<array{
     *     page: string,
     *     clicks: int|string,
     *     impressions: int|string,
     *     ctr: float|string,
     *     position: float|string,
     *     days: int|string
     * }>
     */
    public function findAggregatedByPage(
        GscProperty $property,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
        ?string $device = null,
        ?string $urlPrefix = null,
        int $limit = 100,
        ?array $pageHashes = null,
    ): array {
        $qb = $this->createQueryBuilder('m')
            ->select(
                'MIN(m.page) AS page',
                'SUM(m.clicks) AS clicks',
                'SUM(m.impressions) AS impressions',
                'CASE WHEN SUM(m.impressions) > 0 THEN SUM(m.clicks) * 1.0 / SUM(m.impressions) ELSE 0 END AS ctr',
                'CASE WHEN SUM(m.impressions) > 0 THEN SUM(m.position * m.impressions) * 1.0 / SUM(m.impressions) ELSE 0 END AS position',
                'COUNT(DISTINCT m.date) AS days',
            )
            ->andWhere('m.property = :property')
            ->andWhere('m.date >= :start')
            ->andWhere('m.date <= :end')
            ->setParameter('property', $property)
            ->setParameter('start', $startDate)
            ->setParameter('end', $endDate)
            ->groupBy('m.pageHash')
            ->orderBy('clicks', 'DESC')
            ->setMaxResults($limit);

        if (null !== $device && '' !== $device && 'ALL' !== $device) {
            $qb->andWhere('m.device = :device')->setParameter('device', $device);
        }

        if (null !== $urlPrefix && '' !== $urlPrefix) {
            $qb->andWhere('m.page LIKE :prefix')->setParameter('prefix', $urlPrefix.'%');
        }

        if (null !== $pageHashes) {
            if ($pageHashes === []) {
                return [];
            }
            $qb->andWhere('m.pageHash IN (:hashes)')
                ->setParameter('hashes', $pageHashes)
                ->setMaxResults(max($limit, \count($pageHashes)));
        }

        return $qb->getQuery()->getArrayResult();
    }

    public function countForProperty(GscProperty $property): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->andWhere('m.property = :property')
            ->setParameter('property', $property)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return array{clicks: int, impressions: int, ctr: float, position: float}
     */
    public function aggregateForPage(
        GscProperty $property,
        string $pageUrl,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
        ?string $device = null,
    ): array {
        $qb = $this->createQueryBuilder('m')
            ->select(
                'COALESCE(SUM(m.clicks), 0) AS clicks',
                'COALESCE(SUM(m.impressions), 0) AS impressions',
                'CASE WHEN SUM(m.impressions) > 0 THEN SUM(m.clicks) * 1.0 / SUM(m.impressions) ELSE 0 END AS ctr',
                'CASE WHEN SUM(m.impressions) > 0 THEN SUM(m.position * m.impressions) * 1.0 / SUM(m.impressions) ELSE 0 END AS position',
            )
            ->andWhere('m.property = :property')
            ->andWhere('m.pageHash = :pageHash')
            ->andWhere('m.date >= :start')
            ->andWhere('m.date <= :end')
            ->setParameter('property', $property)
            ->setParameter('pageHash', hash('sha256', $pageUrl))
            ->setParameter('start', $startDate)
            ->setParameter('end', $endDate);

        if (null !== $device && '' !== $device && 'ALL' !== $device) {
            $qb->andWhere('m.device = :device')->setParameter('device', $device);
        }

        /** @var array{clicks: int|string, impressions: int|string, ctr: float|string, position: float|string}|null $row */
        $row = $qb->getQuery()->getOneOrNullResult();

        return [
            'clicks' => (int) ($row['clicks'] ?? 0),
            'impressions' => (int) ($row['impressions'] ?? 0),
            'ctr' => (float) ($row['ctr'] ?? 0),
            'position' => (float) ($row['position'] ?? 0),
        ];
    }

    /**
     * Agrégats multi-pages / multi-fenêtres en une seule requête (évite le N+1).
     *
     * @param list<array{key: string, pageHash: string, start: \DateTimeImmutable, end: \DateTimeImmutable}> $windows
     *
     * @return array<string, array{clicks: int, impressions: int, ctr: float, position: float}>
     */
    public function aggregateForPageWindows(GscProperty $property, array $windows): array
    {
        if ($windows === []) {
            return [];
        }

        $conn = $this->getEntityManager()->getConnection();
        $params = ['property_id' => $property->getId()];
        $types = [];
        $cases = [];

        foreach ($windows as $i => $window) {
            $hashKey = 'hash_'.$i;
            $startKey = 'start_'.$i;
            $endKey = 'end_'.$i;
            $params[$hashKey] = $window['pageHash'];
            $params[$startKey] = $window['start']->format('Y-m-d');
            $params[$endKey] = $window['end']->format('Y-m-d');
            $cases[] = sprintf(
                'WHEN m.page_hash = :%s AND m.date >= :%s AND m.date <= :%s THEN %s',
                $hashKey,
                $startKey,
                $endKey,
                $conn->quote($window['key'])
            );
        }

        $caseSql = implode(' ', $cases);
        $table = $this->getClassMetadata()->getTableName();
        $sql = <<<SQL
            SELECT
                CASE {$caseSql} END AS window_key,
                COALESCE(SUM(m.clicks), 0) AS clicks,
                COALESCE(SUM(m.impressions), 0) AS impressions,
                CASE WHEN SUM(m.impressions) > 0 THEN SUM(m.clicks) * 1.0 / SUM(m.impressions) ELSE 0 END AS ctr,
                CASE WHEN SUM(m.impressions) > 0 THEN SUM(m.position * m.impressions) * 1.0 / SUM(m.impressions) ELSE 0 END AS position
            FROM {$table} m
            WHERE m.property_id = :property_id
              AND (
        SQL;

        $orParts = [];
        foreach ($windows as $i => $window) {
            $orParts[] = sprintf(
                '(m.page_hash = :hash_%d AND m.date >= :start_%d AND m.date <= :end_%d)',
                $i,
                $i,
                $i
            );
        }
        $sql .= implode(' OR ', $orParts).') GROUP BY window_key';

        $rows = $conn->executeQuery($sql, $params, $types)->fetchAllAssociative();
        $out = [];
        foreach ($rows as $row) {
            $key = (string) ($row['window_key'] ?? '');
            if ('' === $key) {
                continue;
            }
            $out[$key] = [
                'clicks' => (int) $row['clicks'],
                'impressions' => (int) $row['impressions'],
                'ctr' => (float) $row['ctr'],
                'position' => (float) $row['position'],
            ];
        }

        return $out;
    }

    /**
     * Totaux globaux période (KPI exacts sans charger toutes les pages).
     *
     * @return array{clicks: int, impressions: int, position_weighted: float}
     */
    public function aggregateTotals(
        GscProperty $property,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
        ?string $device = null,
        ?string $urlPrefix = null,
        ?array $pageHashes = null,
    ): array {
        if (null !== $pageHashes && $pageHashes === []) {
            return ['clicks' => 0, 'impressions' => 0, 'position_weighted' => 0.0];
        }

        $qb = $this->createQueryBuilder('m')
            ->select(
                'COALESCE(SUM(m.clicks), 0) AS clicks',
                'COALESCE(SUM(m.impressions), 0) AS impressions',
                'COALESCE(SUM(m.position * m.impressions), 0) AS position_weighted',
            )
            ->andWhere('m.property = :property')
            ->andWhere('m.date >= :start')
            ->andWhere('m.date <= :end')
            ->setParameter('property', $property)
            ->setParameter('start', $startDate)
            ->setParameter('end', $endDate);

        if (null !== $device && '' !== $device && 'ALL' !== $device) {
            $qb->andWhere('m.device = :device')->setParameter('device', $device);
        }
        if (null !== $urlPrefix && '' !== $urlPrefix) {
            $qb->andWhere('m.page LIKE :prefix')->setParameter('prefix', $urlPrefix.'%');
        }
        if (null !== $pageHashes) {
            $qb->andWhere('m.pageHash IN (:hashes)')->setParameter('hashes', $pageHashes);
        }

        /** @var array{clicks: int|string, impressions: int|string, position_weighted: float|string}|null $row */
        $row = $qb->getQuery()->getOneOrNullResult();

        return [
            'clicks' => (int) ($row['clicks'] ?? 0),
            'impressions' => (int) ($row['impressions'] ?? 0),
            'position_weighted' => (float) ($row['position_weighted'] ?? 0),
        ];
    }
}
