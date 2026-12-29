<?php

namespace App\Entity;

use App\Repository\PageSetRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: PageSetRepository::class)]
class PageSet
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?GscProperty $property = null;

    #[ORM\Column(length: 180)]
    private string $name = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @var Collection<int, PageSetItem> */
    #[ORM\OneToMany(targetEntity: PageSetItem::class, mappedBy: 'pageSet', orphanRemoval: true, cascade: ['persist'])]
    #[ORM\OrderBy(['createdAt' => 'DESC'])]
    private Collection $items;

    public function __construct()
    {
        $now = new \DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->items = new ArrayCollection();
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

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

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

    /** @return Collection<int, PageSetItem> */
    public function getItems(): Collection
    {
        return $this->items;
    }

    public function addItem(PageSetItem $item): static
    {
        if (!$this->items->contains($item)) {
            $this->items->add($item);
            $item->setPageSet($this);
        }

        return $this;
    }

    public function removeItem(PageSetItem $item): static
    {
        if ($this->items->removeElement($item) && $item->getPageSet() === $this) {
            $item->setPageSet(null);
        }

        return $this;
    }

    public function getItemCount(): int
    {
        return $this->items->count();
    }

    /**
     * @return list<string>
     */
    public function getPageUrls(): array
    {
        $urls = [];
        foreach ($this->items as $item) {
            $urls[] = $item->getPageUrl();
        }

        return $urls;
    }

    /**
     * @return list<string>
     */
    public function getPageHashes(): array
    {
        $hashes = [];
        foreach ($this->items as $item) {
            $hashes[] = $item->getPageHash();
        }

        return $hashes;
    }
}
