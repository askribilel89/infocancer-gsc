<?php

namespace App\Repository;

use App\Entity\GscProperty;
use App\Entity\PageSeoSignal;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PageSeoSignal>
 */
class PageSeoSignalRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PageSeoSignal::class);
    }

    public function findOneByPropertyAndUrl(GscProperty $property, string $pageUrl): ?PageSeoSignal
    {
        return $this->findOneBy([
            'property' => $property,
            'pageHash' => hash('sha256', $pageUrl),
        ]);
    }

    /**
     * @param list<string>|null $pageHashes
     *
     * @return list<PageSeoSignal>
     */
    public function findLatestForProperty(GscProperty $property, int $limit = 100, ?array $pageHashes = null): array
    {
        if (null !== $pageHashes && $pageHashes === []) {
            return [];
        }

        $qb = $this->createQueryBuilder('s')
            ->andWhere('s.property = :property')
            ->setParameter('property', $property)
            ->orderBy('s.scannedAt', 'DESC')
            ->setMaxResults($limit);

        if (null !== $pageHashes) {
            $qb->andWhere('s.pageHash IN (:hashes)')->setParameter('hashes', $pageHashes);
        }

        return $qb->getQuery()->getResult();
    }

    public function countForProperty(GscProperty $property): int
    {
        return (int) $this->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->andWhere('s.property = :property')
            ->setParameter('property', $property)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return array{faq: int, title: int, meta: int, maillage: int, total: int, errors: int}
     */
    public function coverageStats(GscProperty $property): array
    {
        $signals = $this->findLatestForProperty($property, 500);
        $stats = [
            'faq' => 0,
            'title' => 0,
            'meta' => 0,
            'maillage' => 0,
            'total' => \count($signals),
            'errors' => 0,
        ];

        foreach ($signals as $signal) {
            if (!$signal->isSuccessful()) {
                ++$stats['errors'];
                continue;
            }
            if ($signal->hasFaqSchema()) {
                ++$stats['faq'];
            }
            if ($signal->hasTitle()) {
                ++$stats['title'];
            }
            if ($signal->hasMetaDescription()) {
                ++$stats['meta'];
            }
            if ($signal->getInternalLinkCount() >= 3) {
                ++$stats['maillage'];
            }
        }

        return $stats;
    }
}
