<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\ContextDev\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Bridge\ContextDev\ContextDev;
use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Michael Ryaboy <michael@context.dev>
 */
final class ContextDevTest extends TestCase
{
    public function testToolboxSearchAndSources()
    {
        $response = new JsonMockResponse(['results' => [[
            'title' => 'Symfony Messenger',
            'url' => 'https://symfony.com/doc/current/messenger.html',
            'description' => 'Message handling',
            'highlights' => ['code' => 'SUCCESS', 'highlights' => ['Send messages', 'Handle messages']],
        ]]]);
        $tool = new ContextDev(new MockHttpClient($response), 'test-api-key');
        $toolbox = new Toolbox([$tool]);

        $result = $toolbox->execute(new ToolCall('search-1', 'context_search', ['query' => 'Symfony Messenger']));

        $this->assertSame([[
            'title' => 'Symfony Messenger',
            'url' => 'https://symfony.com/doc/current/messenger.html',
            'description' => 'Send messages'."\n".'Handle messages',
        ]], $result->getResult());
        $this->assertCount(1, $result->getSources());
        $this->assertSame('Send messages'."\n".'Handle messages', $result->getSources()->all()[0]->getContent());
        $this->assertSame('POST', $response->getRequestMethod());
        $this->assertSame('https://api.context.dev/v1/web/search', $response->getRequestUrl());
        $this->assertContains('Authorization: Bearer test-api-key', $response->getRequestOptions()['headers']);
        $this->assertSame(['query' => 'Symfony Messenger', 'numResults' => 10, 'highlightsOptions' => ['enabled' => true]], json_decode($response->getRequestOptions()['body'], true));
        $this->assertSame(0, $response->getRequestOptions()['max_redirects']);
        $this->assertSame(30.0, $response->getRequestOptions()['max_duration']);
    }

    public function testEmptySearch()
    {
        $tool = new ContextDev(new MockHttpClient(new JsonMockResponse(['results' => []])), 'test-api-key');

        $this->assertSame([], $tool('no matches'));
        $this->assertCount(0, $tool->getSourceCollection());
    }

    public function testUnavailableHighlightsAreExplicit()
    {
        $tool = new ContextDev(new MockHttpClient(new JsonMockResponse(['results' => [[
            'url' => 'https://example.com/',
            'highlights' => ['code' => 'TIMEOUT', 'message' => 'private upstream error'],
        ]]])), 'test-api-key');

        $this->assertSame([[
            'title' => '', 'url' => 'https://example.com/', 'description' => 'Highlights unavailable.',
        ]], $tool('partial results', 1));
    }

    #[DataProvider('invalidInput')]
    public function testRejectsInvalidInputBeforeNetwork(string $query, int $count)
    {
        $httpClient = new MockHttpClient();
        $tool = new ContextDev($httpClient, 'test-api-key');
        try {
            $tool($query, $count);
            $this->fail('Invalid input was accepted.');
        } catch (InvalidArgumentException) {
            $this->assertSame(0, $httpClient->getRequestsCount());
        }
    }

    public static function invalidInput(): iterable
    {
        yield ['', 10];
        yield ['  ', 10];
        yield [str_repeat('a', 501), 10];
        yield ['test', 0];
        yield ['test', 101];
    }

    #[DataProvider('failedResponses')]
    public function testProviderErrorsDoNotExposePayloads(string $body, int $status)
    {
        $tool = new ContextDev(new MockHttpClient(new MockResponse($body, ['http_code' => $status])), 'test-api-key');

        try {
            $tool('test');
            $this->fail('Provider failure was accepted.');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('Context.dev search failed', $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('test-api-key', (string) $e);
            $this->assertStringNotContainsString('private-provider-error', (string) $e);
        }
    }

    public static function failedResponses(): iterable
    {
        foreach ([301, 400, 401, 402, 403, 429, 500] as $status) {
            yield (string) $status => ['{"message":"private-provider-error test-api-key"}', $status];
        }
        yield 'invalid JSON' => ['private-provider-error test-api-key', 200];
        yield 'missing results' => ['{"error_code":"INPUT_VALIDATION_ERROR","message":"private-provider-error test-api-key"}', 200];
        yield 'partial results' => ['{"partial":true,"results":[]}', 200];
        yield 'invalid results' => ['{"results":null}', 200];
        yield 'missing URL' => ['{"results":[{"title":"test"}]}', 200];
    }

    public function testTransportFailureDoesNotExposeExceptionChain()
    {
        $httpClient = new MockHttpClient(static function (): never {
            throw new TransportException('private-provider-error test-api-key');
        });
        $tool = new ContextDev($httpClient, 'test-api-key');

        try {
            (new Toolbox([$tool]))->execute(new ToolCall('search-1', 'context_search', ['query' => 'test']));
            $this->fail('Transport failure was accepted.');
        } catch (ToolExecutionException $e) {
            $this->assertStringNotContainsString('test-api-key', (string) $e);
            $this->assertStringNotContainsString('private-provider-error', (string) $e);
        }
    }
}
