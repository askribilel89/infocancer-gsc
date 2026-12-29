<?php

namespace App\Entity;

use App\Repository\OptimizationActionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: OptimizationActionRepository::class)]
#[ORM\Index(name: 'IDX_OPT_ACTION_DATE', columns: ['action_date'])]
#[ORM\Index(name: 'IDX_OPT_ACTION_TYPE', columns: ['type'])]
#[ORM\Index(name: 'IDX_OPT_ACTION_HASH', columns: ['page_hash'])]
class OptimizationAction
{
    public const TYPE_FAQ = 'faq';
    public const TYPE_TITLE_META = 'title_meta';
    public const TYPE_MAILLAGE = 'maillage';
    public const TYPE_CONTENT = 'content';
    public const TYPE_TECHNICAL = 'technical';
    public const TYPE_OTHER = 'other';

    public const STATUS_PLANNED = 'planned';
    public const STATUS_DONE = 'done';
    public const STATUS_CANCELLED = 'cancelled';

    public const TYPES = [
        self::TYPE_FAQ => 'FAQ / données structurées',
        self::TYPE_TITLE_META => 'Title / Meta',
        self::TYPE_MAILLAGE => 'Maillage interne',
        self::TYPE_CONTENT => 'Contenu éditorial',
        self::TYPE_TECHNICAL => 'Technique',
        self::TYPE_OTHER => 'Autre',
    ];

    public const STATUSES = [
        self::STATUS_PLANNED => 'Planifiée',
        self::STATUS_DONE => 'Réalisée',
        self::STATUS_CANCELLED => 'Annulée',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?GscProperty $property = null;

    #[ORM\Column(length: 2048)]
    private string $pageUrl = '';

    #[ORM\Column(length: 64)]
    private string $pageHash = '';

    #[ORM\Column(length: 32)]
    private string $type = self::TYPE_CONTENT;

    #[ORM\Column(length: 16)]
    private string $status = self::STATUS_PLANNED;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $actionDate;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $notes = null;

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $section = null;

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $templateGuess = null;

    #[ORM\Column(nullable: true)]
    private ?float $impactScore = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $now = new \DateTimeImmutable();
        $this->actionDate = $now;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProperty(): ?GscProperty
    {
        return $this->property;
    }

    public function setProperty(?GscProperty $property): static
    {
        $this->property = $property;

        return $this;
    }

    public function getPageUrl(): string
    {
        return $this->pageUrl;
    }

    public function setPageUrl(string $pageUrl): static
    {
        $this->pageUrl = $pageUrl;
        $this->pageHash = hash('sha256', $pageUrl);

        return $this;
    }

    public function getPageHash(): string
    {
        return $this->pageHash;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function getTypeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getStatusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function getActionDate(): \DateTimeImmutable
    {
        return $this->actionDate;
    }

    public function setActionDate(\DateTimeImmutable $actionDate): static
    {
        $this->actionDate = $actionDate;

        return $this;
    }

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function setNotes(?string $notes): static
    {
        $this->notes = $notes;

        return $this;
    }

    public function getSection(): ?string
    {
        return $this->section;
    }

    public function setSection(?string $section): static
    {
        $this->section = $section;

        return $this;
    }

    public function getTemplateGuess(): ?string
    {
        return $this->templateGuess;
    }

    public function setTemplateGuess(?string $templateGuess): static
    {
        $this->templateGuess = $templateGuess;

        return $this;
    }

    public function getImpactScore(): ?float
    {
        return $this->impactScore;
    }

    public function setImpactScore(?float $impactScore): static
    {
        $this->impactScore = $impactScore;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function touch(): static
    {
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }
}
