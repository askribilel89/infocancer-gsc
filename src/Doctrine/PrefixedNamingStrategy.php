<?php

namespace App\Doctrine;

use Doctrine\ORM\Mapping\NamingStrategy;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;

/**
 * Préfixe toutes les tables Doctrine (utile si la BDD est partagée).
 */
final class PrefixedNamingStrategy implements NamingStrategy
{
    private NamingStrategy $inner;

    public function __construct(
        private readonly string $prefix,
        int $case = CASE_LOWER,
        bool $numberAware = true,
    ) {
        $this->inner = new UnderscoreNamingStrategy($case, $numberAware);
    }

    public function classToTableName(string $className): string
    {
        return $this->prefix.$this->inner->classToTableName($className);
    }

    public function propertyToColumnName(string $propertyName, string $className): string
    {
        return $this->inner->propertyToColumnName($propertyName, $className);
    }

    public function embeddedFieldToColumnName(
        string $propertyName,
        string $embeddedColumnName,
        string $className,
        string $embeddedClassName,
    ): string {
        return $this->inner->embeddedFieldToColumnName(
            $propertyName,
            $embeddedColumnName,
            $className,
            $embeddedClassName,
        );
    }

    public function referenceColumnName(): string
    {
        return $this->inner->referenceColumnName();
    }

    public function joinColumnName(string $propertyName, string $className): string
    {
        return $this->inner->joinColumnName($propertyName, $className);
    }

    public function joinTableName(string $sourceEntity, string $targetEntity, string $propertyName): string
    {
        return $this->prefix.$this->inner->joinTableName($sourceEntity, $targetEntity, $propertyName);
    }

    public function joinKeyColumnName(string $entityName, string|null $referencedColumnName): string
    {
        return $this->inner->joinKeyColumnName($entityName, $referencedColumnName);
    }
}
