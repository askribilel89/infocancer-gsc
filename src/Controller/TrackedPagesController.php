<?php

namespace App\Controller;

use App\Entity\AiReport;
use App\Repository\AiReportRepository;
use App\Repository\GscPropertyRepository;
use App\Service\Ai\AiReportGenerator;
use App\Service\Seo\GscComparisonService;
use App\Service\Seo\PageComparisonRow;
use App\Service\Seo\TrackedPagesService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/suivi')]
class TrackedPagesController extends AbstractController
{
    use AiRequestTrait;

    public function __construct(
        private readonly GscPropertyRepository $propertyRepository,
        private readonly TrackedPagesService $trackedPagesService,
        private readonly GscComparisonService $comparisonService,
        private readonly AiReportGenerator $aiReportGenerator,
        private readonly AiReportRepository $aiReportRepository,
    ) {
    }

    #[Route('', name: 'app_suivi_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $property = $this->requireActiveProperty();
        if ($property instanceof Response) {
            return $property;
        }

        $group = $this->trackedPagesService->getOrCreate($property);

        return $this->render('suivi/index.html.twig', [
            'property' => $property,
            'group' => $group,
            'prefillUrl' => $request->query->getString('url'),
        ]);
    }

    #[Route('/add', name: 'app_suivi_add', methods: ['POST'])]
    public function add(Request $request): Response
    {
        $property = $this->requireActiveProperty();
        if ($property instanceof Response) {
            return $property;
        }

        if (!$this->isCsrfTokenValid('suivi_add', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Jeton CSRF invalide.');

            return $this->redirectToRoute('app_suivi_index');
        }

        $group = $this->trackedPagesService->getOrCreate($property);
        $raw = $request->request->getString('urls');
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $single = trim($request->request->getString('url'));
        if ('' !== $single) {
            $lines[] = $single;
        }

        $result = $this->trackedPagesService->addUrls($group, $lines);
        if ($result['added'] > 0) {
            $this->addFlash('success', sprintf('%d page(s) ajoutée(s) au suivi.', $result['added']));
        }
        if ($result['skipped'] > 0) {
            $this->addFlash('error', sprintf('%d ligne(s) ignorée(s) (invalide ou déjà présente).', $result['skipped']));
        }
        if (0 === $result['added'] && 0 === $result['skipped']) {
            $this->addFlash('error', 'Aucune URL fournie.');
        }

        return $this->redirectToRoute('app_suivi_index');
    }

    #[Route('/items/{itemId}/delete', name: 'app_suivi_item_delete', methods: ['POST'], requirements: ['itemId' => '\d+'])]
    public function deleteItem(int $itemId, Request $request): Response
    {
        $property = $this->requireActiveProperty();
        if ($property instanceof Response) {
            return $property;
        }

        if (!$this->isCsrfTokenValid('suivi_item_delete_'.$itemId, $request->request->getString('_token'))) {
            $this->addFlash('error', 'Jeton CSRF invalide.');

            return $this->redirectToRoute('app_suivi_index');
        }

        $group = $this->trackedPagesService->getOrCreate($property);
        if ($this->trackedPagesService->removeItem($group, $itemId)) {
            $this->addFlash('success', 'Page retirée du suivi.');
        } else {
            $this->addFlash('error', 'Page introuvable dans le suivi.');
        }

        return $this->redirectToRoute('app_suivi_index');
    }

    #[Route('/rapport', name: 'app_suivi_report', methods: ['GET'])]
    public function report(Request $request): Response
    {
        $property = $this->requireActiveProperty();
        if ($property instanceof Response) {
            return $property;
        }

        $group = $this->trackedPagesService->getOrCreate($property);
        if (0 === $group->getItemCount()) {
            $this->addFlash('error', 'Ajoutez d’abord des pages au suivi.');

            return $this->redirectToRoute('app_suivi_index');
        }

        $filters = $this->extractFilters($request);
        $hashes = $group->getPageHashes();

        $report = $this->comparisonService->buildReport(
            $property,
            $filters['days'],
            'ALL' === $filters['device'] || '' === $filters['device'] ? null : $filters['device'],
            null,
            50,
            null,
            null,
            max(100, \count($hashes)),
            $hashes,
        );

        return $this->render('suivi/report.html.twig', [
            'property' => $property,
            'group' => $group,
            'report' => $report,
            'filters' => $filters,
        ]);
    }

    #[Route('/rapport/ia', name: 'app_suivi_ai', methods: ['GET'])]
    public function ai(Request $request): Response
    {
        $property = $this->requireActiveProperty();
        if ($property instanceof Response) {
            return $property;
        }

        $group = $this->trackedPagesService->getOrCreate($property);
        if (0 === $group->getItemCount()) {
            $this->addFlash('error', 'Ajoutez d’abord des pages au suivi.');

            return $this->redirectToRoute('app_suivi_index');
        }

        $filters = $this->extractFilters($request);
        $viewAiId = $request->query->getInt('ai');

        $aiHistory = $this->aiReportRepository->findLatestForProperty($property, 10, AiReport::SCOPE_SUIVI);
        $selectedAi = null;
        if ($viewAiId > 0) {
            $selectedAi = $this->aiReportRepository->findOneForProperty($viewAiId, $property, AiReport::SCOPE_SUIVI);
        }
        if (null === $selectedAi && $aiHistory !== []) {
            $selectedAi = $aiHistory[0];
        }

        return $this->render('suivi/ai.html.twig', [
            'property' => $property,
            'group' => $group,
            'filters' => $filters,
            'aiConfigured' => $this->aiReportGenerator->isConfigured(),
            'aiHistory' => $aiHistory,
            'selectedAi' => $selectedAi,
            'pageProgress' => $selectedAi ? $this->aiReportGenerator->progress($selectedAi) : null,
            'ai_scope' => AiReport::SCOPE_SUIVI,
            'ai_scope_label' => 'Pages suivies',
        ]);
    }

    #[Route('/rapport/ia/generate', name: 'app_suivi_ai_generate', methods: ['POST'])]
    public function generateAi(Request $request): Response
    {
        $property = $this->requireActiveProperty();
        if ($property instanceof Response) {
            return $property;
        }

        if (!$this->isCsrfTokenValid('suivi_ai_generate', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Jeton CSRF invalide.');

            return $this->redirectToRoute('app_suivi_ai');
        }

        if (!$this->aiReportGenerator->isConfigured()) {
            $this->addFlash('error', 'Gemini n’est pas configuré (GEMINI_API_KEY).');

            return $this->redirectToRoute('app_suivi_ai');
        }

        $group = $this->trackedPagesService->getOrCreate($property);
        if (0 === $group->getItemCount()) {
            $this->addFlash('error', 'Ajoutez d’abord des pages au suivi.');

            return $this->redirectToRoute('app_suivi_index');
        }

        $filters = [
            'days' => max(1, min(90, $request->request->getInt('days', 28))),
            'device' => $request->request->getString('device', 'ALL'),
        ];

        if ($response = $this->checkAiStart($request)) {
            return $response;
        }
        $aiReport = $this->aiReportGenerator->generateForWeb(
            $property,
            $filters['days'],
            'ALL' === $filters['device'] || '' === $filters['device'] ? null : $filters['device'],
            null,
            AiReport::SCOPE_SUIVI,
            null,
            null,
            'Groupe suivi',
            steps: $request->isXmlHttpRequest(),
        );

        $url = $this->generateUrl('app_suivi_ai', array_merge($filters, [
            'ai' => $aiReport->getId(),
        ]));
        if ($request->isXmlHttpRequest()) {
            return $this->rememberAiStart($request, $aiReport, $url);
        }

        return $this->redirect($url, Response::HTTP_SEE_OTHER);
    }

    #[Route('/rapport/csv', name: 'app_suivi_report_csv', methods: ['GET'])]
    public function csv(Request $request): Response
    {
        $property = $this->requireActiveProperty();
        if ($property instanceof Response) {
            return $property;
        }

        $group = $this->trackedPagesService->getOrCreate($property);
        $filters = $this->extractFilters($request);
        $csvSection = $request->query->getString('csv_section', 'all');
        $hashes = $group->getPageHashes();

        $report = $this->comparisonService->buildReport(
            $property,
            $filters['days'],
            'ALL' === $filters['device'] || '' === $filters['device'] ? null : $filters['device'],
            null,
            5000,
            null,
            null,
            max(100, \count($hashes)),
            $hashes,
        );

        $rows = match ($csvSection) {
            'winners' => $report->winners,
            'losers' => $report->losers,
            'opportunities' => $report->opportunities,
            'consolidate' => $report->toConsolidate,
            'impact' => array_map(static fn (array $i) => $i['row'], $report->impactRanked),
            default => $report->all,
        };

        $filename = sprintf('rapport-suivi-%sj-%s.csv', $filters['days'], (new \DateTimeImmutable())->format('Ymd-His'));
        $response = new StreamedResponse(function () use ($rows, $report): void {
            $handle = fopen('php://output', 'w');
            if (false === $handle) {
                return;
            }
            fprintf($handle, \chr(0xEF).\chr(0xBB).\chr(0xBF));
            fputcsv($handle, [
                'page', 'clics_courante', 'clics_precedente', 'delta_clics',
                'impressions_courante', 'impressions_precedente', 'delta_impressions',
                'ctr_courante', 'ctr_precedente', 'delta_ctr',
                'position_courante', 'position_precedente', 'delta_position',
            ], ';');
            foreach ($rows as $row) {
                /** @var PageComparisonRow $row */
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
                ], ';');
            }
            fclose($handle);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$filename.'"');

        return $response;
    }

    /**
     * @return array{days: int, device: string}
     */
    private function extractFilters(Request $request): array
    {
        return [
            'days' => max(1, min(90, $request->query->getInt('days', 28))),
            'device' => $request->query->getString('device', 'ALL'),
        ];
    }

    private function requireActiveProperty(): \App\Entity\GscProperty|Response
    {
        $property = $this->propertyRepository->findActive();
        if (null === $property) {
            $this->addFlash('error', 'Activez d’abord une propriété GSC.');

            return $this->redirectToRoute('app_gsc_index');
        }

        return $property;
    }
}
