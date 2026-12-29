<?php

namespace App\Twig;

use App\Service\Ai\AiRapportHtmlRenderer;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

class AiRapportExtension extends AbstractExtension
{
    public function __construct(
        private readonly AiRapportHtmlRenderer $renderer,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('ai_rapport_html', [$this->renderer, 'toHtml'], ['is_safe' => ['html']]),
        ];
    }
}
