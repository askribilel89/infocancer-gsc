<?php

namespace App\Service\Ai;

use App\Repository\AiSystemPromptRepository;

/**
 * Fournit le prompt système administrable (base) ou le défaut.
 */
class AiSystemPromptProvider
{
    public function __construct(
        private readonly AiSystemPromptRepository $repository,
    ) {
    }

    public function getSystemPrompt(): string
    {
        $main = DefaultAiSystemPrompt::resolve($this->repository->getSingleton()->getContent());

        return self::normalize($main)."\n\n".$this->instructions('synthese');
    }

    public function getPagePrompt(): string
    {
        return $this->instructions('analyse-pages');
    }

    private function instructions(string $name): string
    {
        $text = file_get_contents(__DIR__.'/prompts/'.$name.'.txt');
        if (false === $text || '' === trim($text)) {
            throw new \RuntimeException('Instructions IA introuvables.');
        }

        return self::normalize($text);
    }

    public static function normalize(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim($text));
        $text = preg_replace('/[ \t]+$/m', '', $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        return preg_replace('/^([ \t]*[-*] .+)\n\n(?=[ \t]*[-*] )/m', "$1\n", $text);
    }
}
