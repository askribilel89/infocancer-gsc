<?php

namespace App\Entity;

use App\Repository\AiReportRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: AiReportRepository::class)]
#[ORM\Index(name: 'IDX_AI_REPORT_CREATED', columns: ['created_at'])]
class AiReport
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_OK = 'ok';
    public const STATUS_ERROR = 'error';

    public const SCOPE_SITE = 'site';
    public const SCOPE_SUIVI = 'suivi';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?GscProperty $property = null;

    /** Périmètre de l’analyse : site entier ou groupe suivi. */
    #[ORM\Column(length: 16)]
    private string $scope = self::SCOPE_SITE;

    #[ORM\Column]
    private int $days = 28;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $currentStart;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $currentEnd;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $previousStart;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $previousEnd;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $device = null;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $urlPrefix = null;

    #[ORM\Column(length: 128)]
    private string $model = '';

    #[ORM\Column(length: 16)]
    private string $status = self::STATUS_PENDING;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $errorMessage = null;

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $promptPayload = [];

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $contentJson = [];

    #[ORM\Column(type: Types::TEXT)]
    private string $contentText = '';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $now = new \DateTimeImmutable();
        $this->createdAt = $now;
        $this->currentStart = $now;
        $this->currentEnd = $now;
        $this->previousStart = $now;
        $this->previousEnd = $now;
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

    public function getScope(): string
    {
        return $this->scope;
    }

    public function setScope(string $scope): static
    {
        $this->scope = \in_array($scope, [self::SCOPE_SITE, self::SCOPE_SUIVI], true)
            ? $scope
            : self::SCOPE_SITE;

        return $this;
    }

    public function isSuiviScope(): bool
    {
        return self::SCOPE_SUIVI === $this->scope;
    }

    public function getScopeLabel(): string
    {
        return self::SCOPE_SUIVI === $this->scope ? 'Pages suivies' : 'Tout le site';
    }

    public function getDays(): int
    {
        return $this->days;
    }

    public function setDays(int $days): static
    {
        $this->days = $days;

        return $this;
    }

    public function getCurrentStart(): \DateTimeImmutable
    {
        return $this->currentStart;
    }

    public function setCurrentStart(\DateTimeImmutable $currentStart): static
    {
        $this->currentStart = $currentStart;

        return $this;
    }

    public function getCurrentEnd(): \DateTimeImmutable
    {
        return $this->currentEnd;
    }

    public function setCurrentEnd(\DateTimeImmutable $currentEnd): static
    {
        $this->currentEnd = $currentEnd;

        return $this;
    }

    public function getPreviousStart(): \DateTimeImmutable
    {
        return $this->previousStart;
    }

    public function setPreviousStart(\DateTimeImmutable $previousStart): static
    {
        $this->previousStart = $previousStart;

        return $this;
    }

    public function getPreviousEnd(): \DateTimeImmutable
    {
        return $this->previousEnd;
    }

    public function setPreviousEnd(\DateTimeImmutable $previousEnd): static
    {
        $this->previousEnd = $previousEnd;

        return $this;
    }

    public function getDevice(): ?string
    {
        return $this->device;
    }

    public function setDevice(?string $device): static
    {
        $this->device = $device;

        return $this;
    }

    public function getUrlPrefix(): ?string
    {
        return $this->urlPrefix;
    }

    public function setUrlPrefix(?string $urlPrefix): static
    {
        $this->urlPrefix = $urlPrefix;

        return $this;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function setModel(string $model): static
    {
        $this->model = $model;

        return $this;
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

    public function isOk(): bool
    {
        return self::STATUS_OK === $this->status;
    }

    public function isPending(): bool
    {
        return self::STATUS_PENDING === $this->status;
    }

    public function isRunning(): bool
    {
        return self::STATUS_RUNNING === $this->status;
    }

    public function isInProgress(): bool
    {
        return $this->isPending() || $this->isRunning();
    }

    public function getStatusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'En file d’attente',
            self::STATUS_RUNNING => 'En cours',
            self::STATUS_OK => 'Terminée',
            self::STATUS_ERROR => 'Erreur',
            default => $this->status,
        };
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    public function setErrorMessage(?string $errorMessage): static
    {
        $this->errorMessage = $errorMessage;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getPromptPayload(): array
    {
        return $this->promptPayload;
    }

    /** @param array<string, mixed> $promptPayload */
    public function setPromptPayload(array $promptPayload): static
    {
        $this->promptPayload = $promptPayload;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getContentJson(): array
    {
        return $this->contentJson;
    }

    /** @param array<string, mixed> $contentJson */
    public function setContentJson(array $contentJson): static
    {
        $this->contentJson = $contentJson;

        return $this;
    }

    public function getContentText(): string
    {
        return $this->contentText;
    }

    public function setContentText(string $contentText): static
    {
        $this->contentText = $contentText;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
