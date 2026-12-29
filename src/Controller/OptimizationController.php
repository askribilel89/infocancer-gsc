<?php

namespace App\Controller;

use App\Entity\GscProperty;
use App\Entity\OptimizationAction;
use App\Repository\GscPropertyRepository;
use App\Repository\OptimizationActionRepository;
use App\Repository\PageSeoSignalRepository;
use App\Service\Seo\ActionCorrelationService;
use App\Service\Seo\GscComparisonService;
use App\Service\Seo\PageSignalAuditor;
use App\Service\Seo\SiteTaxonomyService;
use App\Service\Seo\StructuralFrictionService;
use App\Service\Seo\TrackedPagesService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class OptimizationController extends AbstractController
{
    public function __construct(
        private readonly GscPropertyRepository $propertyRepository,
        private readonly OptimizationActionRepository $actionRepository,
        private readonly PageSeoSignalRepository $signalRepository,
        private readonly GscComparisonService $comparisonService,
        private readonly StructuralFrictionService $frictionService,
        private readonly ActionCorrelationService $correlationService,
        private readonly PageSignalAuditor $pageSignalAuditor,
        private readonly SiteTaxonomyService $taxonomy,
        private readonly TrackedPagesService $trackedPagesService,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/optimizations', name: 'app_optimizations_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->renderWorkspace($request, siteWide: true);
    }

    #[Route('/suivi/optimisations', name: 'app_suivi_optimizations', methods: ['GET'])]
    public function tracked(Request $request): Response
    {
        return $this->renderWorkspace($request, siteWide: false);
    }

    #[Route('/optimizations/new', name: 'app_optimizations_new', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $property = $this->requireActiveProperty();
        if ($property instanceof Response) {
            return $property;
        }

        $returnRoute = $this->resolveReturnRoute($request);

        if (!$this->isCsrfTokenValid('opt_action_create', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Jeton CSRF invalide.');

            return $this->redirectToRoute($returnRoute);
        }

        $pageUrl = trim($request->request->getString('page_url'));
        $type = $request->request->getString('type', OptimizationAction::TYPE_CONTENT);
        $status = $request->request->getString('status', OptimizationAction::STATUS_PLANNED);
        $notes = trim($request->request->getString('notes'));
        $dateRaw = $request->request->getString('action_date');

        if ('' === $pageUrl || !filter_var($pageUrl, \FILTER_VALIDATE_URL)) {
            $this->addFlash('error', 'URL de page invalide.');

            return $this->redirectToRoute($returnRoute);
        }
        if (!isset(OptimizationAction::TYPES[$type])) {
            $type = OptimizationAction::TYPE_OTHER;
        }
        if (!isset(OptimizationAction::STATUSES[$status])) {
            $status = OptimizationAction::STATUS_PLANNED;
        }

        try {
            $actionDate = new \DateTimeImmutable('' !== $dateRaw ? $dateRaw : 'today');
        } catch (\Exception) {
            $actionDate = new \DateTimeImmutable('today');
        }

        $action = new OptimizationAction();
        $action->setProperty($property);
        $action->setPageUrl($pageUrl);
        $action->setType($type);
        $action->setStatus($status);
        $action->setActionDate($actionDate);
        $action->setNotes('' !== $notes ? $notes : null);
        $action->setSection($this->taxonomy->sectionFromUrl($pageUrl));
        $action->setTemplateGuess($this->taxonomy->templateFromUrl($pageUrl));

        $this->entityManager->persist($action);
        $this->entityManager->flush();

        $this->addFlash('success', 'Action d’optimisation enregistrée.');

        return $this->redirectToRoute($returnRoute);
    }

    #[Route('/optimizations/{id}/update', name: 'app_optimizations_update', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $request): Response
    {
        $property = $this->requireActiveProperty();
        if ($property instanceof Response) {
            return $property;
        }

        $returnRoute = $this->resolveReturnRoute($request);

        if (!$this->isCsrfTokenValid('opt_action_update_'.$id, $request->request->getString('_token'))) {
            $this->addFlash('error', 'Jeton CSRF invalide.');

            return $this->redirectToRoute($returnRoute);
        }

        $action = $this->actionRepository->find($id);
        if (null === $action || $action->getProperty()?->getId() !== $property->getId()) {
            $this->addFlash('error', 'Action introuvable.');

            return $this->redirectToRoute($returnRoute);
        }

        $status = $request->request->getString('status');
        if (isset(OptimizationAction::STATUSES[$status])) {
            $action->setStatus($status);
        }
        $notes = trim($request->request->getString('notes'));
        $action->setNotes('' !== $notes ? $notes : null);
        $action->touch();
        $this->entityManager->flush();

        $this->addFlash('success', 'Action mise à jour.');

        return $this->redirectToRoute($returnRoute);
    }

    #[Route('/optimizations/{id}/delete', name: 'app_optimizations_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(int $id, Request $request): Response
    {
        $property = $this->requireActiveProperty();
        if ($property instanceof Response) {
            return $property;
        }

        $returnRoute = $this->resolveReturnRoute($request);

        if (!$this->isCsrfTokenValid('opt_action_delete_'.$id, $request->request->getString('_token'))) {
            $this->addFlash('error', 'Jeton CSRF invalide.');

            return $this->redirectToRoute($returnRoute);
        }

        $action = $this->actionRepository->find($id);
        if (null === $action || $action->getProperty()?->getId() !== $property->getId()) {
            $this->addFlash('error', 'Action introuvable.');

            return $this->redirectToRoute($returnRoute);
        }

        $this->entityManager->remove($action);
        $this->entityManager->flush();
        $this->addFlash('success', 'Action supprimée.');

        return $this->redirectToRoute($returnRoute);
    }

    #[Route('/optimizations/audit', name: 'app_optimizations_audit', methods: ['POST'])]
    public function audit(Request $request): Response
    {
        $property = $this->requireActiveProperty();
        if ($property instanceof Response) {
            return $property;
        }

        $returnRoute = $this->resolveReturnRoute($request);

        if (!$this->isCsrfTokenValid('opt_audit', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Jeton CSRF invalide.');

            return $this->redirectToRoute($returnRoute);
        }

        $days = max(7, min(90, $request->request->getInt('days', 28)));
        $forSuivi = 'suivi' === $request->request->getString('return_to');

        $urls = [];
        if ($forSuivi) {
            $group = $this->trackedPagesService->getOrCreate($property);
            $urls = $group->getPageUrls();
            if ($urls === []) {
                $this->addFlash('error', 'Ajoutez d’abord des pages au suivi.');

                return $this->redirectToRoute('app_suivi_index');
            }
        } else {
            $report = $this->comparisonService->buildReport(
                $property,
                $days,
                null,
                null,
                30,
                null,
                null,
                800,
                null,
            );
            foreach (array_merge($report->opportunities, $report->losers, $report->winners) as $row) {
                $urls[] = $row->page;
            }
            $urls = array_values(array_unique($urls));
        }

        $results = $this->pageSignalAuditor->auditUrls($property, $urls, $forSuivi ? min(20, \count($urls)) : 12);
        $ok = \count(array_filter($results, static fn ($s) => $s->isSuccessful()));

        $this->addFlash('success', sprintf('Audit structurel : %d/%d pages scannées.', $ok, \count($results)));

        return $this->redirectToRoute($returnRoute, ['days' => $days]);
    }

    private function renderWorkspace(Request $request, bool $siteWide): Response
    {
        $property = $this->requireActiveProperty();
        if ($property instanceof Response) {
            return $property;
        }

        $pageHashes = null;
        $group = null;
        $indexRoute = 'app_optimizations_index';

        if (!$siteWide) {
            $group = $this->trackedPagesService->getOrCreate($property);
            if (0 === $group->getItemCount()) {
                $this->addFlash('error', 'Ajoutez d’abord des pages au suivi.');

                return $this->redirectToRoute('app_suivi_index');
            }
            $pageHashes = $group->getPageHashes();
            $indexRoute = 'app_suivi_optimizations';
        }

        $type = $request->query->getString('type');
        $status = $request->query->getString('status');
        $section = $request->query->getString('section');
        $urlPrefix = $request->query->getString('url_prefix');
        $days = max(7, min(90, $request->query->getInt('days', 28)));

        $actions = $this->actionRepository->findFiltered(
            $property,
            '' !== $type ? $type : null,
            '' !== $status ? $status : null,
            '' !== $section ? $section : null,
            '' !== $urlPrefix ? $urlPrefix : null,
            100,
            $pageHashes,
        );

        $report = $this->comparisonService->buildReport(
            $property,
            $days,
            null,
            null,
            30,
            null,
            null,
            null !== $pageHashes ? max(100, \count($pageHashes)) : 800,
            $pageHashes,
        );
        $insights = $this->frictionService->build($property, $report, $pageHashes);
        $correlations = $this->correlationService->correlate($property, $days, 15, $pageHashes);

        $filterUrls = array_map(
            static fn ($row) => $row->page,
            array_merge($report->opportunities, $report->winners, $report->losers)
        );
        $sections = array_values(array_unique(array_merge(
            $this->taxonomy->discoverSections($filterUrls),
            $this->actionRepository->findDistinctSections($property),
        )));
        sort($sections);

        return $this->render('optimizations/index.html.twig', [
            'property' => $property,
            'group' => $group,
            'is_suivi' => !$siteWide,
            'index_route' => $indexRoute,
            'return_to' => $siteWide ? 'site' : 'suivi',
            'actions' => $actions,
            'insights' => $insights,
            'correlations' => $correlations,
            'types' => OptimizationAction::TYPES,
            'statuses' => OptimizationAction::STATUSES,
            'sections' => $sections,
            'signals' => $this->signalRepository->findLatestForProperty($property, 30, $pageHashes),
            'filters' => [
                'type' => $type,
                'status' => $status,
                'section' => $section,
                'url_prefix' => $urlPrefix,
                'days' => $days,
            ],
            'prefillUrl' => $request->query->getString('url'),
        ]);
    }

    private function resolveReturnRoute(Request $request): string
    {
        return 'suivi' === $request->request->getString('return_to')
            ? 'app_suivi_optimizations'
            : 'app_optimizations_index';
    }

    private function requireActiveProperty(): GscProperty|Response
    {
        $property = $this->propertyRepository->findActive();
        if (null === $property) {
            $this->addFlash('error', 'Activez d’abord une propriété GSC.');

            return $this->redirectToRoute('app_gsc_index');
        }

        return $property;
    }
}
