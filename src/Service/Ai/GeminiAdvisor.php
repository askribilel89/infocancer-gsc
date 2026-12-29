<?php

namespace App\Service\Ai;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class GeminiAdvisor implements AiAdvisorInterface
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';
    private const PAGE_FIELDS = ['constat', 'preuve', 'action', 'priorite', 'validation', 'propositions'];
    /** Modèles de secours si le principal est saturé (503 / 429). Pas de 2.5 : 404 pour les nouvelles clés API. */
    private const FALLBACK_MODELS = [
        'gemini-3.5-flash-lite',
        'gemini-3.5-flash',
        'gemini-flash-latest',
        'gemini-flash-lite-latest',
    ];

    private string $lastUsedModel;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly AiSystemPromptProvider $systemPromptProvider,
        #[Autowire('%env(GEMINI_API_KEY)%')]
        private readonly string $apiKey,
        #[Autowire('%env(GEMINI_MODEL)%')]
        private readonly string $model,
    ) {
        $this->lastUsedModel = $this->model;
    }

    public function isConfigured(): bool
    {
        return '' !== $this->apiKey && 'replace-me' !== $this->apiKey;
    }

    public function getModelName(): string
    {
        return $this->lastUsedModel;
    }

    public function analyzePages(array $payload, int $attempt = 0): array
    {
        $result = $this->request($payload, $this->systemPromptProvider->getPagePrompt(), true, $attempt);
        $data = json_decode($result->text, true);
        if (is_array($data) && array_is_list($data)) {
            $data = ['pages' => $data];
        }
        $expected = array_column($payload['pages'], 'url');
        $pages = [];
        if (!is_array($data['pages'] ?? null)) {
            throw new \RuntimeException('Gemini a renvoyé une liste de fiches illisible.');
        }
        foreach ($data['pages'] as $page) {
            $url = $page['url'] ?? null;
            if (!in_array($url, $expected, true) || isset($pages[$url])) {
                throw new \RuntimeException('Gemini a renvoyé une URL inconnue ou en double.');
            }
            foreach (self::PAGE_FIELDS as $field) {
                if (!is_string($page[$field] ?? null) || ('' === trim($page[$field]) && 'propositions' !== $field)) {
                    throw new \RuntimeException('Une fiche Gemini est incomplète.');
                }
                $pages[$url][$field] = trim($page[$field]);
            }
        }
        if (count($pages) !== count($expected)) {
            throw new \RuntimeException('Gemini a omis une ou plusieurs URL du groupe.');
        }

        return $pages;
    }

    public function analyze(array $payload, int $attempt = 0): AiAdviceResult
    {
        return $this->request($payload, $this->systemPromptProvider->getSystemPrompt(), false, $attempt);
    }

    private function request(array $payload, string $system, bool $json, int $attempt): AiAdviceResult
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('Clé Gemini manquante.');
        }

        $config = ['temperature' => 0.3];
        if ($json) {
            $config['responseMimeType'] = 'application/json';
            $fields = ['url', ...self::PAGE_FIELDS];
            $config['responseSchema'] = [
                'type' => 'OBJECT',
                'required' => ['pages'],
                'properties' => ['pages' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'required' => $fields,
                        'properties' => array_fill_keys($fields, ['type' => 'STRING']),
                    ],
                ]],
            ];
        }
        $body = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => json_encode(
                $payload, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR
            )]]]],
            'generationConfig' => $config,
        ];

        // Un seul appel par requête HTTP. Le modèle de secours est utilisé à la reprise.
        $models = $this->candidateModels();
        $model = $models[$attempt % count($models)];
        $started = microtime(true);
        try {
            $result = $this->callModel($model, $body);
        } catch (TransportExceptionInterface $e) {
            throw new \RuntimeException(sprintf(
                'Réponse de %s non reçue après %.0f s.', $model, microtime(true) - $started
            ), 0, $e);
        }
        $this->lastUsedModel = $model;

        return $result;
    }

    /**
     * @return list<string>
     */
    private function candidateModels(): array
    {
        $models = [$this->model];
        foreach (self::FALLBACK_MODELS as $fallback) {
            if (!\in_array($fallback, $models, true)) {
                $models[] = $fallback;
            }
        }

        return $models;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function callModel(string $modelName, array $body): AiAdviceResult
    {
        $url = sprintf(self::ENDPOINT, rawurlencode($modelName));

        $limit = isset($body['generationConfig']['responseMimeType']) ? 90 : 180;
        $response = $this->httpClient->request('POST', $url, [
            'headers' => ['Content-Type' => 'application/json', 'x-goog-api-key' => $this->apiKey],
            'timeout' => $limit,
            'max_duration' => $limit,
            'json' => $body,
        ]);

        $status = $response->getStatusCode();
        $raw = $response->getContent(false);

        if ($status < 200 || $status >= 300) {
            $detail = match ($status) {
                429 => 'Quota ou fréquence des requêtes dépassé.',
                503 => 'Service temporairement indisponible.',
                401, 403 => 'Accès refusé. Vérifiez la clé et ses autorisations.',
                404 => 'Modèle indisponible.',
                default => 'La demande a échoué.',
            };
            throw new \RuntimeException(sprintf('Gemini HTTP %d (%s). %s', $status, $modelName, $detail), $status);
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true);
        if (!\is_array($decoded)) {
            throw new \RuntimeException('Réponse Gemini non JSON.');
        }

        if ('MAX_TOKENS' === ($decoded['candidates'][0]['finishReason'] ?? null)) {
            throw new \RuntimeException('Gemini a interrompu sa réponse avant la fin.');
        }
        $text = $this->extractText($decoded);
        $structured = $this->parseStructured($text);

        return new AiAdviceResult(
            model: $modelName,
            text: isset($body['generationConfig']['responseMimeType'])
                ? $text
                : AiSystemPromptProvider::normalize($this->toReadableText($structured, $text)),
            structured: $structured,
            rawResponse: $raw,
        );
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function extractText(array $decoded): string
    {
        $parts = $decoded['candidates'][0]['content']['parts'] ?? null;
        if (!\is_array($parts) || $parts === []) {
            $block = $decoded['promptFeedback']['blockReason'] ?? null;
            throw new \RuntimeException(
                $block
                    ? sprintf('Réponse Gemini bloquée (%s).', $block)
                    : 'Réponse Gemini vide (pas de contenu).'
            );
        }

        $chunks = [];
        foreach ($parts as $part) {
            if (isset($part['text']) && \is_string($part['text'])) {
                $chunks[] = $part['text'];
            }
        }

        $text = trim(implode("\n", $chunks));
        if ('' === $text) {
            throw new \RuntimeException('Réponse Gemini sans texte.');
        }

        return $text;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseStructured(string $text): array
    {
        $candidate = trim($text);
        if (preg_match('/^```json\s*(.*?)\s*```$/s', $candidate, $m)) {
            $candidate = trim($m[1]);
        }

        $decoded = json_decode($candidate, true);
        if (!\is_array($decoded)) {
            return ['format' => 'rapport'];
        }

        if ($this->isLegacyJsonSchema($decoded)) {
            $decoded['format'] = 'json';

            return $decoded;
        }

        if (isset($decoded['rapport']) && \is_string($decoded['rapport']) && '' !== trim($decoded['rapport'])) {
            return [
                'format' => 'rapport',
                'rapport' => $decoded['rapport'],
            ];
        }

        return ['format' => 'rapport'];
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function isLegacyJsonSchema(array $decoded): bool
    {
        foreach (['synthese', 'audits_pages', 'priorites', 'plan_action', 'ecarts_cles'] as $key) {
            if (isset($decoded[$key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $structured
     */
    private function toReadableText(array $structured, string $fallback): string
    {
        if (($structured['format'] ?? '') === 'rapport') {
            if (isset($structured['rapport']) && \is_string($structured['rapport']) && '' !== trim($structured['rapport'])) {
                return $structured['rapport'];
            }

            return $fallback;
        }

        if (!isset($structured['synthese']) && !isset($structured['priorites'])) {
            return $fallback;
        }

        $lines = [];
        if (!empty($structured['synthese']) && \is_string($structured['synthese'])) {
            $lines[] = '## Synthèse';
            $lines[] = $structured['synthese'];
            $lines[] = '';
        }

        if (!empty($structured['ecarts_cles']) && \is_array($structured['ecarts_cles'])) {
            $lines[] = '## Écarts clés';
            foreach ($structured['ecarts_cles'] as $item) {
                if (\is_string($item) && '' !== $item) {
                    $lines[] = '- '.$item;
                }
            }
            $lines[] = '';
        }

        if (!empty($structured['audits_pages']) && \is_array($structured['audits_pages'])) {
            $lines[] = '## Audits pages';
            foreach ($structured['audits_pages'] as $audit) {
                if (!\is_array($audit)) {
                    continue;
                }
                $url = \is_string($audit['url'] ?? null) ? $audit['url'] : 'URL';
                $categorie = \is_string($audit['categorie'] ?? null) ? ' ('.$audit['categorie'].')' : '';
                $lines[] = sprintf('### %s%s', $url, $categorie);
                if (!empty($audit['diagnostic']) && \is_string($audit['diagnostic'])) {
                    $lines[] = $audit['diagnostic'];
                }
                if (!empty($audit['title_propose']) && \is_string($audit['title_propose'])) {
                    $lines[] = '- Title proposé : '.$audit['title_propose'];
                }
                if (!empty($audit['h1_propose']) && \is_string($audit['h1_propose'])) {
                    $lines[] = '- H1 proposé : '.$audit['h1_propose'];
                }
                foreach (['structure', 'faq_geo', 'changements'] as $listKey) {
                    if (empty($audit[$listKey]) || !\is_array($audit[$listKey])) {
                        continue;
                    }
                    foreach ($audit[$listKey] as $item) {
                        if (\is_string($item) && '' !== $item) {
                            $lines[] = '- '.$item;
                        }
                    }
                }
                $lines[] = '';
            }
        }

        if (!empty($structured['priorites']) && \is_array($structured['priorites'])) {
            $lines[] = '## Priorités';
            foreach ($structured['priorites'] as $prio) {
                if (!\is_array($prio)) {
                    continue;
                }
                $rang = $prio['rang'] ?? '?';
                $titre = $prio['titre'] ?? 'Priorité';
                $lines[] = sprintf('### %s. %s', $rang, $titre);
                if (!empty($prio['pourquoi']) && \is_string($prio['pourquoi'])) {
                    $lines[] = $prio['pourquoi'];
                }
                if (!empty($prio['actions']) && \is_array($prio['actions'])) {
                    foreach ($prio['actions'] as $action) {
                        if (\is_string($action) && '' !== $action) {
                            $lines[] = '- '.$action;
                        }
                    }
                }
                if (!empty($prio['urls']) && \is_array($prio['urls'])) {
                    foreach ($prio['urls'] as $url) {
                        if (\is_string($url) && '' !== $url) {
                            $lines[] = '  - URL : '.$url;
                        }
                    }
                }
                $lines[] = '';
            }
        }

        if (!empty($structured['plan_action']) && \is_array($structured['plan_action'])) {
            $lines[] = '## Plan d’action';
            foreach ($structured['plan_action'] as $step) {
                if (!\is_array($step)) {
                    continue;
                }
                $lines[] = sprintf(
                    '%d. [%s / effort %s] %s',
                    (int) ($step['priorite'] ?? 0),
                    (string) ($step['impact'] ?? '?'),
                    (string) ($step['effort'] ?? '?'),
                    (string) ($step['action'] ?? '')
                );
            }
        }

        $out = trim(implode("\n", $lines));

        return '' !== $out ? $out : $fallback;
    }
}
