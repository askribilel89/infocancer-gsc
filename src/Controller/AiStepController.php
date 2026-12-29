<?php

namespace App\Controller;

use App\Repository\AiReportRepository;
use App\Repository\GscPropertyRepository;
use App\Service\Ai\AiReportGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class AiStepController extends AbstractController
{
    #[Route('/ia/etape', name: 'app_ai_step', methods: ['POST'])]
    public function __invoke(Request $request, GscPropertyRepository $properties, AiReportRepository $reports, AiReportGenerator $generator): JsonResponse
    {
        $id = $request->request->getInt('id');
        $key = 'ai_step_'.$id;
        $session = $request->getSession();
        if (!$session->has($key) || !$this->isCsrfTokenValid('ai_step', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $property = $properties->findActive();
        $report = $property ? $reports->findOneForProperty($id, $property) : null;
        if (!$report) {
            throw $this->createNotFoundException();
        }

        // Le verrou de session évite que deux onglets lancent la même étape.
        $payload = $report->getPromptPayload();
        if ($report->isRunning() && isset($payload['_pages'])) {
            if ($request->request->getBoolean('check')) {
                return $this->json($generator->progress($report));
            }
            $progress = $generator->advance($report);
            if (!isset($progress['done'])) {
                return $this->json($progress);
            }
        }

        // Une réponse finale perdue doit pouvoir être récupérée sans rappeler Gemini.
        return $this->json(['done' => true, 'url' => $session->get($key)]);
    }
}
