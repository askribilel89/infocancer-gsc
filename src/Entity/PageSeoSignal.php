<?php

namespace App\Entity;

use App\Repository\PageSeoSignalRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: PageSeoSignalRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_PAGE_SEO_SIGNAL', columns: ['property_id', 'page_hash'])]
class PageSeoSignal
{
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

    #[ORM\Column]
    private bool $hasFaqSchema = false;

    #[ORM\Column]
    private bool $hasTitle = false;

    #[ORM\Column]
    private bool $hasMetaDescription = false;

    #[ORM\Column]
    private int $internalLinkCount = 0;

    #[ORM\Column(nullable: true)]
    private ?int $titleLength = null;

    #[ORM\Column(nullable: true)]
    private ?int $metaLength = null;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $detectedTitle = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $errorMessage = null;

    #[ORM\Column]
    private \DateTimeImmutable $scannedAt;

    public function __construct()
    {
        $this->scannedAt = new \DateTimeImmutable();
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

    public function hasFaqSchema(): bool
    {
        return $this->hasFaqSchema;
    }

    public function setHasFaqSchema(bool $hasFaqSchema): static
    {
        $this->hasFaqSchema = $hasFaqSchema;

        return $this;
    }

    public function hasTitle(): bool
    {
        return $this->hasTitle;
    }

    public function setHasTitle(bool $hasTitle): static
    {
        $this->hasTitle = $hasTitle;

        return $this;
    }

    public function hasMetaDescription(): bool
    {
        return $this->hasMetaDescription;
    }

    public function setHasMetaDescription(bool $hasMetaDescription): static
    {
        $this->hasMetaDescription = $hasMetaDescription;

        return $this;
    }

    public function getInternalLinkCount(): int
    {
        return $this->internalLinkCount;
    }

    public function setInternalLinkCount(int $internalLinkCount): static
    {
        $this->internalLinkCount = $internalLinkCount;

        return $this;
    }

    public function getTitleLength(): ?int
    {
        return $this->titleLength;
    }

    public function setTitleLength(?int $titleLength): static
    {
        $this->titleLength = $titleLength;

        return $this;
    }

    public function getMetaLength(): ?int
    {
        return $this->metaLength;
    }

    public function setMetaLength(?int $metaLength): static
    {
        $this->metaLength = $metaLength;

        return $this;
    }

    public function getDetectedTitle(): ?string
    {
        return $this->detectedTitle;
    }

    public function setDetectedTitle(?string $detectedTitle): static
    {
        $this->detectedTitle = $detectedTitle;

        return $this;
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

    public function getScannedAt(): \DateTimeImmutable
    {
        return $this->scannedAt;
    }

    public function setScannedAt(\DateTimeImmutable $scannedAt): static
    {
        $this->scannedAt = $scannedAt;

        return $this;
    }

    public function isSuccessful(): bool
    {
        return null === $this->errorMessage;
    }

    /**
     * @return list<string>
     */
    public function freins(): array
    {
        if (!$this->isSuccessful()) {
            return ['scan_error'];
        }

        $freins = [];
        if (!$this->hasFaqSchema) {
            $freins[] = 'faq_manquante';
        }
        if (!$this->hasTitle || ($this->titleLength !== null && ($this->titleLength < 20 || $this->titleLength > 70))) {
            $freins[] = 'title_faible';
        }
        if (!$this->hasMetaDescription || ($this->metaLength !== null && ($this->metaLength < 70 || $this->metaLength > 160))) {
            $freins[] = 'meta_faible';
        }
        if ($this->internalLinkCount < 3) {
            $freins[] = 'maillage_faible';
        }

        return $freins;
    }
}
