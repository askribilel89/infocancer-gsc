<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Anciennes URLs /ensembles → redirection vers le groupe unique /suivi.
 */
#[Route('/ensembles')]
class PageSetController extends AbstractController
{
    #[Route('', name: 'app_page_sets_index', methods: ['GET'])]
    #[Route('/{id}', name: 'app_page_sets_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function redirectToSuivi(Request $request): Response
    {
        $params = [];
        $url = $request->query->getString('url');
        if ('' !== $url) {
            $params['url'] = $url;
        }

        return $this->redirectToRoute('app_suivi_index', $params, Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/new', name: 'app_page_sets_new', methods: ['POST'])]
    #[Route('/{id}/add-urls', name: 'app_page_sets_add_urls', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[Route('/{id}/items/{itemId}/delete', name: 'app_page_sets_item_delete', methods: ['POST'], requirements: ['id' => '\d+', 'itemId' => '\d+'])]
    #[Route('/{id}/delete', name: 'app_page_sets_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function redirectPost(): Response
    {
        return $this->redirectToRoute('app_suivi_index');
    }
}
