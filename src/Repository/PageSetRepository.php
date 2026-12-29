<?php

namespace App\Repository;

use App\Entity\GscProperty;
use App\Entity\PageSet;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PageSet>
 */
class PageSetRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PageSet::class);
    }

    /**
     * @return list<PageSet>
     */
    public function findForProperty(GscProperty $property): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.property = :property')
            ->setParameter('property', $property)
            ->orderBy('s.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findOneForProperty(int $id, GscProperty $property): ?PageSet
    {
        return $this->findOneBy(['id' => $id, 'property' => $property]);
    }
}
