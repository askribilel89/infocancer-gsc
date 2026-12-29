<?php

namespace App\Controller;

use App\Entity\GscProperty;
use App\Repository\GscConnectionRepository;
use App\Repository\GscPageMetricRepository;
use App\Repository\GscPropertyRepository;
use App\Repository\GscSyncRunRepository;
use App\Service\Google\GoogleOAuthService;
use App\Service\Google\GscPropertyService;
use App\Service\Google\GscSyncService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

#[Route('/gsc')]
class GscController extends AbstractController
{
    public function __construct(
        private readonly GoogleOAuthService $googleOAuthService,
        private readonly GscPropertyService $gscPropertyService,
        private readonly GscSyncService $gscSyncService,
        private readonly GscConnectionRepository $connectionRepository,
        private readonly GscPropertyRepository $propertyRepository,
        private readonly GscSyncRunRepository $syncRunRepository,
        private readonly GscPageMetricRepository $pageMetricRepository,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        #[Autowire('%env(GOOGLE_REDIRECT_URI)%')]
        private readonly string $googleRedirectUri,
    ) {
    }

    #[Route('', name: 'app_gsc_index', methods: ['GET'])]
    public function index(): Response
    {
        $connection = $this->connectionRepository->findLatest();
        $properties = $this->propertyRepository->findAllOrdered();
        $active = $this->propertyRepository->findActive();

        return $this->render('gsc/index.html.twig', [
            'isConfigured' => $this->googleOAuthService->isConfigured(),
            'connection' => $connection,
            'properties' => $properties,
            'activeProperty' => $active,
            'syncRuns' => $this->syncRunRepository->findLatest(8),
            'metricCount' => $active ? $this->pageMetricRepository->countForProperty($active) : 0,
            'redirectUri' => $this->googleRedirectUri,
        ]);
    }

    #[Route('/oauth/connect', name: 'app_gsc_oauth_connect', methods: ['GET'])]
    public function oauthConnect(Request $request): Response
    {
        if (!$this->googleOAuthService->isConfigured()) {
            $this->addFlash('error', 'Configurez GOOGLE_CLIENT_ID et GOOGLE_CLIENT_SECRET dans .env.local.');

            return $this->redirectToRoute('app_gsc_index');
        }

        $state = bin2hex(random_bytes(16));
        $request->getSession()->set('gsc_oauth_state', $state);

        return $this->redirect($this->googleOAuthService->getAuthorizationUrl($state));
    }

    #[Route('/oauth/callback', name: 'app_gsc_oauth_callback', methods: ['GET'])]
    public function oauthCallback(Request $request): Response
    {
        $error = $request->query->getString('error');
        if ('' !== $error) {
            $this->addFlash('error', 'Autorisation Google refusée : '.$error);

            return $this->redirectToRoute('app_gsc_index');
        }

        $state = $request->query->getString('state');
        $expected = (string) $request->getSession()->get('gsc_oauth_state');
        $request->getSession()->remove('gsc_oauth_state');

        if ('' === $state || !hash_equals($expected, $state)) {
            $this->addFlash('error', 'État OAuth invalide. Réessayez la connexion.');

            return $this->redirectToRoute('app_gsc_index');
        }

        $code = $request->query->getString('code');
        if ('' === $code) {
            $this->addFlash('error', 'Code OAuth manquant.');

            return $this->redirectToRoute('app_gsc_index');
        }

        try {
            $connection = $this->googleOAuthService->handleCallback($code);
            $this->gscPropertyService->refreshFromGoogle($connection);
            $this->addFlash('success', 'Compte Google connecté. Sélectionnez une propriété à synchroniser.');
        } catch (\Throwable $e) {
            $this->addFlash('error', 'Connexion Google échouée : '.$e->getMessage());
        }

        return $this->redirectToRoute('app_gsc_index');
    }

    #[Route('/properties/refresh', name: 'app_gsc_properties_refresh', methods: ['POST'])]
    public function refreshProperties(Request $request): Response
    {
        $this->assertCsrf($request, 'gsc_refresh_properties');

        $connection = $this->connectionRepository->findLatest();
        if (null === $connection) {
            $this->addFlash('error', 'Connectez d’abord un compte Google.');

            return $this->redirectToRoute('app_gsc_index');
        }

        try {
            $this->gscPropertyService->refreshFromGoogle($connection);
            $this->addFlash('success', 'Liste des propriétés GSC actualisée.');
        } catch (\Throwable $e) {
            $this->addFlash('error', 'Actualisation impossible : '.$e->getMessage());
        }

        return $this->redirectToRoute('app_gsc_index');
    }

    #[Route('/properties/{id}/activate', name: 'app_gsc_property_activate', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function activateProperty(GscProperty $property, Request $request): Response
    {
        $this->assertCsrf($request, 'gsc_activate_'.$property->getId());
        $this->gscPropertyService->activate($property);
        $this->addFlash('success', sprintf('Propriété active : %s', $property->getSiteUrl()));

        return $this->redirectToRoute('app_gsc_index');
    }

    #[Route('/sync', name: 'app_gsc_sync', methods: ['POST'])]
    public function sync(Request $request): Response
    {
        $this->assertCsrf($request, 'gsc_sync');

        $property = $this->propertyRepository->findActive();
        if (null === $property) {
            $this->addFlash('error', 'Activez d’abord une propriété GSC.');

            return $this->redirectToRoute('app_gsc_index');
        }

        [$defaultStart, $defaultEnd] = $this->gscSyncService->createDefaultDateRange();
        $start = $request->request->getString('start') ?: $defaultStart->format('Y-m-d');
        $end = $request->request->getString('end') ?: $defaultEnd->format('Y-m-d');

        try {
            $startDate = new \DateTimeImmutable($start);
            $endDate = new \DateTimeImmutable($end);
        } catch (\Exception) {
            $this->addFlash('error', 'Dates invalides.');

            return $this->redirectToRoute('app_gsc_index');
        }

        if ($startDate > $endDate) {
            $this->addFlash('error', 'La date de début doit précéder la date de fin.');

            return $this->redirectToRoute('app_gsc_index');
        }

        $request->getSession()->save();
        try {
            $run = $this->gscSyncService->sync($property, $startDate, $endDate);
            $this->addFlash('success', sprintf(
                'Sync terminée : %d lignes (%s → %s).',
                $run->getRowsImported(),
                $run->getStartDate()->format('Y-m-d'),
                $run->getEndDate()->format('Y-m-d')
            ));
        } catch (\Throwable $e) {
            $this->addFlash('error', 'Sync échouée : '.$e->getMessage());
        }

        return $this->redirectToRoute('app_gsc_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/pages', name: 'app_gsc_pages', methods: ['GET'])]
    public function pages(Request $request): Response
    {
        $property = $this->propertyRepository->findActive();
        [$defaultStart, $defaultEnd] = $this->gscSyncService->createDefaultDateRange();

        $start = $request->query->getString('start', $defaultStart->format('Y-m-d'));
        $end = $request->query->getString('end', $defaultEnd->format('Y-m-d'));
        $device = $request->query->getString('device', 'ALL');
        $urlPrefix = $request->query->getString('url_prefix');

        $rows = [];
        if ($property) {
            try {
                $rows = $this->pageMetricRepository->findAggregatedByPage(
                    $property,
                    new \DateTimeImmutable($start),
                    new \DateTimeImmutable($end),
                    $device,
                    $urlPrefix !== '' ? $urlPrefix : null,
                    200,
                );
            } catch (\Exception) {
                $this->addFlash('error', 'Filtres de dates invalides.');
            }
        }

        return $this->render('gsc/pages.html.twig', [
            'property' => $property,
            'rows' => $rows,
            'filters' => [
                'start' => $start,
                'end' => $end,
                'device' => $device,
                'url_prefix' => $urlPrefix,
            ],
            'dataLagNote' => 'Les données GSC ont généralement 2 à 3 jours de retard.',
        ]);
    }

    private function assertCsrf(Request $request, string $id): void
    {
        $token = $request->request->getString('_token');
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken($id, $token))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }
    }
}
