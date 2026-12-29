<?php

namespace App\Tests;

use App\Entity\AiReport;
use App\Entity\AiSystemPrompt;
use App\Repository\AiSystemPromptRepository;
use App\Repository\AiReportRepository;
use App\Repository\OptimizationActionRepository;
use App\Service\Ai\AiReportGenerator;
use App\Service\Ai\AiReportPromptBuilder;
use App\Service\Ai\AiSystemPromptProvider;
use App\Service\Ai\GeminiAdvisor;
use App\Service\Seo\GscComparisonService;
use App\Service\Seo\TrackedPagesService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use App\Service\Seo\PageContentExtractor;
use PHPUnit\Framework\TestCase;

final class AiReportBatchTest extends TestCase
{
    public function testTimeoutRetriesThreeTimesAndKeepsWorkingModel(): void
    {
        $url = 'https://example.org/page';
        $report = new AiReport();
        $report->setStatus(AiReport::STATUS_RUNNING);
        $report->setPromptPayload([
            'contexte' => [], 'seuils' => [], 'winners' => [['url' => $url]],
            '_pages' => [$url => ['ok' => true]],
        ]);
        $requests = [];
        $http = new MockHttpClient(static function ($method, $endpoint, $options) use (&$requests, $url) {
            $requests[] = $endpoint;
            if (count($requests) !== 2) {
                return new MockResponse('', ['error' => 'Timeout']);
            }
            $text = json_encode(['pages' => [[
                'url' => $url, 'constat' => 'test', 'action' => 'test', 'preuve' => 'test',
                'priorite' => 'P1', 'validation' => 'aucune', 'propositions' => '',
            ]]]);
            return new MockResponse(json_encode(['candidates' => [['content' => ['parts' => [['text' => $text]]]]]]));
        });
        $service = new AiReportGenerator(
            new GeminiAdvisor($http, $this->createStub(AiSystemPromptProvider::class), 'test', 'gemini-3.5-flash'),
            new AiReportPromptBuilder($this->createStub(PageContentExtractor::class)),
            $this->createStub(OptimizationActionRepository::class),
            $this->createStub(AiReportRepository::class),
            $this->createStub(GscComparisonService::class),
            $this->createStub(TrackedPagesService::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(MessageBusInterface::class),
        );
        self::assertTrue($service->advance($report)['retry']);
        self::assertCount(1, $requests);
        self::assertSame(1, $service->advance($report)['analyzed']);
        self::assertStringContainsString('gemini-3.5-flash-lite:', $requests[1]);
        self::assertTrue($service->advance($report)['retry']);
        self::assertSame($requests[1], $requests[2]);
        self::assertSame(20, $service->advance($report)['retryAfter']);
        self::assertSame(30, $service->advance($report)['retryAfter']);
        $stop = $service->advance($report);
        self::assertFalse($stop['retry']);
        self::assertNotEmpty($stop['error']);
        self::assertSame(1, $stop['analyzed']);
        self::assertCount(6, $requests);
    }

    public function testBatchesResumeWithoutFetchingDuplicatePages(): void
    {
        $urls = array_map(static fn ($id) => 'https://example.org/'.$id, range(1, 34));
        $rows = array_map(static fn ($url) => ['url' => $url], $urls);
        $payload = [
            'contexte' => [], 'seuils' => [], 'kpi' => ['clics' => 128],
            'winners' => array_slice($rows, 0, 12),
            'losers' => array_slice($rows, 12, 12),
            'impact_scored' => [$rows[0], ...array_slice($rows, 24)],
            '_pages' => [],
        ];
        $seen = [];
        $extractor = $this->createMock(PageContentExtractor::class);
        $extractor->expects(self::exactly(7))->method('extractMany')->willReturnCallback(
            static function (array $batch) use (&$seen): array {
                $result = [];
                foreach ($batch as $url) {
                    $seen[] = $url;
                    $result[$url] = ['ok' => !str_ends_with($url, '/1')];
                }
                return $result;
            }
        );
        $builder = new AiReportPromptBuilder($extractor);
        foreach ([5, 10, 15, 20, 25, 30, 34] as $count) {
            $payload = json_decode(json_encode($builder->nextBatch($payload), JSON_THROW_ON_ERROR), true);
            $progress = $builder->progress($payload);
            self::assertSame(34, $progress['total']);
            self::assertCount($count, $progress['completed']);
            self::assertFalse($progress['completed'][0]['ok']);
        }
        self::assertSame($urls, $seen);
        $batches = [];
        while ($batch = $builder->nextAnalysis($payload)) {
            $batches[] = count($batch['pages']);
            foreach ($batch['pages'] as $page) {
                $payload['_audits'][$page['url']] = ['constat' => 'test'];
            }
        }
        self::assertSame([...array_fill(0, 11, 3), 1], $batches);
        $final = $builder->synthesis($payload);
        self::assertArrayNotHasKey('_pages', $final);
        self::assertSame($urls, array_column($final['fiches_pages'], 'url'));
        self::assertFalse($final['fiches_pages'][0]['lecture_ok']);
        self::assertSame($payload['kpi'], $final['kpi']);
    }

    public function testInterruptedAnalysisAndSummaryCanResumeIndependently(): void
    {
        $urls = ['https://example.org/a', 'https://example.org/b', 'https://example.org/c', 'https://example.org/d'];
        $report = new AiReport();
        $report->setStatus(AiReport::STATUS_RUNNING);
        $report->setPromptPayload([
            'contexte' => [], 'seuils' => [], 'kpi' => ['clics' => 312],
            'winners' => array_map(static fn ($url) => ['url' => $url], $urls),
            '_pages' => array_fill_keys($urls, ['ok' => true, 'texte_principal' => 'HTML original', 'title' => 'Titre exact', 'meta_description' => 'Meta exacte']),
        ]);
        $calls = [];
        $http = new MockHttpClient(static function ($method, $url, $options) use (&$calls, $urls) {
            $body = json_decode($options['body'], true);
            $input = json_decode($body['contents'][0]['parts'][0]['text'], true);
            $calls[] = $input;
            if (count($calls) === 4) {
                return new MockResponse('', ['http_code' => 503]);
            }
            if (isset($input['pages'])) {
                $schema = $body['generationConfig']['responseSchema']['properties']['pages']['items'];
                self::assertContains('url', $schema['required']);
                self::assertContains('preuve', $schema['required']);
                $pages = [];
                foreach ($input['pages'] as $page) {
                    $pages[] = ['url' => $page['url'], 'constat' => 'constat', 'action' => 'action',
                        'preuve' => 'preuve', 'priorite' => 'P1', 'validation' => 'aucune', 'propositions' => ''];
                }
                $text = json_encode(['pages' => count($calls) === 2 ? [] : $pages]);
            } else {
                $text = "## Synthèse\n\n\n- ".$urls[0]."\n\n- ".$urls[1];
            }

            return new MockResponse(json_encode(['candidates' => [['content' => ['parts' => [['text' => $text]]]]]]));
        });
        $repository = $this->createStub(AiSystemPromptRepository::class);
        $repository->method('getSingleton')->willReturn((new AiSystemPrompt())->setContent("Mon prompt\r\n\r\n\r\nSuite"));
        $provider = new AiSystemPromptProvider($repository);
        self::assertStringStartsWith("Mon prompt\n\nSuite", $provider->getSystemPrompt());
        self::assertStringContainsString('fiches_pages', $provider->getSystemPrompt());
        self::assertStringContainsString('JSON', $provider->getPagePrompt());
        $service = new AiReportGenerator(
            new GeminiAdvisor($http, $provider, 'test', 'test'),
            new AiReportPromptBuilder($this->createStub(PageContentExtractor::class)),
            $this->createStub(OptimizationActionRepository::class),
            $this->createStub(AiReportRepository::class),
            $this->createStub(GscComparisonService::class),
            $this->createStub(TrackedPagesService::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(MessageBusInterface::class),
        );
        self::assertSame(3, $service->advance($report)['analyzed']);
        self::assertStringContainsString('omis', $service->advance($report)['error']);
        self::assertSame(4, $service->advance($report)['analyzed']);
        $fallback = $service->advance($report);
        self::assertTrue($fallback['retry']);
        self::assertSame(10, $fallback['retryAfter']);
        self::assertNull($fallback['error']);
        self::assertStringContainsString('503', $report->getErrorMessage());
        self::assertTrue($service->advance($report)['done']);
        self::assertTrue($report->isOk());
        self::assertCount(5, $calls);
        self::assertSame($calls[1], $calls[2]);
        self::assertSame($calls[3], $calls[4]);
        self::assertSame(['clics' => 312], $calls[4]['kpi']);
        self::assertSame(['title' => 'Titre exact', 'meta_description' => 'Meta exacte'], $calls[4]['fiches_pages'][0]['elements_originaux']);
        self::assertStringNotContainsString('HTML original', json_encode($calls[4]));
        self::assertStringNotContainsString("\n\n\n", $report->getContentText());
        self::assertStringContainsString($urls[0]."\n- ".$urls[1], $report->getContentText());
        foreach ($urls as $url) {
            self::assertSame(1, substr_count($report->getContentText(), $url));
        }
    }
}
