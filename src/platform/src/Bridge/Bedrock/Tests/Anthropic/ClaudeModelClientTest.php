<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Bedrock\Tests\Anthropic;

use AsyncAws\BedrockRuntime\BedrockRuntimeClient;
use AsyncAws\BedrockRuntime\Input\InvokeModelRequest;
use AsyncAws\BedrockRuntime\Result\InvokeModelResponse;
use AsyncAws\Core\Configuration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Bridge\Bedrock\Anthropic\ClaudeModelClient;
use Symfony\AI\Platform\Bridge\Bedrock\RawBedrockResult;

final class ClaudeModelClientTest extends TestCase
{
    private const VERSION = '2023-05-31';

    private MockObject&BedrockRuntimeClient $bedrockClient;
    private ClaudeModelClient $modelClient;
    private Claude $model;

    protected function setUp(): void
    {
        $this->model = new Claude('claude-sonnet-4-6');
        $this->bedrockClient = $this->getMockBuilder(BedrockRuntimeClient::class)
            ->setConstructorArgs([
                Configuration::create([Configuration::OPTION_REGION => Configuration::DEFAULT_REGION]),
            ])
            ->onlyMethods(['invokeModel'])
            ->getMock();
    }

    public function testPassesModelIdWithoutSuffix()
    {
        $this->bedrockClient->expects($this->once())
            ->method('invokeModel')
            ->with($this->callback(function ($arg) {
                $this->assertInstanceOf(InvokeModelRequest::class, $arg);
                $this->assertSame('us.anthropic.claude-sonnet-4-6', $arg->getModelId());
                $this->assertSame('application/json', $arg->getContentType());
                $this->assertJson($arg->getBody());

                return true;
            }))
            ->willReturn($this->createMock(InvokeModelResponse::class));

        $this->modelClient = new ClaudeModelClient($this->bedrockClient, self::VERSION);

        $response = $this->modelClient->request($this->model, ['message' => 'test']);
        $this->assertInstanceOf(RawBedrockResult::class, $response);
    }

    public function testPassesModelIdWithVersionSuffix()
    {
        $this->bedrockClient->expects($this->once())
            ->method('invokeModel')
            ->with($this->callback(function ($arg) {
                $this->assertInstanceOf(InvokeModelRequest::class, $arg);
                $this->assertSame('us.anthropic.claude-sonnet-4-5-20250929-v1:0', $arg->getModelId());

                return true;
            }))
            ->willReturn($this->createMock(InvokeModelResponse::class));

        $this->modelClient = new ClaudeModelClient($this->bedrockClient, self::VERSION);

        $response = $this->modelClient->request(new Claude('claude-sonnet-4-5-20250929'), ['message' => 'test']);
        $this->assertInstanceOf(RawBedrockResult::class, $response);
    }

    public function testPassesModelIdWithV1Suffix()
    {
        $this->bedrockClient->expects($this->once())
            ->method('invokeModel')
            ->with($this->callback(function ($arg) {
                $this->assertInstanceOf(InvokeModelRequest::class, $arg);
                $this->assertSame('us.anthropic.claude-opus-4-6-v1', $arg->getModelId());

                return true;
            }))
            ->willReturn($this->createMock(InvokeModelResponse::class));

        $this->modelClient = new ClaudeModelClient($this->bedrockClient, self::VERSION);

        $response = $this->modelClient->request(new Claude('claude-opus-4-6'), ['message' => 'test']);
        $this->assertInstanceOf(RawBedrockResult::class, $response);
    }

    public function testPassesModelIdWithCustomOverride()
    {
        $this->bedrockClient->expects($this->once())
            ->method('invokeModel')
            ->with($this->callback(function ($arg) {
                $this->assertInstanceOf(InvokeModelRequest::class, $arg);
                $this->assertSame('us.anthropic.claude-custom-model-v2:0', $arg->getModelId());

                return true;
            }))
            ->willReturn($this->createMock(InvokeModelResponse::class));

        $this->modelClient = new ClaudeModelClient(
            $this->bedrockClient,
            self::VERSION,
            ['claude-custom-model' => 'claude-custom-model-v2:0']
        );

        $response = $this->modelClient->request(new Claude('claude-custom-model'), ['message' => 'test']);
        $this->assertInstanceOf(RawBedrockResult::class, $response);
    }

    public function testPassesUnknownModelNameAsIs()
    {
        $this->bedrockClient->expects($this->once())
            ->method('invokeModel')
            ->with($this->callback(function ($arg) {
                $this->assertInstanceOf(InvokeModelRequest::class, $arg);
                $this->assertSame('us.anthropic.claude-unknown-model', $arg->getModelId());

                return true;
            }))
            ->willReturn($this->createMock(InvokeModelResponse::class));

        $this->modelClient = new ClaudeModelClient($this->bedrockClient, self::VERSION);

        $response = $this->modelClient->request(new Claude('claude-unknown-model'), ['message' => 'test']);
        $this->assertInstanceOf(RawBedrockResult::class, $response);
    }

    public function testUnsetsModelName()
    {
        $this->bedrockClient->expects($this->once())
            ->method('invokeModel')
            ->with($this->callback(function ($arg) {
                $this->assertInstanceOf(InvokeModelRequest::class, $arg);
                $this->assertSame('application/json', $arg->getContentType());
                $this->assertJson($arg->getBody());

                $body = json_decode($arg->getBody(), true);
                $this->assertArrayNotHasKey('model', $body);

                return true;
            }))
            ->willReturn($this->createMock(InvokeModelResponse::class));

        $this->modelClient = new ClaudeModelClient($this->bedrockClient, self::VERSION);

        $response = $this->modelClient->request($this->model, ['message' => 'test', 'model' => 'claude']);
        $this->assertInstanceOf(RawBedrockResult::class, $response);
    }

    public function testSetsAnthropicVersion()
    {
        $this->bedrockClient->expects($this->once())
            ->method('invokeModel')
            ->with($this->callback(function ($arg) {
                $this->assertInstanceOf(InvokeModelRequest::class, $arg);
                $this->assertSame('application/json', $arg->getContentType());
                $this->assertJson($arg->getBody());

                $body = json_decode($arg->getBody(), true);
                $this->assertSame('bedrock-'.self::VERSION, $body['anthropic_version']);

                return true;
            }))
            ->willReturn($this->createMock(InvokeModelResponse::class));

        $this->modelClient = new ClaudeModelClient($this->bedrockClient, self::VERSION);

        $response = $this->modelClient->request($this->model, ['message' => 'test']);
        $this->assertInstanceOf(RawBedrockResult::class, $response);
    }

    public function testSetsToolOptionsIfToolsEnabled()
    {
        $this->bedrockClient->expects($this->once())
            ->method('invokeModel')
            ->with($this->callback(function ($arg) {
                $this->assertInstanceOf(InvokeModelRequest::class, $arg);
                $this->assertSame('application/json', $arg->getContentType());
                $this->assertJson($arg->getBody());

                $body = json_decode($arg->getBody(), true);
                $this->assertSame(['type' => 'auto'], $body['tool_choice']);

                return true;
            }))
            ->willReturn($this->createMock(InvokeModelResponse::class));

        $this->modelClient = new ClaudeModelClient($this->bedrockClient, self::VERSION);

        $options = [
            'tools' => ['Tool'],
        ];

        $response = $this->modelClient->request($this->model, ['message' => 'test'], $options);
        $this->assertInstanceOf(RawBedrockResult::class, $response);
    }

    public function testNoToolsAndNoToolChoiceWhenNoToolIsAllowed()
    {
        $this->bedrockClient->expects($this->once())
            ->method('invokeModel')
            ->with($this->callback(function ($arg) {
                $body = json_decode($arg->getBody(), true);
                $this->assertArrayNotHasKey('tools', $body);
                $this->assertArrayNotHasKey('tool_choice', $body);

                return true;
            }))
            ->willReturn($this->createMock(InvokeModelResponse::class));

        $this->modelClient = new ClaudeModelClient($this->bedrockClient, self::VERSION);

        $this->modelClient->request($this->model, ['message' => 'test'], ['tools' => []]);
    }

    public function testToolChoiceFromCallerIsPreserved()
    {
        $this->bedrockClient->expects($this->once())
            ->method('invokeModel')
            ->with($this->callback(function ($arg) {
                $this->assertInstanceOf(InvokeModelRequest::class, $arg);
                $body = json_decode($arg->getBody(), true);
                $this->assertSame(['type' => 'tool', 'name' => 'noop'], $body['tool_choice']);

                return true;
            }))
            ->willReturn($this->createMock(InvokeModelResponse::class));

        $this->modelClient = new ClaudeModelClient($this->bedrockClient, self::VERSION);

        $options = [
            'tools' => ['Tool'],
            'tool_choice' => ['type' => 'tool', 'name' => 'noop'],
        ];

        $response = $this->modelClient->request($this->model, ['message' => 'test'], $options);
        $this->assertInstanceOf(RawBedrockResult::class, $response);
    }

    public function testTransformsResponseFormatToOutputConfig()
    {
        $this->bedrockClient->expects($this->once())
            ->method('invokeModel')
            ->with($this->callback(function ($arg) {
                $this->assertInstanceOf(InvokeModelRequest::class, $arg);
                $this->assertSame('application/json', $arg->getContentType());
                $this->assertJson($arg->getBody());

                $body = json_decode($arg->getBody(), true);
                $this->assertArrayHasKey('output_config', $body);
                $this->assertArrayHasKey('format', $body['output_config']);
                $this->assertSame('json_schema', $body['output_config']['format']['type']);
                $this->assertSame(['type' => 'object', 'properties' => ['foo' => ['type' => 'string']]], $body['output_config']['format']['schema']);
                $this->assertArrayNotHasKey('response_format', $body);

                return true;
            }))
            ->willReturn($this->createMock(InvokeModelResponse::class));

        $this->modelClient = new ClaudeModelClient($this->bedrockClient, self::VERSION);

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

        $response = $this->modelClient->request($this->model, ['message' => 'test'], $options);
        $this->assertInstanceOf(RawBedrockResult::class, $response);
    }

    public function testResponseFormatPreservesExistingOutputConfig()
    {
        $this->bedrockClient->expects($this->once())
            ->method('invokeModel')
            ->with($this->callback(function ($arg) {
                $body = json_decode($arg->getBody(), true);

                $this->assertSame('medium', $body['output_config']['effort']);
                $this->assertSame('json_schema', $body['output_config']['format']['type']);
                $this->assertSame(['type' => 'object'], $body['output_config']['format']['schema']);
                $this->assertArrayNotHasKey('response_format', $body);

                return true;
            }))
            ->willReturn($this->createMock(InvokeModelResponse::class));

        $this->modelClient = new ClaudeModelClient($this->bedrockClient, self::VERSION);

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

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('provideMaxTokensOptions')]
    public function testTranslatesCanonicalMaxOutputTokens(array $options, int $expectedMaxTokens)
    {
        $this->bedrockClient->expects($this->once())
            ->method('invokeModel')
            ->with($this->callback(function ($arg) use ($expectedMaxTokens) {
                $body = json_decode($arg->getBody(), true);
                $this->assertSame($expectedMaxTokens, $body['max_tokens']);
                $this->assertArrayNotHasKey('max_output_tokens', $body);

                return true;
            }))
            ->willReturn($this->createMock(InvokeModelResponse::class));

        $this->modelClient = new ClaudeModelClient($this->bedrockClient, self::VERSION);

        $this->modelClient->request($this->model, ['message' => 'test'], $options);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int}>
     */
    public static function provideMaxTokensOptions(): iterable
    {
        yield 'canonical only' => [['max_output_tokens' => 500], 500];
        yield 'explicit max_tokens wins' => [['max_tokens' => 2000, 'max_output_tokens' => 500], 2000];
    }

    public function testHttpOptionsAreNotSentInTheBody()
    {
        $this->bedrockClient->expects($this->once())
            ->method('invokeModel')
            ->with($this->callback(function ($arg) {
                $this->assertInstanceOf(InvokeModelRequest::class, $arg);
                $this->assertArrayNotHasKey('http_options', json_decode($arg->getBody(), true));

                return true;
            }))
            ->willReturn($this->createMock(InvokeModelResponse::class));

        $this->modelClient = new ClaudeModelClient($this->bedrockClient, self::VERSION);

        $this->modelClient->request($this->model, ['message' => 'test'], ['http_options' => ['max_duration' => 30]]);
    }
}
