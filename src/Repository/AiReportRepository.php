<?php

namespace App\Repository;

use App\Entity\AiReport;
use App\Entity\GscProperty;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AiReport>
 */
class AiReportRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AiReport::class);
    }

    /**
     * @return list<AiReport>
     */
    public function findLatestForProperty(GscProperty $property, int $limit = 10, ?string $scope = null): array
    {
        $qb = $this->createQueryBuilder('r')
            ->andWhere('r.property = :property')
            ->setParameter('property', $property)
            ->orderBy('r.createdAt', 'DESC')
            ->setMaxResults($limit);

        if (null !== $scope && '' !== $scope) {
            $qb->andWhere('r.scope = :scope')->setParameter('scope', $scope);
        }

        return $qb->getQuery()->getResult();
    }

    public function findOneForProperty(int $id, GscProperty $property, ?string $scope = null): ?AiReport
    {
        $criteria = ['id' => $id, 'property' => $property];
        if (null !== $scope && '' !== $scope) {
            $criteria['scope'] = $scope;
        }

        return $this->findOneBy($criteria);
    }
}
