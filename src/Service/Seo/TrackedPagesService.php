<?php

namespace App\Service\Seo;

use App\Entity\GscProperty;
use App\Entity\PageSet;
use App\Entity\PageSetItem;
use App\Repository\PageSetRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Un seul groupe de pages suivi par propriété (pas de multi-ensembles).
 */
class TrackedPagesService
{
    public const GROUP_NAME = 'Suivi';

    public function __construct(
        private readonly PageSetRepository $pageSetRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function getOrCreate(GscProperty $property): PageSet
    {
        $existing = $this->pageSetRepository->findForProperty($property);
        if ($existing !== []) {
            // Un seul groupe : on garde le premier, on ignore les autres en UI.
            return $existing[0];
        }

        $set = new PageSet();
        $set->setProperty($property);
        $set->setName(self::GROUP_NAME);
        $set->setDescription('Groupe unique de pages à suivre (rapport et IA dédiés).');
        $this->entityManager->persist($set);
        $this->entityManager->flush();

        return $set;
    }

    /**
     * @param list<string> $urls
     *
     * @return array{added: int, skipped: int}
     */
    public function addUrls(PageSet $set, array $urls): array
    {
        $added = 0;
        $skipped = 0;
        $existing = [];
        foreach ($set->getItems() as $item) {
            $existing[$item->getPageHash()] = true;
        }

        foreach ($urls as $raw) {
            $url = trim($raw);
            if ('' === $url) {
                continue;
            }
            if (!filter_var($url, \FILTER_VALIDATE_URL)) {
                ++$skipped;
                continue;
            }
            $hash = hash('sha256', $url);
            if (isset($existing[$hash])) {
                ++$skipped;
                continue;
            }
            $item = new PageSetItem();
            $item->setPageUrl($url);
            $set->addItem($item);
            $existing[$hash] = true;
            ++$added;
        }

        if ($added > 0) {
            $set->touch();
            $this->entityManager->flush();
        }

        return ['added' => $added, 'skipped' => $skipped];
    }

    public function removeItem(PageSet $set, int $itemId): bool
    {
        foreach ($set->getItems() as $item) {
            if ($item->getId() === $itemId) {
                $set->removeItem($item);
                $this->entityManager->remove($item);
                $set->touch();
                $this->entityManager->flush();

                return true;
            }
        }

        return false;
    }
}
