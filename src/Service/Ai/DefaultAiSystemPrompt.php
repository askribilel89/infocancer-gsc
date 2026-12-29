<?php

namespace App\Service\Ai;

/**
 * Prompt système par défaut (fichier client-rapport.txt, fallback si aucun prompt en base).
 */
final class DefaultAiSystemPrompt
{
    // Ancien texte par défaut enregistré en base avant la génération par lots.
    private const PREVIOUS_DEFAULT_SHA256 = '59ef8195b2996e9b1790d49b88acf49545d0e4862431512aaaa96a7df038a237';

    public static function resolve(string $saved): string
    {
        $saved = str_replace(["\r\n", "\r"], "\n", trim($saved));
        if ('' === $saved || hash('sha256', $saved) === self::PREVIOUS_DEFAULT_SHA256) {
            return trim(self::text());
        }

        return $saved;
    }

    public static function text(): string
    {
        $path = __DIR__.'/prompts/client-rapport.txt';
        $content = is_file($path) ? file_get_contents($path) : false;
        if (false === $content || '' === trim($content)) {
            throw new \RuntimeException('Prompt système par défaut introuvable : '.$path);
        }

        return trim($content)."\n";
    }
}
