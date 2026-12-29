<?php

namespace App\Service\Seo;

/**
 * Taxonomie URL InfoCancer (sections / templates) sans CMS.
 */
class SiteTaxonomyService
{
    private const CONTENT_ROOT = 'infocancer';

    /** @var list<string> */
    private const TEMPLATE_HINTS = [
        'maladie', 'traitements', 'symptomes', 'diagnostic', 'depistage',
        'prevention', 'facteurs-de-risque', 'anatomopathologie', 'faq',
    ];

    public function sectionFromUrl(string $url): string
    {
        $segments = $this->pathSegments($url);
        if ($segments === []) {
            return 'autre';
        }

        $rootIndex = array_search(self::CONTENT_ROOT, $segments, true);
        if (false !== $rootIndex && isset($segments[$rootIndex + 1])) {
            return $this->normalizeLabel($segments[$rootIndex + 1]);
        }

        return $this->normalizeLabel($segments[0]);
    }

    public function templateFromUrl(string $url): ?string
    {
        $segments = $this->pathSegments($url);
        foreach ($segments as $segment) {
            $normalized = $this->normalizeLabel($segment);
            if (\in_array($normalized, self::TEMPLATE_HINTS, true)) {
                return $normalized;
            }
        }

        if ($segments === []) {
            return null;
        }

        $last = $this->normalizeLabel(end($segments) ?: '');
        if ('' === $last || self::CONTENT_ROOT === $last) {
            return null;
        }

        return strlen($last) > 40 ? 'page' : $last;
    }

    public function matchesSection(string $url, string $section): bool
    {
        return $this->sectionFromUrl($url) === $this->normalizeLabel($section);
    }

    public function matchesTemplate(string $url, string $template): bool
    {
        $guess = $this->templateFromUrl($url);

        return null !== $guess && $guess === $this->normalizeLabel($template);
    }

    /**
     * @param list<string> $urls
     *
     * @return list<string>
     */
    public function discoverSections(array $urls): array
    {
        $sections = [];
        foreach ($urls as $url) {
            $sections[$this->sectionFromUrl($url)] = true;
        }
        $keys = array_keys($sections);
        sort($keys);

        return $keys;
    }

    /**
     * @param list<string> $urls
     *
     * @return list<string>
     */
    public function discoverTemplates(array $urls): array
    {
        $templates = [];
        foreach ($urls as $url) {
            $tpl = $this->templateFromUrl($url);
            if (null !== $tpl) {
                $templates[$tpl] = true;
            }
        }
        $keys = array_keys($templates);
        sort($keys);

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function pathSegments(string $url): array
    {
        $path = parse_url($url, \PHP_URL_PATH);
        if (!\is_string($path) || '' === $path) {
            return [];
        }

        $parts = array_values(array_filter(explode('/', trim($path, '/')), static fn (string $p): bool => '' !== $p));

        return array_map(static fn (string $p): string => rawurldecode($p), $parts);
    }

    private function normalizeLabel(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = preg_replace('/\.html?$/i', '', $value) ?? $value;

        return $value;
    }
}
