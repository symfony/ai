<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\SerpApi\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\AI\Agent\Bridge\SerpApi\SerpApi;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Agent\Toolbox\ToolFactory\ReflectionToolFactory;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SerpApiTest extends TestCase
{
    public function testReturnsSearchResults()
    {
        $result = JsonMockResponse::fromFile(__DIR__.'/Fixtures/search-results.json');
        $httpClient = new MockHttpClient($result);
        $serpApi = new SerpApi($httpClient, 'test-api-key');

        $sources = new SourceCollection();
        $results = $serpApi('symfony ai framework', $sources);

        $this->assertCount(3, $results);
        $this->assertArrayHasKey('title', $results[0]);
        $this->assertSame('Symfony AI - Build AI-powered applications', $results[0]['title']);
        $this->assertArrayHasKey('link', $results[0]);
        $this->assertSame('https://symfony.com/ai', $results[0]['link']);
        $this->assertArrayHasKey('content', $results[0]);
        $this->assertSame('The Symfony AI component provides a unified interface to interact with various AI platforms and build intelligent applications.', $results[0]['content']);
        $this->assertCount(3, $sources);
        $this->assertSame('https://symfony.com/ai', $sources->all()[0]->getReference());
    }

    public function testPassesCorrectParametersToApi()
    {
        $result = JsonMockResponse::fromFile(__DIR__.'/Fixtures/search-results.json');
        $httpClient = new MockHttpClient($result);
        $serpApi = new SerpApi($httpClient, 'test-api-key');

        $serpApi('test query', new SourceCollection());

        $request = $result->getRequestUrl();
        $this->assertStringContainsString('q=test%20query', $request);
        $this->assertStringContainsString('api_key=test-api-key', $request);
    }

    public function testHandlesEmptyResults()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['organic_results' => []]));
        $serpApi = new SerpApi($httpClient, 'test-api-key');

        $results = $serpApi('this should return nothing', new SourceCollection());

        $this->assertEmpty($results);
    }

    #[DataProvider('provideFailingResponses')]
    public function testFailedRequestDoesNotExposeTheApiKey(MockResponse|\Closure $response)
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{message: string, context: array<string, mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['message' => (string) $message, 'context' => $context];
            }
        };
        $toolbox = new Toolbox([new SerpApi(new MockHttpClient($response), 'test-api-key')], new ReflectionToolFactory(), new ToolCallArgumentResolver(), $logger);

        try {
            $toolbox->execute(new ToolCall('call_1', 'serpapi', ['query' => 'symfony']));
            $this->fail('The tool call should have failed.');
        } catch (ToolExecutionException $e) {
            $this->assertExceptionChainDoesNotContain('test-api-key', $e);
        }

        $loggedExceptions = array_column(array_column($logger->records, 'context'), 'exception');
        $this->assertCount(1, $loggedExceptions);
        $this->assertExceptionChainDoesNotContain('test-api-key', $loggedExceptions[0]);
        foreach ($logger->records as $record) {
            $this->assertStringNotContainsString('test-api-key', $record['message']);
        }
    }

    /**
     * @return iterable<string, array{MockResponse|\Closure}>
     */
    public static function provideFailingResponses(): iterable
    {
        yield 'error status' => [new MockResponse('Unauthorized', ['http_code' => 401])];
        yield 'invalid JSON' => [new MockResponse('<html></html>')];
        yield 'transport error' => [static fn (string $method, string $url) => throw new TransportException(\sprintf('Could not resolve host for "%s".', $url))];
    }

    public function testEffects()
    {
        $tools = iterator_to_array((new ReflectionToolFactory())->getTool(SerpApi::class), false);

        $this->assertCount(1, $tools);
        $this->assertSame([Effect::ReadOnly, Effect::OpenWorld], $tools[0]->getEffects());
    }

    private function assertExceptionChainDoesNotContain(string $needle, ?\Throwable $exception): void
    {
        for (; null !== $exception; $exception = $exception->getPrevious()) {
            $this->assertStringNotContainsString($needle, $exception->getMessage());
        }
    }
}
