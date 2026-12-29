<?php

namespace App\Controller;

use App\Entity\AiReport;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

trait AiRequestTrait
{
    private function checkAiStart(Request $request): ?JsonResponse
    {
        if (!$request->isXmlHttpRequest()) {
            $request->getSession()->save();
            return null;
        }

        // Conserver le verrou de session pendant la création du rapport.
        $starts = $request->getSession()->get('ai_starts', []);
        $token = $request->request->getString('_start');
        if (isset($starts[$token])) {
            return new JsonResponse($starts[$token]);
        }
        if ($request->request->getBoolean('check')) {
            return new JsonResponse(['pending' => true]);
        }

        return null;
    }

    private function rememberAiStart(Request $request, AiReport $report, string $url): JsonResponse
    {
        $session = $request->getSession();
        $result = ['id' => $report->getId(), 'url' => $url, 'done' => !$report->isRunning()];
        $session->set('ai_step_'.$report->getId(), $url);
        $token = $request->request->getString('_start');
        if (preg_match('/^[a-f0-9]{32}$/D', $token)) {
            $starts = $session->get('ai_starts', []);
            $starts[$token] = $result;
            $session->set('ai_starts', array_slice($starts, -10, null, true));
        }

        return new JsonResponse($result);
    }
}
