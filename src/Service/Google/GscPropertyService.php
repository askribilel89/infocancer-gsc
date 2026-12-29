<?php

namespace App\Service\Google;

use App\Entity\GscConnection;
use App\Entity\GscProperty;
use App\Repository\GscPropertyRepository;
use Doctrine\ORM\EntityManagerInterface;
use Google\Service\SearchConsole\WmxSite;

class GscPropertyService
{
    public function __construct(
        private readonly GoogleOAuthService $googleOAuthService,
        private readonly GscPropertyRepository $propertyRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return list<GscProperty>
     */
    public function refreshFromGoogle(GscConnection $connection): array
    {
        $searchConsole = $this->googleOAuthService->createSearchConsole($connection);
        $sitesList = $searchConsole->sites->listSites();
        $remoteUrls = [];

        /** @var WmxSite $site */
        foreach ($sitesList->getSiteEntry() ?? [] as $site) {
            $siteUrl = (string) $site->getSiteUrl();
            $remoteUrls[$siteUrl] = true;

            $property = $this->propertyRepository->findOneBy(['siteUrl' => $siteUrl]) ?? new GscProperty();
            $property->setConnection($connection);
            $property->setSiteUrl($siteUrl);
            $property->setPermissionLevel($site->getPermissionLevel());
            $this->entityManager->persist($property);
        }

        foreach ($this->propertyRepository->findAll() as $existing) {
            if (!isset($remoteUrls[$existing->getSiteUrl()])) {
                $this->entityManager->remove($existing);
            }
        }

        $this->entityManager->flush();

        return $this->propertyRepository->findAllOrdered();
    }

    public function activate(GscProperty $property): void
    {
        foreach ($this->propertyRepository->findAll() as $item) {
            $item->setIsActive($item->getId() === $property->getId());
        }
        $this->entityManager->flush();
    }
}
