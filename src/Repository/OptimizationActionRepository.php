<?php

namespace App\Repository;

use App\Entity\GscProperty;
use App\Entity\OptimizationAction;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OptimizationAction>
 */
class OptimizationActionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OptimizationAction::class);
    }

    /**
     * @return list<OptimizationAction>
     */
    public function findFiltered(
        GscProperty $property,
        ?string $type = null,
        ?string $status = null,
        ?string $section = null,
        ?string $urlPrefix = null,
        int $limit = 100,
        ?array $pageHashes = null,
    ): array {
        if (null !== $pageHashes && $pageHashes === []) {
            return [];
        }

        $qb = $this->createQueryBuilder('a')
            ->andWhere('a.property = :property')
            ->setParameter('property', $property)
            ->orderBy('a.actionDate', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults($limit);

        if (null !== $type && '' !== $type) {
            $qb->andWhere('a.type = :type')->setParameter('type', $type);
        }
        if (null !== $status && '' !== $status) {
            $qb->andWhere('a.status = :status')->setParameter('status', $status);
        }
        if (null !== $section && '' !== $section) {
            $qb->andWhere('a.section = :section')->setParameter('section', $section);
        }
        if (null !== $urlPrefix && '' !== $urlPrefix) {
            $qb->andWhere('a.pageUrl LIKE :prefix')->setParameter('prefix', $urlPrefix.'%');
        }
        if (null !== $pageHashes) {
            $qb->andWhere('a.pageHash IN (:hashes)')->setParameter('hashes', $pageHashes);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @return list<OptimizationAction>
     */
    public function findDoneForCorrelation(GscProperty $property, int $limit = 50): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.property = :property')
            ->andWhere('a.status = :status')
            ->setParameter('property', $property)
            ->setParameter('status', OptimizationAction::STATUS_DONE)
            ->orderBy('a.actionDate', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<OptimizationAction>
     */
    public function findRecentForPrompt(GscProperty $property, int $limit = 20): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.property = :property')
            ->andWhere('a.status != :cancelled')
            ->setParameter('property', $property)
            ->setParameter('cancelled', OptimizationAction::STATUS_CANCELLED)
            ->orderBy('a.actionDate', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * @param list<string>|null $pageHashes
     *
     * @return list<array{type: string, cnt: string|int}>
     */
    public function countByType(GscProperty $property, ?array $pageHashes = null): array
    {
        if (null !== $pageHashes && $pageHashes === []) {
            return [];
        }

        $qb = $this->createQueryBuilder('a')
            ->select('a.type AS type', 'COUNT(a.id) AS cnt')
            ->andWhere('a.property = :property')
            ->andWhere('a.status != :cancelled')
            ->setParameter('property', $property)
            ->setParameter('cancelled', OptimizationAction::STATUS_CANCELLED)
            ->groupBy('a.type');

        if (null !== $pageHashes) {
            $qb->andWhere('a.pageHash IN (:hashes)')->setParameter('hashes', $pageHashes);
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * @return list<string>
     */
    public function findDistinctSections(GscProperty $property): array
    {
        $rows = $this->createQueryBuilder('a')
            ->select('DISTINCT a.section AS section')
            ->andWhere('a.property = :property')
            ->andWhere('a.section IS NOT NULL')
            ->setParameter('property', $property)
            ->orderBy('a.section', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_values(array_filter(array_map(
            static fn (array $r): ?string => $r['section'] ?? null,
            $rows
        )));
    }
}
