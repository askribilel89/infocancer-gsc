<?php

namespace App\Command;

use App\Entity\AiReport;
use App\Repository\GscPropertyRepository;
use App\Service\Ai\AiReportGenerator;
use App\Service\Seo\GscComparisonService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:gsc:ai-report',
    description: 'Génère une analyse IA (Gemini) à partir du rapport comparatif GSC',
)]
class GscAiReportCommand extends Command
{
    public function __construct(
        private readonly GscPropertyRepository $propertyRepository,
        private readonly GscComparisonService $comparisonService,
        private readonly AiReportGenerator $aiReportGenerator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Nombre de jours à comparer', '28')
            ->addOption('device', null, InputOption::VALUE_REQUIRED, 'DESKTOP|MOBILE|TABLET (ou ALL)', 'ALL')
            ->addOption('url-prefix', null, InputOption::VALUE_REQUIRED, 'Filtrer par préfixe URL', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->aiReportGenerator->isConfigured()) {
            $io->error('GEMINI_API_KEY manquante dans .env.local');

            return Command::FAILURE;
        }

        $property = $this->propertyRepository->findActive();
        if (null === $property) {
            $io->error('Aucune propriété GSC active.');

            return Command::FAILURE;
        }

        $days = max(1, min(90, (int) $input->getOption('days')));
        $deviceOpt = (string) $input->getOption('device');
        $urlPrefix = (string) $input->getOption('url-prefix');
        $device = 'ALL' === strtoupper($deviceOpt) || '' === $deviceOpt ? null : strtoupper($deviceOpt);

        $io->section(sprintf('Rapport IA — %s (%d j)', $property->getSiteUrl(), $days));

        $report = $this->comparisonService->buildReport($property, $days, $device, '' !== $urlPrefix ? $urlPrefix : null);
        $aiReport = $this->aiReportGenerator->generate($property, $report, null, AiReport::SCOPE_SITE);

        if (!$aiReport->isOk()) {
            $io->error($aiReport->getErrorMessage() ?? 'Erreur IA');

            return Command::FAILURE;
        }

        $io->success(sprintf('Analyse #%d enregistrée (modèle %s)', $aiReport->getId(), $aiReport->getModel()));
        $io->writeln($aiReport->getContentText());

        return Command::SUCCESS;
    }
}
