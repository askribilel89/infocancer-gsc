<?php

namespace App\Service\Seo;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Scrape + extraction éditoriale complète (pour audit IA).
 * Ne renvoie pas le HTML brut, mais le contenu structuré sans troncature.
 */
class PageContentExtractor
{
    private const REQUEST_TIMEOUT = 15;
    /** Nombre max de pages scrapées simultanément (protège le site cible). */
    private const MAX_CONCURRENT = 5;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    /**
     * @param list<string> $urls
     *
     * @return array<string, array<string, mixed>> clé = URL
     */
    public function extractMany(array $urls): array
    {
        $urls = array_values(array_unique(array_filter($urls, static fn (mixed $u): bool => \is_string($u) && '' !== trim($u))));
        if ($urls === []) {
            return [];
        }

        /** @var array<string, array<string, mixed>> $results */
        $results = [];

        foreach (array_chunk($urls, self::MAX_CONCURRENT) as $chunk) {
            /** @var array<string, ResponseInterface> $responses */
            $responses = [];

            foreach ($chunk as $url) {
                try {
                    $responses[$url] = $this->httpClient->request('GET', $url, [
                        'timeout' => self::REQUEST_TIMEOUT,
                        'max_redirects' => 5,
                        'headers' => [
                            'User-Agent' => 'InfoCancerGSC-ContentExtractor/1.0 (+local SEO audit)',
                            'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
                            'Accept-Language' => 'fr-FR,fr;q=0.9,en;q=0.5',
                        ],
                    ]);
                } catch (\Throwable $e) {
                    $results[$url] = $this->errorPayload($url, $e->getMessage());
                }
            }

            foreach ($responses as $url => $response) {
                $results[$url] = $this->extractFromResponse($url, $response);
            }
        }

        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    public function extractOne(string $url): array
    {
        return $this->extractMany([$url])[$url] ?? $this->errorPayload($url, 'Extraction impossible.');
    }

    /**
     * @return array<string, mixed>
     */
    private function extractFromResponse(string $url, ResponseInterface $response): array
    {
        try {
            $status = $response->getStatusCode();
            $html = $response->getContent(false);

            if ($status < 200 || $status >= 400) {
                return $this->errorPayload($url, sprintf('HTTP %d', $status));
            }

            if ('' === trim($html)) {
                return $this->errorPayload($url, 'Réponse HTML vide.');
            }

            return $this->extractFromHtml($url, $html);
        } catch (TransportExceptionInterface $e) {
            return $this->errorPayload($url, 'Transport : '.$e->getMessage());
        } catch (\Throwable $e) {
            return $this->errorPayload($url, $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function extractFromHtml(string $url, string $html): array
    {
        $previous = libxml_use_internal_errors(true);

        try {
            $dom = new \DOMDocument();
            $loaded = $dom->loadHTML(
                '<?xml encoding="UTF-8">'.$html,
                \LIBXML_NOERROR | \LIBXML_NOWARNING | \LIBXML_NONET
            );
            if (!$loaded) {
                return $this->errorPayload($url, 'HTML non parsable.');
            }

            $xpath = new \DOMXPath($dom);

            $title = $this->firstText($xpath, '//head/title');
            $metaDescription = $this->metaContent($xpath, 'description');
            $robots = $this->metaContent($xpath, 'robots');
            $canonical = $this->canonicalHref($xpath);

            $jsonLd = $this->extractJsonLdSignals($html, $xpath);
            $hasFaqMarkup = $this->detectFaqMarkup($xpath, $html);

            $this->stripNoiseNodes($dom, $xpath);

            $xpath = new \DOMXPath($dom);
            $h1 = $this->headingTexts($xpath, 'h1');
            $h2 = $this->headingTexts($xpath, 'h2');
            $h3 = $this->headingTexts($xpath, 'h3');
            $h4 = $this->headingTexts($xpath, 'h4');

            $mainNode = $this->resolveMainContentNode($dom, $xpath);
            $mainXpath = new \DOMXPath($dom);

            $mainText = $this->normalizeText($mainNode->textContent ?? '');
            $wordCount = $this->countWords($mainText);
            $images = $this->extractImages($mainNode);
            $tables = $this->extractTables($mainNode);
            $listes = $this->extractLists($mainNode);
            $citations = $this->extractCitations($mainXpath, $mainNode);
            $faqs = $this->mergeFaqItems(
                $jsonLd['items'],
                $this->extractFaqMarkupItems($mainXpath, $mainNode)
            );

            return [
                'url' => $url,
                'ok' => true,
                'erreur' => null,
                'title' => $title,
                'meta_description' => $metaDescription,
                'canonical' => $canonical,
                'robots' => $robots,
                'h1' => $h1,
                'h2' => $h2,
                'h3' => $h3,
                'h4' => $h4,
                'faq' => [
                    'has_faq_schema' => $jsonLd['has_faq'],
                    'has_faq_markup' => $hasFaqMarkup,
                    'json_ld_types' => $jsonLd['types'],
                ],
                'faqs' => $faqs,
                'faqs_total' => \count($faqs),
                'nombre_mots' => $wordCount,
                'images' => $images,
                'images_total' => \count($images),
                'images_sans_alt' => \count(array_filter(
                    $images,
                    static fn (array $img): bool => '' === trim((string) ($img['alt'] ?? ''))
                )),
                'tables' => $tables,
                'listes' => $listes,
                'listes_total' => \count($listes),
                'citations' => $citations,
                'texte_principal' => $mainText,
            ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function errorPayload(string $url, string $message): array
    {
        return [
            'url' => $url,
            'ok' => false,
            'erreur' => mb_substr(trim($message), 0, 500),
            'title' => null,
            'meta_description' => null,
            'canonical' => null,
            'robots' => null,
            'h1' => [],
            'h2' => [],
            'h3' => [],
            'h4' => [],
            'faq' => [
                'has_faq_schema' => false,
                'has_faq_markup' => false,
                'json_ld_types' => [],
            ],
            'faqs' => [],
            'faqs_total' => 0,
            'nombre_mots' => 0,
            'images' => [],
            'images_total' => 0,
            'images_sans_alt' => 0,
            'tables' => [],
            'listes' => [],
            'listes_total' => 0,
            'citations' => [],
            'texte_principal' => '',
        ];
    }

    private function firstText(\DOMXPath $xpath, string $query): ?string
    {
        $nodes = $xpath->query($query);
        if (!$nodes || 0 === $nodes->length) {
            return null;
        }

        $text = $this->normalizeText($nodes->item(0)?->textContent ?? '');

        return '' !== $text ? $text : null;
    }

    private function metaContent(\DOMXPath $xpath, string $name): ?string
    {
        $nameLower = strtolower($name);
        $queries = [
            sprintf('//head//meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")=%s]/@content', $this->xpathLiteral($nameLower)),
            sprintf('//head//meta[translate(@property,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")=%s]/@content', $this->xpathLiteral('og:'.$nameLower)),
        ];

        foreach ($queries as $query) {
            $nodes = $xpath->query($query);
            if ($nodes && $nodes->length > 0) {
                $value = $this->normalizeText($nodes->item(0)?->nodeValue ?? '');
                if ('' !== $value) {
                    return $value;
                }
            }
        }

        return null;
    }

    private function canonicalHref(\DOMXPath $xpath): ?string
    {
        $nodes = $xpath->query('//head//link[translate(@rel,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="canonical"]/@href');
        if (!$nodes || 0 === $nodes->length) {
            return null;
        }

        $href = $this->normalizeText($nodes->item(0)?->nodeValue ?? '');

        return '' !== $href ? $href : null;
    }

    /**
     * @return list<string>
     */
    private function headingTexts(\DOMXPath $xpath, string $tag): array
    {
        $nodes = $xpath->query('//'.$tag);
        if (!$nodes) {
            return [];
        }

        $out = [];
        foreach ($nodes as $node) {
            $text = $this->normalizeText($node->textContent ?? '');
            if ('' === $text) {
                continue;
            }
            $out[] = $text;
        }

        return $out;
    }

    private function stripNoiseNodes(\DOMDocument $dom, \DOMXPath $xpath): void
    {
        $queries = [
            '//script',
            '//style',
            '//noscript',
            '//svg',
            '//iframe',
            '//header',
            '//footer',
            '//nav',
            '//aside',
            '//*[contains(translate(@role,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"navigation")]',
            '//*[contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"cookie")]',
            '//*[contains(translate(@id,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"cookie")]',
            '//*[contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"breadcrumb")]',
            '//*[contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"content-single-left")]',
        ];

        foreach ($queries as $query) {
            $nodes = $xpath->query($query);
            if (!$nodes) {
                continue;
            }
            $toRemove = [];
            foreach ($nodes as $node) {
                $toRemove[] = $node;
            }
            foreach ($toRemove as $node) {
                $node->parentNode?->removeChild($node);
            }
        }
    }

    private function resolveMainContentNode(\DOMDocument $dom, \DOMXPath $xpath): \DOMNode
    {
        $candidates = [
            '//*[contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"content-single-right")]',
            '//main',
            '//*[@role="main"]',
            '//article',
            '//*[@id="content" or @id="main" or @id="main-content"]',
            '//body',
        ];

        foreach ($candidates as $query) {
            $nodes = $xpath->query($query);
            if (!$nodes || 0 === $nodes->length) {
                continue;
            }
            $node = $nodes->item(0);
            if ($node instanceof \DOMNode) {
                $text = $this->normalizeText($node->textContent ?? '');
                if (mb_strlen($text) >= 80 || 'body' === strtolower($node->nodeName)) {
                    return $node;
                }
            }
        }

        return $dom;
    }

    /**
     * @return list<array<string, string>>
     */
    private function extractImages(\DOMNode $root): array
    {
        if (!$root instanceof \DOMElement && !$root instanceof \DOMDocument) {
            return [];
        }

        $out = [];
        foreach ($root->getElementsByTagName('img') as $img) {
            if (!$img instanceof \DOMElement) {
                continue;
            }

            $attrs = [];
            if ($img->hasAttributes()) {
                foreach ($img->attributes as $attr) {
                    if (!$attr instanceof \DOMAttr) {
                        continue;
                    }
                    $attrs[$attr->name] = $attr->value;
                }
            }

            // Normalise les clés utiles même si absentes.
            $attrs['src'] = $attrs['src'] ?? '';
            $attrs['alt'] = $attrs['alt'] ?? '';
            if ('' === trim($attrs['src']) && '' === trim((string) ($attrs['data-src'] ?? ''))) {
                continue;
            }

            $out[] = $attrs;
        }

        return $out;
    }

    /**
     * @return list<array{rows: list<list<string>>}>
     */
    private function extractTables(\DOMNode $root): array
    {
        if (!$root instanceof \DOMElement && !$root instanceof \DOMDocument) {
            return [];
        }

        $out = [];
        foreach ($root->getElementsByTagName('table') as $table) {
            if (!$table instanceof \DOMElement) {
                continue;
            }

            $rows = [];
            foreach ($table->getElementsByTagName('tr') as $tr) {
                if (!$tr instanceof \DOMElement) {
                    continue;
                }
                $cells = [];
                foreach ($tr->childNodes as $cell) {
                    if (!$cell instanceof \DOMElement) {
                        continue;
                    }
                    $tag = strtolower($cell->tagName);
                    if ('th' !== $tag && 'td' !== $tag) {
                        continue;
                    }
                    $cells[] = $this->normalizeText($cell->textContent ?? '');
                }
                if ($cells !== []) {
                    $rows[] = $cells;
                }
            }

            if ($rows !== []) {
                $out[] = ['rows' => $rows];
            }
        }

        return $out;
    }

    /**
     * @return list<array{type: string, items: list<string>}>
     */
    private function extractLists(\DOMNode $root): array
    {
        if (!$root instanceof \DOMElement && !$root instanceof \DOMDocument) {
            return [];
        }

        $out = [];
        foreach (['ul', 'ol'] as $tag) {
            foreach ($root->getElementsByTagName($tag) as $list) {
                if (!$list instanceof \DOMElement) {
                    continue;
                }
                if ($this->isInsideList($list)) {
                    continue;
                }

                $items = $this->extractListItemTexts($list);
                if ($items === []) {
                    continue;
                }

                $out[] = [
                    'type' => $tag,
                    'items' => $items,
                ];
            }
        }

        return $out;
    }

    private function isInsideList(\DOMElement $element): bool
    {
        $parent = $element->parentNode;
        while ($parent instanceof \DOMElement) {
            $tag = strtolower($parent->tagName);
            if ('ul' === $tag || 'ol' === $tag) {
                return true;
            }
            $parent = $parent->parentNode;
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function extractListItemTexts(\DOMElement $list): array
    {
        $items = [];
        foreach ($list->childNodes as $child) {
            if (!$child instanceof \DOMElement || 'li' !== strtolower($child->tagName)) {
                continue;
            }
            $text = $this->normalizeText($child->textContent ?? '');
            if ('' === $text) {
                continue;
            }
            $items[] = $text;
        }

        return $items;
    }

    /**
     * @return list<array{type: string, texte: string, cite: ?string}>
     */
    private function extractCitations(\DOMXPath $xpath, \DOMNode $root): array
    {
        $out = [];
        $queries = [
            './/blockquote' => 'blockquote',
            './/q' => 'q',
            './/cite' => 'cite',
        ];

        foreach ($queries as $query => $type) {
            $nodes = $xpath->query($query, $root);
            if (!$nodes) {
                continue;
            }
            foreach ($nodes as $node) {
                if (!$node instanceof \DOMElement) {
                    continue;
                }
                $text = $this->normalizeText($node->textContent ?? '');
                if ('' === $text) {
                    continue;
                }
                $cite = null;
                if ($node->hasAttribute('cite')) {
                    $citeAttr = $this->normalizeText($node->getAttribute('cite'));
                    $cite = '' !== $citeAttr ? $citeAttr : null;
                }
                $out[] = [
                    'type' => $type,
                    'texte' => $text,
                    'cite' => $cite,
                ];
            }
        }

        return $out;
    }

    /**
     * @return array{types: list<string>, has_faq: bool, items: list<array{question: string, reponse: string}>}
     */
    private function extractJsonLdSignals(string $html, \DOMXPath $xpath): array
    {
        $types = [];
        $hasFaq = false;
        $items = [];

        $scriptNodes = $xpath->query('//script[translate(@type,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="application/ld+json"]');
        $chunks = [];
        if ($scriptNodes) {
            foreach ($scriptNodes as $node) {
                $chunks[] = $node->textContent ?? '';
            }
        }

        if ($chunks === [] && preg_match_all('/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $m)) {
            $chunks = $m[1];
        }

        foreach ($chunks as $chunk) {
            $decoded = json_decode(html_entity_decode(trim($chunk), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'), true);
            if (!\is_array($decoded)) {
                continue;
            }
            $found = $this->collectJsonLdTypes($decoded);
            foreach ($found as $type) {
                $types[$type] = true;
                if (str_contains(strtolower($type), 'faqpage')) {
                    $hasFaq = true;
                }
            }
            foreach ($this->collectJsonLdFaqItems($decoded) as $item) {
                $items[] = $item;
            }
        }

        $typeList = array_keys($types);
        sort($typeList);

        return [
            'types' => array_values($typeList),
            'has_faq' => $hasFaq,
            'items' => $this->mergeFaqItems($items, []),
        ];
    }

    /**
     * @return list<string>
     */
    private function collectJsonLdTypes(mixed $data): array
    {
        if (!\is_array($data)) {
            return [];
        }

        $types = [];

        if (isset($data['@type'])) {
            $raw = \is_array($data['@type']) ? $data['@type'] : [$data['@type']];
            foreach ($raw as $type) {
                if (\is_string($type) && '' !== $type) {
                    $types[] = $type;
                }
            }
        }

        foreach ($data as $value) {
            if (\is_array($value)) {
                foreach ($this->collectJsonLdTypes($value) as $type) {
                    $types[] = $type;
                }
            }
        }

        return $types;
    }

    /**
     * @return list<array{question: string, reponse: string}>
     */
    private function collectJsonLdFaqItems(mixed $data): array
    {
        if (!\is_array($data)) {
            return [];
        }

        $items = [];
        $question = $this->faqItemFromJsonLdNode($data);
        if (null !== $question) {
            $items[] = $question;
        }

        foreach ($data as $value) {
            if (\is_array($value)) {
                foreach ($this->collectJsonLdFaqItems($value) as $item) {
                    $items[] = $item;
                }
            }
        }

        return $items;
    }

    /**
     * @param array<mixed> $node
     *
     * @return array{question: string, reponse: string}|null
     */
    private function faqItemFromJsonLdNode(array $node): ?array
    {
        $rawType = $node['@type'] ?? null;
        $types = \is_array($rawType) ? $rawType : [$rawType];
        $isQuestion = false;
        foreach ($types as $type) {
            if (\is_string($type) && 'question' === strtolower($type)) {
                $isQuestion = true;
                break;
            }
        }
        if (!$isQuestion) {
            return null;
        }

        $question = $node['name'] ?? $node['text'] ?? null;
        if (!\is_string($question) || '' === trim($question)) {
            return null;
        }

        $answerRaw = $node['acceptedAnswer'] ?? $node['suggestedAnswer'] ?? null;
        $answer = '';
        if (\is_array($answerRaw)) {
            $answerText = $answerRaw['text'] ?? $answerRaw['name'] ?? '';
            $answer = \is_string($answerText) ? $answerText : '';
        } elseif (\is_string($answerRaw)) {
            $answer = $answerRaw;
        }

        return [
            'question' => $this->normalizeText($question),
            'reponse' => $this->normalizeText($answer),
        ];
    }

    /**
     * @return list<array{question: string, reponse: string}>
     */
    private function extractFaqMarkupItems(\DOMXPath $xpath, \DOMNode $root): array
    {
        $items = [];

        $blockNodes = $xpath->query(
            './/*[contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"faq-block")]'
            .'//*[contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"element")]',
            $root
        );
        if ($blockNodes) {
            foreach ($blockNodes as $block) {
                if (!$block instanceof \DOMElement) {
                    continue;
                }
                $item = $this->faqItemFromMarkupElement($xpath, $block);
                if (null !== $item) {
                    $items[] = $item;
                }
            }
        }

        $questionNodes = $xpath->query(
            './/*[self::h1 or self::h2 or self::h3 or self::h4 or self::dt or self::summary]'
            .'[contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"question")'
            .' or @itemprop="name"]',
            $root
        );
        if ($questionNodes) {
            foreach ($questionNodes as $questionNode) {
                if (!$questionNode instanceof \DOMElement) {
                    continue;
                }
                $item = $this->faqItemFromQuestionNode($xpath, $questionNode);
                if (null !== $item) {
                    $items[] = $item;
                }
            }
        }

        $detailsNodes = $xpath->query('.//details[summary]', $root);
        if ($detailsNodes) {
            foreach ($detailsNodes as $details) {
                if (!$details instanceof \DOMElement) {
                    continue;
                }
                $summary = null;
                $answerParts = [];
                foreach ($details->childNodes as $child) {
                    if (!$child instanceof \DOMElement) {
                        continue;
                    }
                    if ('summary' === strtolower($child->tagName)) {
                        $summary = $this->normalizeText($child->textContent ?? '');
                        continue;
                    }
                    $answerParts[] = $this->normalizeText($child->textContent ?? '');
                }
                if (null === $summary || '' === $summary) {
                    continue;
                }
                $items[] = [
                    'question' => $summary,
                    'reponse' => $this->normalizeText(implode(' ', array_filter($answerParts))),
                ];
            }
        }

        return $items;
    }

    /**
     * @return array{question: string, reponse: string}|null
     */
    private function faqItemFromMarkupElement(\DOMXPath $xpath, \DOMElement $element): ?array
    {
        $questionNodes = $xpath->query(
            './/*[contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"question")]',
            $element
        );
        $answerNodes = $xpath->query(
            './/*[contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"answer")]',
            $element
        );

        $question = '';
        if ($questionNodes && $questionNodes->length > 0) {
            $question = $this->normalizeText($questionNodes->item(0)?->textContent ?? '');
        }
        $reponse = '';
        if ($answerNodes && $answerNodes->length > 0) {
            $reponse = $this->normalizeText($answerNodes->item(0)?->textContent ?? '');
        }

        if ('' === $question) {
            return null;
        }

        return [
            'question' => $question,
            'reponse' => $reponse,
        ];
    }

    /**
     * @return array{question: string, reponse: string}|null
     */
    private function faqItemFromQuestionNode(\DOMXPath $xpath, \DOMElement $questionNode): ?array
    {
        $question = $this->normalizeText($questionNode->textContent ?? '');
        if ('' === $question) {
            return null;
        }

        $reponse = '';
        $sibling = $questionNode->nextSibling;
        while ($sibling) {
            if ($sibling instanceof \DOMElement) {
                $class = strtolower($sibling->getAttribute('class'));
                $itemprop = strtolower($sibling->getAttribute('itemprop'));
                if (str_contains($class, 'answer') || str_contains($itemprop, 'acceptedanswer') || str_contains($itemprop, 'text')) {
                    $reponse = $this->normalizeText($sibling->textContent ?? '');
                } else {
                    $answerChild = $xpath->query(
                        './/*[contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"answer")]',
                        $sibling
                    );
                    if ($answerChild && $answerChild->length > 0) {
                        $reponse = $this->normalizeText($answerChild->item(0)?->textContent ?? '');
                    }
                }
                break;
            }
            $sibling = $sibling->nextSibling;
        }

        if ('' === $reponse && $questionNode->parentNode instanceof \DOMElement) {
            $answerInParent = $xpath->query(
                './/*[contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"answer")]',
                $questionNode->parentNode
            );
            if ($answerInParent && $answerInParent->length > 0) {
                $reponse = $this->normalizeText($answerInParent->item(0)?->textContent ?? '');
            }
        }

        if ('' === $reponse) {
            return null;
        }

        return [
            'question' => $question,
            'reponse' => $reponse,
        ];
    }

    /**
     * @param list<array{question: string, reponse: string}> $primary
     * @param list<array{question: string, reponse: string}> $secondary
     *
     * @return list<array{question: string, reponse: string}>
     */
    private function mergeFaqItems(array $primary, array $secondary): array
    {
        $out = [];
        $seen = [];

        foreach (array_merge($primary, $secondary) as $item) {
            $question = $this->normalizeText((string) ($item['question'] ?? ''));
            if ('' === $question) {
                continue;
            }
            $key = mb_strtolower($question);
            if (isset($seen[$key])) {
                $index = $seen[$key];
                if ('' === ($out[$index]['reponse'] ?? '') && '' !== trim((string) ($item['reponse'] ?? ''))) {
                    $out[$index]['reponse'] = $this->normalizeText((string) $item['reponse']);
                }
                continue;
            }
            $seen[$key] = \count($out);
            $out[] = [
                'question' => $question,
                'reponse' => $this->normalizeText((string) ($item['reponse'] ?? '')),
            ];
        }

        return $out;
    }

    private function detectFaqMarkup(\DOMXPath $xpath, string $html): bool
    {
        if (preg_match('/itemtype=["\'][^"\']*FAQPage/i', $html)) {
            return true;
        }

        $faqNodes = $xpath->query(
            '//*[contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"faq")'
            .' or contains(translate(@id,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"faq")]'
            .'|//details[contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"faq")'
            .' or contains(translate(@id,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"faq")]'
        );

        return $faqNodes instanceof \DOMNodeList && $faqNodes->length > 0;
    }

    private function countWords(string $text): int
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ('' === $text) {
            return 0;
        }

        $parts = preg_split('/\s+/u', $text, -1, \PREG_SPLIT_NO_EMPTY);

        return \is_array($parts) ? \count($parts) : 0;
    }

    private function normalizeText(string $text): string
    {
        $text = html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    private function xpathLiteral(string $value): string
    {
        if (!str_contains($value, "'")) {
            return "'".$value."'";
        }
        if (!str_contains($value, '"')) {
            return '"'.$value.'"';
        }

        $parts = explode("'", $value);
        $concat = [];
        foreach ($parts as $i => $part) {
            if ('' !== $part) {
                $concat[] = "'".$part."'";
            }
            if ($i < \count($parts) - 1) {
                $concat[] = '"\'"';
            }
        }

        return 'concat('.implode(',', $concat).')';
    }
}
