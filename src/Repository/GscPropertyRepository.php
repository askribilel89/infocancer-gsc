<?php

namespace App\Repository;

use App\Entity\GscProperty;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GscProperty>
 */
class GscPropertyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GscProperty::class);
    }

    public function findActive(): ?GscProperty
    {
        return $this->findOneBy(['isActive' => true]);
    }

    /**
     * @return list<GscProperty>
     */
    public function findAllOrdered(): array
    {
        return $this->createQueryBuilder('p')
            ->orderBy('p.siteUrl', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
