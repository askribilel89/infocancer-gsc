<?php

namespace App\Entity;

use App\Repository\GscPropertyRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: GscPropertyRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_GSC_SITE_URL', fields: ['siteUrl'])]
class GscProperty
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'properties')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?GscConnection $connection = null;

    #[ORM\Column(length: 512)]
    private string $siteUrl = '';

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $permissionLevel = null;

    #[ORM\Column]
    private bool $isActive = false;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSyncedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, GscSyncRun> */
    #[ORM\OneToMany(targetEntity: GscSyncRun::class, mappedBy: 'property', orphanRemoval: true)]
    private Collection $syncRuns;

    /** @var Collection<int, GscPageMetric> */
    #[ORM\OneToMany(targetEntity: GscPageMetric::class, mappedBy: 'property', orphanRemoval: true)]
    private Collection $pageMetrics;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->syncRuns = new ArrayCollection();
        $this->pageMetrics = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getConnection(): ?GscConnection
    {
        return $this->connection;
    }

    public function setConnection(?GscConnection $connection): static
    {
        $this->connection = $connection;

        return $this;
    }

    public function getSiteUrl(): string
    {
        return $this->siteUrl;
    }

    public function setSiteUrl(string $siteUrl): static
    {
        $this->siteUrl = $siteUrl;

        return $this;
    }

    public function getPermissionLevel(): ?string
    {
        return $this->permissionLevel;
    }

    public function setPermissionLevel(?string $permissionLevel): static
    {
        $this->permissionLevel = $permissionLevel;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): static
    {
        $this->isActive = $isActive;

        return $this;
    }

    public function getLastSyncedAt(): ?\DateTimeImmutable
    {
        return $this->lastSyncedAt;
    }

    public function setLastSyncedAt(?\DateTimeImmutable $lastSyncedAt): static
    {
        $this->lastSyncedAt = $lastSyncedAt;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** @return Collection<int, GscSyncRun> */
    public function getSyncRuns(): Collection
    {
        return $this->syncRuns;
    }

    /** @return Collection<int, GscPageMetric> */
    public function getPageMetrics(): Collection
    {
        return $this->pageMetrics;
    }
}
