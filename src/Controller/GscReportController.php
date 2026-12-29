<?php

namespace App\Controller;

use App\Entity\AiReport;
use App\Repository\AiReportRepository;
use App\Repository\GscPropertyRepository;
use App\Service\Ai\AiReportGenerator;
use App\Service\Seo\GscComparisonService;
use App\Service\Seo\PageComparisonRow;
use App\Service\Seo\SiteTaxonomyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/gsc/report')]
class GscReportController extends AbstractController
{
    use AiRequestTrait;

    public function __construct(
        private readonly GscPropertyRepository $propertyRepository,
        private readonly GscComparisonService $comparisonService,
        private readonly AiReportGenerator $aiReportGenerator,
        private readonly AiReportRepository $aiReportRepository,
        private readonly SiteTaxonomyService $taxonomy,
    ) {
    }

    #[Route('', name: 'app_gsc_report', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $property = $this->propertyRepository->findActive();
        if (null === $property) {
            $this->addFlash('error', 'Activez d’abord une propriété GSC.');

            return $this->redirectToRoute('app_gsc_index');
        }

        $filters = $this->extractFilters($request);

        $report = $this->comparisonService->buildReport(
            $property,
            $filters['days'],
            'ALL' === $filters['device'] || '' === $filters['device'] ? null : $filters['device'],
            '' !== $filters['url_prefix'] ? $filters['url_prefix'] : null,
            50,
            '' !== $filters['site_section'] ? $filters['site_section'] : null,
            '' !== $filters['page_template'] ? $filters['page_template'] : null,
            GscComparisonService::DEFAULT_PAGE_LIMIT,
            null,
        );

        $filterUrls = array_map(
            static fn (PageComparisonRow $row): string => $row->page,
            array_merge($report->winners, $report->losers, $report->opportunities, $report->toConsolidate)
        );

        return $this->render('gsc/report.html.twig', [
            'property' => $property,
            'report' => $report,
            'filters' => $filters,
            'siteSections' => $this->taxonomy->discoverSections($filterUrls),
            'pageTemplates' => $this->taxonomy->discoverTemplates($filterUrls),
        ]);
    }

    #[Route('/ia', name: 'app_gsc_ai', methods: ['GET'])]
    public function ai(Request $request): Response
    {
        $property = $this->propertyRepository->findActive();
        if (null === $property) {
            $this->addFlash('error', 'Activez d’abord une propriété GSC.');

            return $this->redirectToRoute('app_gsc_index');
        }

        $filters = $this->extractFilters($request);
        $viewAiId = $request->query->getInt('ai');

        $aiHistory = $this->aiReportRepository->findLatestForProperty($property, 10, AiReport::SCOPE_SITE);
        $selectedAi = null;
        if ($viewAiId > 0) {
            $selectedAi = $this->aiReportRepository->findOneForProperty($viewAiId, $property, AiReport::SCOPE_SITE);
        }
        if (null === $selectedAi && $aiHistory !== []) {
            $selectedAi = $aiHistory[0];
        }

        return $this->render('gsc/ai.html.twig', [
            'property' => $property,
            'filters' => $filters,
            'aiConfigured' => $this->aiReportGenerator->isConfigured(),
            'aiHistory' => $aiHistory,
            'selectedAi' => $selectedAi,
            'pageProgress' => $selectedAi ? $this->aiReportGenerator->progress($selectedAi) : null,
            'ai_scope' => AiReport::SCOPE_SITE,
            'ai_scope_label' => 'Tout le site',
        ]);
    }

    #[Route('/ia/generate', name: 'app_gsc_report_ai_generate', methods: ['POST'])]
    public function generateAi(Request $request): Response
    {
        $property = $this->propertyRepository->findActive();
        if (null === $property) {
            $this->addFlash('error', 'Activez d’abord une propriété GSC.');

            return $this->redirectToRoute('app_gsc_index');
        }

        if (!$this->isCsrfTokenValid('ai_report_generate', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Jeton CSRF invalide.');

            return $this->redirectToRoute('app_gsc_ai');
        }

        if (!$this->aiReportGenerator->isConfigured()) {
            $this->addFlash('error', 'Gemini n’est pas configuré (GEMINI_API_KEY).');

            return $this->redirectToRoute('app_gsc_ai');
        }

        $filters = [
            'days' => max(1, min(90, $request->request->getInt('days', 28))),
            'device' => $request->request->getString('device', 'ALL'),
            'url_prefix' => $request->request->getString('url_prefix'),
            'site_section' => $request->request->getString('site_section'),
            'page_template' => $request->request->getString('page_template'),
        ];

        if ($response = $this->checkAiStart($request)) {
            return $response;
        }
        $aiReport = $this->aiReportGenerator->generateForWeb(
            $property,
            $filters['days'],
            'ALL' === $filters['device'] || '' === $filters['device'] ? null : $filters['device'],
            '' !== $filters['url_prefix'] ? $filters['url_prefix'] : null,
            AiReport::SCOPE_SITE,
            '' !== $filters['site_section'] ? $filters['site_section'] : null,
            '' !== $filters['page_template'] ? $filters['page_template'] : null,
            steps: $request->isXmlHttpRequest(),
        );

        $url = $this->generateUrl('app_gsc_ai', array_merge($filters, [
            'ai' => $aiReport->getId(),
        ]));
        if ($request->isXmlHttpRequest()) {
            return $this->rememberAiStart($request, $aiReport, $url);
        }

        return $this->redirect($url, Response::HTTP_SEE_OTHER);
    }

    #[Route('/csv', name: 'app_gsc_report_csv', methods: ['GET'])]
    public function csv(Request $request): Response
    {
        $property = $this->propertyRepository->findActive();
        if (null === $property) {
            $this->addFlash('error', 'Activez d’abord une propriété GSC.');

            return $this->redirectToRoute('app_gsc_index');
        }

        $filters = $this->extractFilters($request);
        $csvSection = $request->query->getString('csv_section', 'all');

        $report = $this->comparisonService->buildReport(
            $property,
            $filters['days'],
            'ALL' === $filters['device'] || '' === $filters['device'] ? null : $filters['device'],
            '' !== $filters['url_prefix'] ? $filters['url_prefix'] : null,
            5000,
            '' !== $filters['site_section'] ? $filters['site_section'] : null,
            '' !== $filters['page_template'] ? $filters['page_template'] : null,
            GscComparisonService::DEFAULT_PAGE_LIMIT,
            null,
        );

        $rows = match ($csvSection) {
            'winners' => $report->winners,
            'losers' => $report->losers,
            'opportunities' => $report->opportunities,
            'consolidate' => $report->toConsolidate,
            'impact' => array_map(static fn (array $i) => $i['row'], $report->impactRanked),
            default => $report->all,
        };

        $filename = sprintf(
            'rapport-gsc-%sj-%s-%s.csv',
            $filters['days'],
            $csvSection,
            (new \DateTimeImmutable())->format('Ymd-His')
        );

        $response = new StreamedResponse(function () use ($rows, $report): void {
            $handle = fopen('php://output', 'w');
            if (false === $handle) {
                return;
            }

            fprintf($handle, \chr(0xEF).\chr(0xBB).\chr(0xBF));
            fputcsv($handle, [
                'page',
                'clics_periode_courante',
                'clics_periode_precedente',
                'delta_clics',
                'impressions_courante',
                'impressions_precedente',
                'delta_impressions',
                'ctr_courante',
                'ctr_precedente',
                'delta_ctr',
                'position_courante',
                'position_precedente',
                'delta_position',
                'periode_courante',
                'periode_precedente',
            ], ';');

            $currentLabel = $report->period->currentStart->format('Y-m-d').' → '.$report->period->currentEnd->format('Y-m-d');
            $previousLabel = $report->period->previousStart->format('Y-m-d').' → '.$report->period->previousEnd->format('Y-m-d');

            /** @var PageComparisonRow $row */
            foreach ($rows as $row) {
                fputcsv($handle, [
                    $row->page,
                    $row->clicksCurrent,
                    $row->clicksPrevious,
                    $row->deltaClicks(),
                    $row->impressionsCurrent,
                    $row->impressionsPrevious,
                    $row->deltaImpressions(),
                    round($row->ctrCurrent * 100, 2).'%',
                    round($row->ctrPrevious * 100, 2).'%',
                    round($row->deltaCtr() * 100, 2).'%',
                    round($row->positionCurrent, 1),
                    round($row->positionPrevious, 1),
                    round($row->deltaPosition(), 1),
                    $currentLabel,
                    $previousLabel,
                ], ';');
            }

            fclose($handle);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$filename.'"');

        return $response;
    }

    /**
     * @return array{days: int, device: string, url_prefix: string, site_section: string, page_template: string}
     */
    private function extractFilters(Request $request): array
    {
        return [
            'days' => max(1, min(90, $request->query->getInt('days', 28))),
            'device' => $request->query->getString('device', 'ALL'),
            'url_prefix' => $request->query->getString('url_prefix'),
            'site_section' => $request->query->getString('site_section'),
            'page_template' => $request->query->getString('page_template'),
        ];
    }
}
