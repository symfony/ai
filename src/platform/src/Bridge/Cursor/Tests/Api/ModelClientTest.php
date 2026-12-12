<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Tests\Api;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Cursor\Api\ModelClient;
use Symfony\AI\Platform\Bridge\Cursor\Cursor;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ModelClientTest extends TestCase
{
    /** @var list<array{method: string, url: string, body: mixed, headers: list<string>}> */
    private array $requests = [];

    public function testCreatesAnAgentWithoutRepositoryThenOpensItsStream()
    {
        $client = $this->client(
            new JsonMockResponse(['agent' => ['id' => 'bc-1'], 'run' => ['id' => 'run-1']], ['http_code' => 201]),
            new MockResponse(''),
        );

        $result = $client->request(new Cursor('auto'), 'Hi');

        $this->assertSame('bc-1', $result->getSessionId());
        $this->assertSame('https://api.cursor.com/v1/agents', $this->requests[0]['url']);
        $this->assertSame(['prompt' => ['text' => 'Hi']], $this->requests[0]['body']);
        $this->assertContains('Authorization: Bearer key', $this->requests[0]['headers']);
        $this->assertSame('GET', $this->requests[1]['method']);
        $this->assertSame('https://api.cursor.com/v1/agents/bc-1/runs/run-1/stream', $this->requests[1]['url']);
        $this->assertContains('Accept: text/event-stream', $this->requests[1]['headers']);
    }

    public function testSendsTheChosenModel()
    {
        $client = $this->client(new JsonMockResponse(['agent' => ['id' => 'bc-1'], 'run' => ['id' => 'run-1']]), new MockResponse(''));

        $client->request(new Cursor('composer-2.5'), 'Hi');

        $this->assertSame(['id' => 'composer-2.5'], $this->requests[0]['body']['model']);
    }

    public function testSendsAFollowUpToTheAgentOfTheSession()
    {
        $client = $this->client(new JsonMockResponse(['run' => ['id' => 'run-2']]), new MockResponse(''));

        $client->request(new Cursor('composer-2.5'), ['prompt' => 'Again', 'history' => ['User: Hi']], ['session_id' => 'bc-1']);

        $this->assertSame('https://api.cursor.com/v1/agents/bc-1/runs', $this->requests[0]['url']);
        $this->assertSame(['prompt' => ['text' => 'Again']], $this->requests[0]['body']);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[TestWith([['tools' => [['name' => 'clock']]]])]
    #[TestWith([['mode' => 'ask']])]
    public function testRejectsUnsupportedOptions(array $options)
    {
        $this->expectException(InvalidArgumentException::class);

        $this->client()->request(new Cursor('auto'), 'Hi', $options);
    }

    public function testReportsAPlanWithoutAccess()
    {
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Upgrade your plan');

        $this->client(new JsonMockResponse(['error' => ['code' => 'plan_required', 'message' => 'Upgrade your plan']], ['http_code' => 403]))
            ->request(new Cursor('auto'), 'Hi');
    }

    private function client(MockResponse ...$responses): ModelClient
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses) {
            $this->requests[] = [
                'method' => $method,
                'url' => $url,
                'body' => isset($options['body']) && \is_string($options['body']) ? json_decode($options['body'], true) : null,
                'headers' => $options['headers'],
            ];

            return array_shift($responses);
        });

        return new ModelClient($httpClient, 'key');
    }
}
