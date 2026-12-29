<?php

namespace App\Command;

use App\Message\SyncGscPropertyMessage;
use App\Repository\GscPropertyRepository;
use App\Service\Google\GscSyncService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(
    name: 'app:gsc:sync',
    description: 'Synchronise les données Search Analytics d’une propriété GSC',
)]
class GscSyncCommand extends Command
{
    public function __construct(
        private readonly GscPropertyRepository $propertyRepository,
        private readonly GscSyncService $gscSyncService,
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('property', 'p', InputOption::VALUE_REQUIRED, 'ID de la propriété (défaut : active)')
            ->addOption('start', null, InputOption::VALUE_REQUIRED, 'Date de début Y-m-d')
            ->addOption('end', null, InputOption::VALUE_REQUIRED, 'Date de fin Y-m-d')
            ->addOption('async', null, InputOption::VALUE_NONE, 'Dispatcher via Messenger au lieu d’exécuter immédiatement');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $propertyId = $input->getOption('property');
        $property = $propertyId
            ? $this->propertyRepository->find((int) $propertyId)
            : $this->propertyRepository->findActive();

        if (null === $property) {
            $io->error('Aucune propriété GSC active trouvée.');

            return Command::FAILURE;
        }

        $start = $input->getOption('start') ? new \DateTimeImmutable((string) $input->getOption('start')) : null;
        $end = $input->getOption('end') ? new \DateTimeImmutable((string) $input->getOption('end')) : null;

        if ($input->getOption('async')) {
            $this->messageBus->dispatch(new SyncGscPropertyMessage(
                $property->getId(),
                $start?->format('Y-m-d'),
                $end?->format('Y-m-d'),
            ));
            $io->success(sprintf('Sync async dispatchée pour %s. Lancez : php bin/console messenger:consume async', $property->getSiteUrl()));

            return Command::SUCCESS;
        }

        $io->section(sprintf('Sync GSC : %s', $property->getSiteUrl()));
        $run = $this->gscSyncService->sync($property, $start, $end);
        $io->success(sprintf('Terminé — %d lignes importées (%s → %s).', $run->getRowsImported(), $run->getStartDate()->format('Y-m-d'), $run->getEndDate()->format('Y-m-d')));

        return Command::SUCCESS;
    }
}
