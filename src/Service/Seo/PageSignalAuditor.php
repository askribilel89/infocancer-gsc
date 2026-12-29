<?php

namespace App\Service\Seo;

use App\Entity\GscProperty;
use App\Entity\PageSeoSignal;
use App\Repository\PageSeoSignalRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Audit léger des pages (pas un crawl CMS complet) : FAQ schema, title/meta, maillage.
 */
class PageSignalAuditor
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly PageSeoSignalRepository $signalRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param list<string> $urls
     *
     * @return list<PageSeoSignal>
     */
    public function auditUrls(GscProperty $property, array $urls, int $max = 15): array
    {
        $urls = array_values(array_unique(array_filter($urls)));
        $urls = \array_slice($urls, 0, $max);
        $results = [];

        foreach ($urls as $url) {
            $results[] = $this->auditOne($property, $url);
        }

        $this->entityManager->flush();

        return $results;
    }

    public function auditOne(GscProperty $property, string $url): PageSeoSignal
    {
        $signal = $this->signalRepository->findOneByPropertyAndUrl($property, $url)
            ?? (new PageSeoSignal())->setProperty($property)->setPageUrl($url);

        $signal->setScannedAt(new \DateTimeImmutable());
        $signal->setErrorMessage(null);

        try {
            $response = $this->httpClient->request('GET', $url, [
                'timeout' => 20,
                'max_redirects' => 3,
                'headers' => [
                    'User-Agent' => 'InfoCancerGSC-Auditor/1.0',
                    'Accept' => 'text/html,application/xhtml+xml',
                ],
            ]);
            $status = $response->getStatusCode();
            $html = $response->getContent(false);

            if ($status < 200 || $status >= 400) {
                throw new \RuntimeException(sprintf('HTTP %d', $status));
            }

            $this->parseHtml($signal, $html, $url);
        } catch (\Throwable $e) {
            $signal->setErrorMessage(mb_substr($e->getMessage(), 0, 500));
            $signal->setHasFaqSchema(false);
            $signal->setHasTitle(false);
            $signal->setHasMetaDescription(false);
            $signal->setInternalLinkCount(0);
            $signal->setTitleLength(null);
            $signal->setMetaLength(null);
            $signal->setDetectedTitle(null);
        }

        $this->entityManager->persist($signal);

        return $signal;
    }

    private function parseHtml(PageSeoSignal $signal, string $html, string $pageUrl): void
    {
        $title = null;
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) {
            $title = trim(html_entity_decode(strip_tags($m[1]), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
        }
        $signal->setDetectedTitle($title !== null && '' !== $title ? mb_substr($title, 0, 512) : null);
        $signal->setHasTitle(null !== $title && '' !== $title);
        $signal->setTitleLength(null !== $title ? mb_strlen($title) : null);

        $meta = null;
        if (preg_match('/<meta[^>]+name=["\']description["\'][^>]+content=["\'](.*?)["\']/is', $html, $m)
            || preg_match('/<meta[^>]+content=["\'](.*?)["\'][^>]+name=["\']description["\']/is', $html, $m)
        ) {
            $meta = trim(html_entity_decode($m[1], \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
        }
        $signal->setHasMetaDescription(null !== $meta && '' !== $meta);
        $signal->setMetaLength(null !== $meta ? mb_strlen($meta) : null);

        $hasFaq = false;
        if (preg_match_all('/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $scripts)) {
            foreach ($scripts[1] as $json) {
                $decoded = json_decode(html_entity_decode(trim($json), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'), true);
                if ($this->jsonContainsFaq($decoded)) {
                    $hasFaq = true;
                    break;
                }
            }
        }
        if (!$hasFaq && preg_match('/itemtype=["\'][^"\']*FAQPage/i', $html)) {
            $hasFaq = true;
        }
        $signal->setHasFaqSchema($hasFaq);

        $host = parse_url($pageUrl, \PHP_URL_HOST);
        $count = 0;
        if (preg_match_all('/<a\s[^>]*href=["\']([^"\']+)["\']/i', $html, $links)) {
            foreach ($links[1] as $href) {
                if (str_starts_with($href, '#') || str_starts_with($href, 'mailto:') || str_starts_with($href, 'tel:')) {
                    continue;
                }
                if (str_starts_with($href, '/')) {
                    ++$count;
                    continue;
                }
                $linkHost = parse_url($href, \PHP_URL_HOST);
                if (\is_string($linkHost) && \is_string($host) && strcasecmp($linkHost, $host) === 0) {
                    ++$count;
                }
            }
        }
        $signal->setInternalLinkCount($count);
    }

    private function jsonContainsFaq(mixed $data): bool
    {
        if (!\is_array($data)) {
            return false;
        }

        if (isset($data['@type'])) {
            $types = \is_array($data['@type']) ? $data['@type'] : [$data['@type']];
            foreach ($types as $type) {
                if (\is_string($type) && str_contains(strtolower($type), 'faqpage')) {
                    return true;
                }
            }
        }

        if (isset($data['@graph']) && \is_array($data['@graph'])) {
            foreach ($data['@graph'] as $node) {
                if ($this->jsonContainsFaq($node)) {
                    return true;
                }
            }
        }

        foreach ($data as $value) {
            if (\is_array($value) && $this->jsonContainsFaq($value)) {
                return true;
            }
        }

        return false;
    }
}
