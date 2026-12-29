<?php

namespace App\MessageHandler;

use App\Message\SyncGscPropertyMessage;
use App\Repository\GscPropertyRepository;
use App\Repository\GscSyncRunRepository;
use App\Service\Google\GscSyncService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class SyncGscPropertyMessageHandler
{
    public function __construct(
        private readonly GscPropertyRepository $propertyRepository,
        private readonly GscSyncRunRepository $syncRunRepository,
        private readonly GscSyncService $gscSyncService,
    ) {
    }

    public function __invoke(SyncGscPropertyMessage $message): void
    {
        $property = $this->propertyRepository->find($message->propertyId);
        if (null === $property) {
            throw new \RuntimeException(sprintf('Propriété GSC #%d introuvable.', $message->propertyId));
        }

        $startDate = $message->startDate ? new \DateTimeImmutable($message->startDate) : null;
        $endDate = $message->endDate ? new \DateTimeImmutable($message->endDate) : null;

        $syncRun = null;
        if (null !== $message->syncRunId) {
            $syncRun = $this->syncRunRepository->find($message->syncRunId);
        }

        $this->gscSyncService->sync($property, $startDate, $endDate, $syncRun);
    }
}
