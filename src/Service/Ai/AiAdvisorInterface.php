<?php

namespace App\Service\Ai;

/**
 * Interface interchangeable (Gemini, OpenAI, …).
 * L’IA synthétise et priorise ; elle ne recalcule pas les deltas GSC.
 */
interface AiAdvisorInterface
{
    /**
     * @param array<string, mixed> $payload Données agrégées déjà scorées (KPI et fiches par page)
     */
    public function analyze(array $payload, int $attempt = 0): AiAdviceResult;

    /** @return array<string, array<string, string>> Fiches indexées par URL. */
    public function analyzePages(array $payload, int $attempt = 0): array;

    public function getModelName(): string;

    public function isConfigured(): bool;
}
