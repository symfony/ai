<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Anthropic\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Bridge\Anthropic\ModelClient;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

class ModelClientTest extends TestCase
{
    private MockHttpClient $httpClient;
    private ModelClient $modelClient;
    private Claude $model;

    protected function setUp(): void
    {
        $this->model = new Claude('claude-3-5-sonnet-latest');
    }

    public function testAnthropicBetaHeaderIsSetWithSingleBetaFeature()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.anthropic.com/v1/messages', $url);

            $headers = $this->parseHeaders($options['headers']);

            $this->assertArrayHasKey('anthropic-beta', $headers);
            $this->assertSame('feature-1', $headers['anthropic-beta']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = ['beta_features' => ['feature-1']];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testAnthropicBetaHeaderIsSetWithMultipleBetaFeatures()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $headers = $this->parseHeaders($options['headers']);

            $this->assertArrayHasKey('anthropic-beta', $headers);
            $this->assertSame('feature-1,feature-2,feature-3', $headers['anthropic-beta']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = ['beta_features' => ['feature-1', 'feature-2', 'feature-3']];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testAnthropicBetaHeaderIsNotSetWhenBetaFeaturesIsEmpty()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $headers = $this->parseHeaders($options['headers']);

            $this->assertArrayNotHasKey('anthropic-beta', $headers);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = ['beta_features' => []];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testAnthropicBetaHeaderIsNotSetWhenBetaFeaturesIsNotProvided()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $headers = $this->parseHeaders($options['headers']);

            $this->assertArrayNotHasKey('anthropic-beta', $headers);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = ['some_other_option' => 'value'];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testThinkingOptionAddsBetaHeaderAndPassesThrough()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $headers = $this->parseHeaders($options['headers']);

            $this->assertArrayHasKey('anthropic-beta', $headers);
            $this->assertSame('interleaved-thinking-2025-05-14', $headers['anthropic-beta']);

            $body = json_decode($options['body'], true);
            $this->assertSame(['type' => 'enabled', 'budget_tokens' => 10000], $body['thinking']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = [
            'thinking' => ['type' => 'enabled', 'budget_tokens' => 10000],
        ];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testAdaptiveThinkingDoesNotAddBetaHeaderAndPassesThrough()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $headers = $this->parseHeaders($options['headers']);

            $this->assertArrayNotHasKey('anthropic-beta', $headers);

            $body = json_decode($options['body'], true);
            $this->assertSame(['type' => 'adaptive'], $body['thinking']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = [
            'thinking' => ['type' => 'adaptive'],
        ];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testThinkingBetaHeaderCombinesWithOtherBetaFeatures()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $headers = $this->parseHeaders($options['headers']);

            $this->assertArrayHasKey('anthropic-beta', $headers);
            $this->assertStringContainsString('interleaved-thinking-2025-05-14', $headers['anthropic-beta']);
            $this->assertStringContainsString('other-feature', $headers['anthropic-beta']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = [
            'thinking' => ['type' => 'enabled', 'budget_tokens' => 5000],
            'beta_features' => ['other-feature'],
        ];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testTransformsResponseFormatToOutputConfig()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $headers = $this->parseHeaders($options['headers']);

            $this->assertArrayNotHasKey('anthropic-beta', $headers);

            $body = json_decode($options['body'], true);
            $this->assertArrayHasKey('output_config', $body);
            $this->assertArrayHasKey('format', $body['output_config']);
            $this->assertSame('json_schema', $body['output_config']['format']['type']);
            $this->assertSame(['type' => 'object', 'properties' => ['foo' => ['type' => 'string']]], $body['output_config']['format']['schema']);
            $this->assertArrayNotHasKey('response_format', $body);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = [
            'response_format' => [
                'json_schema' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'foo' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];

        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testResponseFormatPreservesExistingOutputConfig()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);

            $this->assertSame('medium', $body['output_config']['effort']);
            $this->assertSame('json_schema', $body['output_config']['format']['type']);
            $this->assertSame(['type' => 'object'], $body['output_config']['format']['schema']);
            $this->assertArrayNotHasKey('response_format', $body);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = [
            'output_config' => ['effort' => 'medium'],
            'response_format' => [
                'json_schema' => [
                    'schema' => ['type' => 'object'],
                ],
            ],
        ];

        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testToolChoiceDefaultsToAutoWhenToolsArePresent()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $this->assertSame(['type' => 'auto'], $body['tool_choice']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = ['tools' => [['name' => 'noop', 'description' => '', 'input_schema' => []]]];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testToolChoiceFromCallerIsPreserved()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $this->assertSame(['type' => 'tool', 'name' => 'noop'], $body['tool_choice']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = [
            'tools' => [['name' => 'noop', 'description' => '', 'input_schema' => []]],
            'tool_choice' => ['type' => 'tool', 'name' => 'noop'],
        ];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testToolChoiceDefaultsToAutoWithOnlyServerTools()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $this->assertSame(['type' => 'auto'], $body['tool_choice']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = ['server_tools' => ['code_execution' => true]];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testServerToolWebSearchMapsToVersionedTypeAndMergesParams()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $this->assertSame([
                'type' => 'web_search_20250305',
                'name' => 'web_search',
                'max_uses' => 3,
            ], $body['tools'][0]);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = ['server_tools' => ['web_search' => ['max_uses' => 3]]];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testServerToolCodeExecutionMapsWithoutParams()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $this->assertSame([
                'type' => 'code_execution_20250825',
                'name' => 'code_execution',
            ], $body['tools'][0]);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = ['server_tools' => ['code_execution' => true]];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testServerToolsSkipFalsyParams()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $this->assertArrayNotHasKey('tools', $body);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = ['server_tools' => ['web_search' => false, 'code_execution' => null]];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testServerToolsUnknownNameThrows()
    {
        $this->modelClient = new ModelClient(new MockHttpClient(), 'test-api-key');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported Anthropic server tool "web_fetch". Supported server tools are "web_search", "code_execution", "tool_search_tool_bm25", "tool_search_tool_regex". Use the "tools" option to pass an unmapped tool through verbatim.');

        $this->modelClient->request($this->model, ['message' => 'test'], [
            'server_tools' => ['web_fetch' => true],
        ]);
    }

    public function testServerToolsAreAppendedAfterFunctionToolsCacheControl()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);

            $this->assertCount(2, $body['tools']);
            $this->assertSame('tool_a', $body['tools'][0]['name']);
            $this->assertSame('web_search', $body['tools'][1]['name']);

            // Regression guard: cache_control must stay on the last function tool, never migrate to a server tool
            $this->assertArrayHasKey('cache_control', $body['tools'][0]);
            $this->assertArrayNotHasKey('cache_control', $body['tools'][1]);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key', 'short');

        $options = [
            'tools' => [['name' => 'tool_a', 'description' => 'First tool', 'input_schema' => ['type' => 'object']]],
            'server_tools' => ['web_search' => true],
        ];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testCacheControlSkipsDeferredToolsAtTheEnd()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);

            // the tool search server tool is added behind the function tools
            $this->assertSame(['tool_a', 'tool_b', 'tool_c', 'tool_search_tool_bm25'], array_column($body['tools'], 'name'));
            $this->assertArrayNotHasKey('cache_control', $body['tools'][0]);
            $this->assertArrayHasKey('cache_control', $body['tools'][1]);
            $this->assertTrue($body['tools'][2]['defer_loading']);
            $this->assertArrayNotHasKey('cache_control', $body['tools'][2]);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key', 'short');

        $this->modelClient->request($this->model, ['message' => 'test'], [
            'tools' => [
                ['name' => 'tool_a', 'description' => 'First tool', 'input_schema' => ['type' => 'object']],
                ['name' => 'tool_b', 'description' => 'Second tool', 'input_schema' => ['type' => 'object']],
                ['name' => 'tool_c', 'description' => 'Deferred tool', 'input_schema' => ['type' => 'object'], 'defer_loading' => true],
            ],
        ]);
    }

    public function testCacheControlIsNotSetOnTheToolsWhenAllAreDeferred()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);

            foreach ($body['tools'] as $tool) {
                $this->assertArrayNotHasKey('cache_control', $tool);
            }
            $this->assertTrue($body['tools'][0]['defer_loading']);
            $this->assertTrue($body['tools'][1]['defer_loading']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key', 'short');

        $this->modelClient->request($this->model, ['message' => 'test'], [
            'tools' => [
                ['name' => 'tool_a', 'description' => 'First tool', 'input_schema' => ['type' => 'object'], 'defer_loading' => true],
                ['name' => 'tool_b', 'description' => 'Second tool', 'input_schema' => ['type' => 'object'], 'defer_loading' => true],
            ],
        ]);
    }

    public function testServerToolsKeyNeverReachesRequestBody()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $this->assertArrayNotHasKey('server_tools', $body);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = ['server_tools' => ['code_execution' => true]];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testCanonicalMaxOutputTokensIsRenamedToMaxTokens()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $this->assertSame(500, $body['max_tokens']);
            $this->assertArrayNotHasKey('max_output_tokens', $body);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = ['max_output_tokens' => 500];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testHttpOptionsAreSentWithTheRequest()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $this->assertSame(30.0, $options['max_duration']);
            $this->assertSame(['message' => 'test'], json_decode($options['body'], true));

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = ['http_options' => ['max_duration' => 30, 'body' => 'overridden']];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testExplicitMaxTokensWinsOverCanonicalMaxOutputTokens()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $this->assertSame(2000, $body['max_tokens']);
            $this->assertArrayNotHasKey('max_output_tokens', $body);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $options = ['max_tokens' => 2000, 'max_output_tokens' => 500];
        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    public function testStringPayloadThrowsException()
    {
        $this->modelClient = new ModelClient(new MockHttpClient(), 'test-api-key');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Payload must be an array, but a string was given');

        $this->modelClient->request($this->model, 'string payload');
    }

    public function testInvalidCacheRetentionThrowsException()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid cache retention "foo". Supported values are "none", "short" and "long".');

        new ModelClient(new MockHttpClient(), 'test-api-key', 'foo'); // @phpstan-ignore argument.type (testing invalid value)
    }

    public function testDefaultCacheRetentionInjectsEphemeralOnPlainStringContent()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $messages = $body['messages'];

            // Plain string must have been promoted to a block with cache_control
            $this->assertIsArray($messages[0]['content']);
            $this->assertSame('text', $messages[0]['content'][0]['type']);
            $this->assertSame('Hello world', $messages[0]['content'][0]['text']);
            $this->assertSame(['type' => 'ephemeral'], $messages[0]['content'][0]['cache_control']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $payload = ['messages' => [['role' => 'user', 'content' => 'Hello world']]];
        $this->modelClient->request($this->model, $payload);
    }

    public function testLongCacheRetentionInjectsEphemeralWithTtl()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $messages = $body['messages'];

            $this->assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $messages[0]['content'][0]['cache_control']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key', 'long');

        $payload = ['messages' => [['role' => 'user', 'content' => 'Cache for an hour']]];
        $this->modelClient->request($this->model, $payload);
    }

    public function testCustomBaseUrlIsUsedForTheRequest()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url) {
            $this->assertSame('https://anthropic.example.com/v1/messages', $url);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key', 'short', 'https://anthropic.example.com/');

        $this->modelClient->request($this->model, ['messages' => [['role' => 'user', 'content' => 'Hello']]]);
    }

    public function testNoneCacheRetentionDoesNotInject()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $messages = $body['messages'];

            // Content must remain a plain string – no annotation
            $this->assertSame('Hello', $messages[0]['content']);
            $this->assertIsString($messages[0]['content']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key', 'none');

        $payload = ['messages' => [['role' => 'user', 'content' => 'Hello']]];
        $this->modelClient->request($this->model, $payload);
    }

    public function testCacheRetentionInjectsOnLastBlockOfMultiBlockMessage()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $content = $body['messages'][0]['content'];

            $this->assertCount(2, $content);
            // Only the LAST block carries the annotation
            $this->assertArrayNotHasKey('cache_control', $content[0]);
            $this->assertSame(['type' => 'ephemeral'], $content[1]['cache_control']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $payload = ['messages' => [['role' => 'user', 'content' => [
            ['type' => 'text', 'text' => 'First block'],
            ['type' => 'text', 'text' => 'Second block'],
        ]]]];
        $this->modelClient->request($this->model, $payload);
    }

    public function testCacheRetentionAnnotatesLastTwoUserMessagesOnly()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $messages = $body['messages'];

            $this->assertCount(5, $messages);
            $this->assertSame('First user message', $messages[0]['content']);
            $this->assertSame('Acknowledged', $messages[1]['content']);
            $this->assertSame(['type' => 'ephemeral'], $messages[2]['content'][0]['cache_control']);
            $this->assertSame('Acknowledged again', $messages[3]['content']);
            $this->assertSame(['type' => 'ephemeral'], $messages[4]['content'][0]['cache_control']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $payload = ['messages' => [
            ['role' => 'user', 'content' => 'First user message'],
            ['role' => 'assistant', 'content' => 'Acknowledged'],
            ['role' => 'user', 'content' => 'Second user message'],
            ['role' => 'assistant', 'content' => 'Acknowledged again'],
            ['role' => 'user', 'content' => 'Third user message'],
        ]];
        $this->modelClient->request($this->model, $payload);
    }

    public function testCacheRetentionAnnotatesToolResultBlock()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);
            $messages = $body['messages'];

            $lastMessage = end($messages);
            $this->assertSame('user', $lastMessage['role']);
            $lastBlock = end($lastMessage['content']);
            $this->assertSame('tool_result', $lastBlock['type']);
            $this->assertSame(['type' => 'ephemeral'], $lastBlock['cache_control']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $payload = ['messages' => [
            ['role' => 'user', 'content' => 'Run the tool please'],
            ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'call_1', 'name' => 'my_tool', 'input' => ['arg' => 'val']]]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'call_1', 'content' => 'tool output']]],
        ]];
        $this->modelClient->request($this->model, $payload);
    }

    public function testCacheRetentionWithNoMessagesKeyInPayload()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);

            // Payload without messages key should pass through unchanged
            $this->assertSame('test', $body['data']);
            $this->assertArrayNotHasKey('messages', $body);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $payload = ['data' => 'test'];
        $this->modelClient->request($this->model, $payload);
    }

    public function testCacheRetentionWithEmptyMessages()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true);

            $this->assertSame([], $body['messages']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $payload = ['messages' => []];
        $this->modelClient->request($this->model, $payload);
    }

    /**
     * @param array{type: string, ttl?: string} $expectedCacheControl
     */
    #[DataProvider('cacheRetentionProvider')]
    public function testCacheControlShapeForRetentionValue(string $retention, array $expectedCacheControl)
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) use ($expectedCacheControl) {
            $body = json_decode($options['body'], true);
            $messages = $body['messages'];

            $this->assertSame($expectedCacheControl, $messages[0]['content'][0]['cache_control']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key', $retention);

        $payload = ['messages' => [['role' => 'user', 'content' => 'Test']]];
        $this->modelClient->request($this->model, $payload);
    }

    /**
     * @return iterable<string, array{0: string, 1: array{type: string, ttl?: string}}>
     */
    public static function cacheRetentionProvider(): iterable
    {
        yield 'short' => ['short', ['type' => 'ephemeral']];
        yield 'long' => ['long', ['type' => 'ephemeral', 'ttl' => '1h']];
    }

    public function testMalformedUtf8InPayloadDoesNotAbortTheRequest()
    {
        $this->httpClient = new MockHttpClient(function ($method, $url, $options) {
            $headers = $this->parseHeaders($options['headers']);

            $this->assertSame('application/json', $headers['content-type']);
            $this->assertJson($options['body']);
            $this->assertStringContainsString('tool output \ufffd here', $options['body']);

            return new JsonMockResponse('{"success": true}');
        });

        $this->modelClient = new ModelClient($this->httpClient, 'test-api-key');

        $this->modelClient->request($this->model, [
            'messages' => [['role' => 'user', 'content' => "tool output \xB1 here"]],
        ]);
    }

    /**
     * @param list<string> $headers
     *
     * @return array<string, string>
     */
    private function parseHeaders(array $headers): array
    {
        $parsed = [];
        foreach ($headers as $header) {
            if (str_contains($header, ':')) {
                [$key, $value] = explode(':', $header, 2);
                $parsed[trim($key)] = trim($value);
            }
        }

        return $parsed;
    }
}
