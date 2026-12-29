<?php

namespace App\Entity;

use App\Repository\PageSetItemRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: PageSetItemRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_PAGE_SET_ITEM', columns: ['page_set_id', 'page_hash'])]
class PageSetItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?PageSet $pageSet = null;

    #[ORM\Column(length: 2048)]
    private string $pageUrl = '';

    #[ORM\Column(length: 64)]
    private string $pageHash = '';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPageSet(): ?PageSet
    {
        return $this->pageSet;
    }

    public function setPageSet(?PageSet $pageSet): static
    {
        $this->pageSet = $pageSet;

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

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
