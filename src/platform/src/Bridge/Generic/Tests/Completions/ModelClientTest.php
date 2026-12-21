<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Generic\Tests\Completions;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Generic\Completions\ModelClient;
use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface as HttpResponse;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ModelClientTest extends TestCase
{
    public function testItIsSupportingTheCorrectModel()
    {
        $modelClient = new ModelClient(new MockHttpClient(), 'http://localhost:8000/v1');

        $this->assertTrue($modelClient->supports(new CompletionsModel('gpt-4o')));
    }

    public function testStringPayloadThrowsException()
    {
        $modelClient = new ModelClient(new MockHttpClient(), 'http://localhost:8000/v1');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Payload must be an array, but a string was given');

        $modelClient->request(new CompletionsModel('gpt-4o'), 'string payload');
    }

    public function testItIsExecutingTheCorrectRequest()
    {
        $resultCallback = static function (string $method, string $url, array $options): HttpResponse {
            self::assertSame('POST', $method);
            self::assertSame('http://localhost:8000/v1/chat/completions', $url);
            self::assertSame('Authorization: Bearer sk-valid-api-key', $options['normalized_headers']['authorization'][0]);
            self::assertSame('{"temperature":1,"model":"gpt-4o","messages":[{"role":"user","content":"test message"}]}', $options['body']);

            return new MockResponse();
        };
        $httpClient = new MockHttpClient([$resultCallback]);
        $modelClient = new ModelClient($httpClient, 'http://localhost:8000/v1', 'sk-valid-api-key');
        $modelClient->request(new CompletionsModel('gpt-4o'), ['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => 'test message']]], ['temperature' => 1]);
    }

    public function testItIsExecutingTheCorrectRequestWithArrayPayload()
    {
        $resultCallback = static function (string $method, string $url, array $options): HttpResponse {
            self::assertSame('POST', $method);
            self::assertSame('http://localhost:8000/v1/chat/completions', $url);
            self::assertSame('Authorization: Bearer sk-valid-api-key', $options['normalized_headers']['authorization'][0]);
            self::assertSame('{"temperature":0.7,"model":"gpt-4o","messages":[{"role":"user","content":"Hello"}]}', $options['body']);

            return new MockResponse();
        };
        $httpClient = new MockHttpClient([$resultCallback]);
        $modelClient = new ModelClient($httpClient, 'http://localhost:8000/v1', 'sk-valid-api-key');
        $modelClient->request(new CompletionsModel('gpt-4o'), ['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => 'Hello']]], ['temperature' => 0.7]);
    }

    public function testItRequestsUsageForStreamedResponses()
    {
        $resultCallback = function (string $method, string $url, array $options): HttpResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('http://localhost:8000/v1/chat/completions', $url);
            $this->assertSame('Authorization: Bearer sk-valid-api-key', $options['normalized_headers']['authorization'][0]);

            $this->assertSame('{"stream":true,"stream_options":{"include_usage":true},"model":"gpt-4o","messages":[{"role":"user","content":"Hello"}]}', $options['body']);

            return new MockResponse();
        };
        $httpClient = new MockHttpClient([$resultCallback]);
        $modelClient = new ModelClient($httpClient, 'http://localhost:8000/v1', 'sk-valid-api-key');
        $modelClient->request(
            new CompletionsModel('gpt-4o'),
            ['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => 'Hello']]],
            ['stream' => true],
        );
    }

    public function testItPreservesExplicitStreamOptionsForStreamedResponses()
    {
        $resultCallback = function (string $method, string $url, array $options): HttpResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('http://localhost:8000/v1/chat/completions', $url);
            $this->assertSame('Authorization: Bearer sk-valid-api-key', $options['normalized_headers']['authorization'][0]);

            $this->assertSame('{"stream":true,"stream_options":{"foo":"bar"},"model":"gpt-4o","messages":[{"role":"user","content":"Hello"}]}', $options['body']);

            return new MockResponse();
        };
        $httpClient = new MockHttpClient([$resultCallback]);
        $modelClient = new ModelClient($httpClient, 'http://localhost:8000/v1', 'sk-valid-api-key');
        $modelClient->request(
            new CompletionsModel('gpt-4o'),
            ['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => 'Hello']]],
            ['stream' => true, 'stream_options' => ['foo' => 'bar']],
        );
    }

    #[TestWith(['https://api.inference.eu/v1', 'https://api.inference.eu/v1/chat/completions'])]
    #[TestWith(['https://api.inference.com/v1', 'https://api.inference.com/v1/chat/completions'])]
    #[TestWith(['https://api.inference.com/v1/', 'https://api.inference.com/v1/chat/completions'])]
    #[TestWith(['https://api.inference.com/v1///', 'https://api.inference.com/v1/chat/completions'])]
    public function testItUsesCorrectBaseUrl(string $baseUrl, string $expectedUrl)
    {
        $resultCallback = static function (string $method, string $url, array $options) use ($expectedUrl): HttpResponse {
            self::assertSame('POST', $method);
            self::assertSame($expectedUrl, $url);
            self::assertSame('Authorization: Bearer sk-valid-api-key', $options['normalized_headers']['authorization'][0]);

            return new MockResponse();
        };
        $httpClient = new MockHttpClient([$resultCallback]);
        $modelClient = new ModelClient($httpClient, $baseUrl, 'sk-valid-api-key');
        $modelClient->request(new CompletionsModel('gpt-4o'), ['messages' => []]);
    }

    #[TestWith(['/custom/path', 'https://api.inference.com/custom/path'])]
    #[TestWith(['/v1/alternative/endpoint', 'https://api.inference.com/v1/alternative/endpoint'])]
    public function testsItUsesCorrectPathIfProvided(string $path, string $expectedUrl)
    {
        $resultCallback = static function (string $method, string $url, array $options) use ($expectedUrl): HttpResponse {
            self::assertSame('POST', $method);
            self::assertSame($expectedUrl, $url);
            self::assertSame('Authorization: Bearer sk-valid-api-key', $options['normalized_headers']['authorization'][0]);

            return new MockResponse();
        };
        $httpClient = new MockHttpClient([$resultCallback]);
        $modelClient = new ModelClient($httpClient, 'https://api.inference.com', 'sk-valid-api-key', $path);
        $modelClient->request(new CompletionsModel('gpt-4o'), ['messages' => []]);
    }

    public function testMalformedUtf8InPayloadDoesNotAbortTheRequest()
    {
        $resultCallback = static function (string $method, string $url, array $options): HttpResponse {
            self::assertSame('Content-Type: application/json', $options['normalized_headers']['content-type'][0]);
            self::assertJson($options['body']);
            self::assertStringContainsString('tool output \ufffd here', $options['body']);

            return new MockResponse();
        };
        $httpClient = new MockHttpClient([$resultCallback]);
        $modelClient = new ModelClient($httpClient, 'http://localhost:8000/v1', 'sk-valid-api-key');
        $modelClient->request(new CompletionsModel('gpt-4o'), ['messages' => [['role' => 'user', 'content' => "tool output \xB1 here"]]]);
    }

    public function testCanonicalMaxOutputTokensIsRenamedToMaxTokens()
    {
        $capturedBody = $this->captureRequestBody(['max_output_tokens' => 500]);

        $this->assertSame(500, $capturedBody['max_tokens']);
        $this->assertArrayNotHasKey('max_output_tokens', $capturedBody);
    }

    public function testExplicitMaxTokensWinsOverCanonicalMaxOutputTokens()
    {
        $capturedBody = $this->captureRequestBody(['max_tokens' => 2000, 'max_output_tokens' => 500]);

        $this->assertSame(2000, $capturedBody['max_tokens']);
        $this->assertArrayNotHasKey('max_output_tokens', $capturedBody);
    }

    public function testHttpOptionsAreSentWithTheRequest()
    {
        $httpClient = new MockHttpClient(function ($method, $url, $options) {
            $this->assertSame(30.0, $options['max_duration']);
            $this->assertSame(['messages' => [['role' => 'user', 'content' => 'Hello']]], json_decode($options['body'], true));

            return new MockResponse();
        });

        $modelClient = new ModelClient($httpClient, 'http://localhost:8000/v1', 'sk-valid-api-key');
        $modelClient->request(new CompletionsModel('gpt-4o'), [
            'messages' => [['role' => 'user', 'content' => 'Hello']],
        ], ['http_options' => ['max_duration' => 30, 'body' => 'overridden']]);
    }

    public function testToolChoiceDefaultsToAutoWhenToolsAreProvided()
    {
        $capturedBody = $this->captureRequestBody(['tools' => $this->tools()]);

        $this->assertSame('auto', $capturedBody['tool_choice']);
    }

    public function testToolChoiceIsNotOverriddenWhenExplicitlySet()
    {
        $capturedBody = $this->captureRequestBody(['tools' => $this->tools(), 'tool_choice' => 'required']);

        $this->assertSame('required', $capturedBody['tool_choice']);
    }

    public function testToolChoiceIsNotSetWhenNoToolsAreProvided()
    {
        $capturedBody = $this->captureRequestBody([]);

        $this->assertArrayNotHasKey('tool_choice', $capturedBody);
    }

    public function testToolChoiceIsNotSetWhenToolsAreEmpty()
    {
        $capturedBody = $this->captureRequestBody(['tools' => []]);

        $this->assertArrayNotHasKey('tool_choice', $capturedBody);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function captureRequestBody(array $options): array
    {
        $capturedBody = null;

        $httpClient = new MockHttpClient(static function ($method, $url, $httpOptions) use (&$capturedBody) {
            $capturedBody = json_decode($httpOptions['body'], true);

            return new MockResponse(json_encode([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Hello']]],
            ]));
        });

        $modelClient = new ModelClient($httpClient, 'http://localhost:8000/v1', 'sk-valid-api-key');
        $modelClient->request(new CompletionsModel('gpt-4o'), [
            'messages' => [['role' => 'user', 'content' => 'Hello']],
        ], $options);

        $this->assertIsArray($capturedBody);

        return $capturedBody;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tools(): array
    {
        return [
            ['type' => 'function', 'function' => ['name' => 'tool_a', 'description' => 'First tool']],
        ];
    }
}
