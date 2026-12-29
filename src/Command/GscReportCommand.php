<?php

namespace App\Command;

use App\Repository\GscPropertyRepository;
use App\Service\Seo\GscComparisonService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:gsc:report',
    description: 'Génère un résumé du rapport comparatif GSC (utile pour cron / Task Scheduler)',
)]
class GscReportCommand extends Command
{
    public function __construct(
        private readonly GscPropertyRepository $propertyRepository,
        private readonly GscComparisonService $comparisonService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', 'd', InputOption::VALUE_REQUIRED, 'Nombre de jours à comparer', '28');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $property = $this->propertyRepository->findActive();
        if (null === $property) {
            $io->error('Aucune propriété GSC active.');

            return Command::FAILURE;
        }

        $days = max(1, min(90, (int) $input->getOption('days')));
        $report = $this->comparisonService->buildReport($property, $days);

        $io->title(sprintf('Rapport comparatif — %d jours', $days));
        $io->text(sprintf('Propriété : %s', $property->getSiteUrl()));
        $io->text(sprintf(
            'Courante : %s → %s | Précédente : %s → %s',
            $report->period->currentStart->format('Y-m-d'),
            $report->period->currentEnd->format('Y-m-d'),
            $report->period->previousStart->format('Y-m-d'),
            $report->period->previousEnd->format('Y-m-d'),
        ));

        $io->table(
            ['Métrique', 'Courante', 'Précédente', 'Δ'],
            [
                ['Clics', $report->totalClicksCurrent, $report->totalClicksPrevious, $report->deltaClicks()],
                ['Impressions', $report->totalImpressionsCurrent, $report->totalImpressionsPrevious, $report->deltaImpressions()],
                ['CTR %', round($report->avgCtrCurrent * 100, 2), round($report->avgCtrPrevious * 100, 2), round(($report->avgCtrCurrent - $report->avgCtrPrevious) * 100, 2)],
                ['Position', round($report->avgPositionCurrent, 1), round($report->avgPositionPrevious, 1), round($report->avgPositionCurrent - $report->avgPositionPrevious, 1)],
            ]
        );

        $io->listing([
            sprintf('Winners : %d', \count($report->winners)),
            sprintf('Losers : %d', \count($report->losers)),
            sprintf('Opportunités : %d', \count($report->opportunities)),
            sprintf('À consolider : %d', \count($report->toConsolidate)),
        ]);

        $io->success('Rapport calculé. UI : /gsc/report');

        return Command::SUCCESS;
    }
}
