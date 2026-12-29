<?php

namespace App\Entity;

use App\Repository\GscPageMetricRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: GscPageMetricRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_GSC_PAGE_METRIC', fields: ['property', 'date', 'pageHash', 'device'])]
#[ORM\Index(name: 'IDX_GSC_PAGE_METRIC_DATE', columns: ['date'])]
class GscPageMetric
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'pageMetrics')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?GscProperty $property = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $date;

    #[ORM\Column(length: 2048)]
    private string $page = '';

    #[ORM\Column(length: 64)]
    private string $pageHash = '';

    #[ORM\Column(length: 16)]
    private string $device = 'ALL';

    #[ORM\Column]
    private int $clicks = 0;

    #[ORM\Column]
    private int $impressions = 0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $ctr = 0.0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $position = 0.0;

    public function __construct()
    {
        $this->date = new \DateTimeImmutable('today');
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

    public function getDate(): \DateTimeImmutable
    {
        return $this->date;
    }

    public function setDate(\DateTimeImmutable $date): static
    {
        $this->date = $date;

        return $this;
    }

    public function getPage(): string
    {
        return $this->page;
    }

    public function setPage(string $page): static
    {
        $this->page = $page;
        $this->pageHash = hash('sha256', $page);

        return $this;
    }

    public function getPageHash(): string
    {
        return $this->pageHash;
    }

    public function getDevice(): string
    {
        return $this->device;
    }

    public function setDevice(string $device): static
    {
        $this->device = $device;

        return $this;
    }

    public function getClicks(): int
    {
        return $this->clicks;
    }

    public function setClicks(int $clicks): static
    {
        $this->clicks = $clicks;

        return $this;
    }

    public function getImpressions(): int
    {
        return $this->impressions;
    }

    public function setImpressions(int $impressions): static
    {
        $this->impressions = $impressions;

        return $this;
    }

    public function getCtr(): float
    {
        return $this->ctr;
    }

    public function setCtr(float $ctr): static
    {
        $this->ctr = $ctr;

        return $this;
    }

    public function getPosition(): float
    {
        return $this->position;
    }

    public function setPosition(float $position): static
    {
        $this->position = $position;

        return $this;
    }
}
