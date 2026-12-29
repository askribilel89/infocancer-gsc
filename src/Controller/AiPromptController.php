<?php

namespace App\Controller;

use App\Repository\AiSystemPromptRepository;
use App\Service\Ai\DefaultAiSystemPrompt;
use App\Service\Ai\AiSystemPromptProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/ai/prompt')]
class AiPromptController extends AbstractController
{
    public function __construct(
        private readonly AiSystemPromptRepository $promptRepository,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'app_ai_prompt', methods: ['GET', 'POST'])]
    public function edit(Request $request): Response
    {
        $prompt = $this->promptRepository->getSingleton();

        if ($request->isMethod('POST')) {
            $tokenId = $request->request->getString('_action') === 'reset'
                ? 'ai_prompt_reset'
                : 'ai_prompt_save';

            if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
                $this->addFlash('error', 'Jeton CSRF invalide.');

                return $this->redirectToRoute('app_ai_prompt');
            }

            if ('reset' === $request->request->getString('_action')) {
                $prompt->setContent(DefaultAiSystemPrompt::text());
                $this->em->flush();
                $this->addFlash('success', 'Prompt réinitialisé avec la version par défaut.');

                return $this->redirectToRoute('app_ai_prompt');
            }

            $content = AiSystemPromptProvider::normalize($request->request->getString('content'));
            if ('' === $content) {
                $this->addFlash('error', 'Le prompt ne peut pas être vide.');

                return $this->redirectToRoute('app_ai_prompt');
            }

            $prompt->setContent($content);
            $this->em->flush();
            $this->addFlash('success', 'Prompt système enregistré. Il sera utilisé pour les prochaines analyses IA.');

            return $this->redirectToRoute('app_ai_prompt');
        }

        $text = AiSystemPromptProvider::normalize(DefaultAiSystemPrompt::resolve($prompt->getContent()));
        return $this->render('ai/prompt.html.twig', [
            'prompt' => $prompt,
            'promptText' => $text,
            'is_default' => $text === AiSystemPromptProvider::normalize(DefaultAiSystemPrompt::text()),
        ]);
    }
}
