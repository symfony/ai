<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Gemini\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Gemini\Decision;
use Symfony\AI\Platform\Bridge\Gemini\Embeddings;
use Symfony\AI\Platform\Bridge\Gemini\Gemini;
use Symfony\AI\Platform\Bridge\Gemini\ModelApiCatalog;
use Symfony\AI\Platform\Bridge\Gemini\ModelCatalog;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ModelApiCatalogTest extends TestCase
{
    public function testKnownModelUsesTheBundledDefinition()
    {
        $catalog = $this->createCatalog('gemini-2.5-flash-image', ['generateContent']);

        $this->assertSame(
            (new ModelCatalog())->getModel('gemini-2.5-flash-image')->getCapabilities(),
            $catalog->getModel('gemini-2.5-flash-image')->getCapabilities(),
        );
    }

    /**
     * @param class-string     $class
     * @param list<string>     $methods
     * @param list<Capability> $capabilities
     */
    #[DataProvider('provideUnknownModels')]
    public function testUnknownModelIsDerivedFromTheApi(string $name, array $methods, string $class, array $capabilities)
    {
        $model = $this->createCatalog($name, $methods)->getModel($name);

        $this->assertInstanceOf($class, $model);
        $this->assertSame($capabilities, $model->getCapabilities());
    }

    /**
     * @return iterable<string, array{string, list<string>, class-string, list<Capability>}>
     */
    public static function provideUnknownModels(): iterable
    {
        yield 'chat' => ['gemini-99-flash', ['generateContent', 'countTokens'], Gemini::class, [
            Capability::INPUT_MESSAGES,
            Capability::INPUT_IMAGE,
            Capability::INPUT_AUDIO,
            Capability::INPUT_VIDEO,
            Capability::INPUT_PDF,
            Capability::OUTPUT_TEXT,
            Capability::OUTPUT_STREAMING,
            Capability::OUTPUT_STRUCTURED,
            Capability::TOOL_CALLING,
        ]];
        yield 'speech' => ['gemini-99-flash-tts', ['generateContent'], Gemini::class, [Capability::INPUT_MESSAGES, Capability::OUTPUT_AUDIO, Capability::TEXT_TO_SPEECH]];
        yield 'image' => ['gemini-nano-banana-99', ['generateContent'], Gemini::class, [Capability::INPUT_MESSAGES, Capability::INPUT_IMAGE, Capability::OUTPUT_TEXT, Capability::OUTPUT_STREAMING, Capability::OUTPUT_IMAGE]];
        yield 'music' => ['lyria-99', ['generateContent'], Gemini::class, [Capability::INPUT_MESSAGES, Capability::INPUT_IMAGE, Capability::OUTPUT_TEXT, Capability::OUTPUT_STREAMING, Capability::OUTPUT_AUDIO]];
        yield 'transcription' => ['gemini-transcribe-99', ['generateContent'], Gemini::class, [Capability::INPUT_MESSAGES, Capability::INPUT_AUDIO, Capability::OUTPUT_TEXT, Capability::OUTPUT_STREAMING]];
        yield 'computer use' => ['gemini-99-computer-use', ['generateContent'], Gemini::class, [Capability::INPUT_MESSAGES, Capability::INPUT_IMAGE, Capability::OUTPUT_TEXT, Capability::OUTPUT_STREAMING, Capability::TOOL_CALLING]];
        yield 'gemma' => ['gemma-99-it', ['generateContent'], Gemini::class, [Capability::INPUT_MESSAGES, Capability::INPUT_IMAGE, Capability::OUTPUT_TEXT, Capability::OUTPUT_STREAMING, Capability::OUTPUT_STRUCTURED, Capability::TOOL_CALLING]];
        yield 'embeddings' => ['gemini-embedding-99', ['embedContent', 'countTokens'], Embeddings::class, [Capability::INPUT_TEXT, Capability::EMBEDDINGS]];
        yield 'decision' => ['gemini-decision-99', ['createDecision'], Decision::class, [Capability::DECISION, Capability::INPUT_TEXT, Capability::INPUT_IMAGE]];
    }

    public function testThinkingIsTakenFromTheApi()
    {
        $this->assertTrue($this->createCatalog('gemini-99-pro', ['generateContent'], true)->getModel('gemini-99-pro')->supports(Capability::THINKING));
        $this->assertFalse($this->createCatalog('gemini-99-pro', ['generateContent'])->getModel('gemini-99-pro')->supports(Capability::THINKING));
    }

    public function testThinkingIsAddedToABundledDefinitionWithoutIt()
    {
        $model = $this->createCatalog('gemini-2.5-flash-image', ['generateContent'], true)->getModel('gemini-2.5-flash-image');

        $this->assertTrue($model->supports(Capability::THINKING));
        $this->assertTrue($model->supports(Capability::OUTPUT_IMAGE));
    }

    public function testModelsTheBridgeCannotCallAreLeftOut()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['models' => [
            ['name' => 'models/gemini-3.1-flash-live-preview', 'supportedGenerationMethods' => ['bidiGenerateContent']],
            ['name' => 'models/genie-4'],
            ['name' => 'models/gemini-omni-flash-preview', 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/antigravity-preview-latest', 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/deep-research-preview-04-2026', 'supportedGenerationMethods' => ['generateContent']],
        ]]));

        $this->assertSame([], (new ModelApiCatalog($httpClient, 'test-key'))->getModels());
    }

    public function testBundledModelTheApiDoesNotListIsNotFound()
    {
        $catalog = $this->createCatalog('gemini-99-pro', ['generateContent']);

        $this->expectException(ModelNotFoundException::class);

        $catalog->getModel('gemini-2.5-flash');
    }

    public function testAllPagesAreFetchedOnce()
    {
        $requests = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): JsonMockResponse {
            $requests[] = [$method, $url];
            self::assertContains('x-goog-api-key: test-key', $options['headers']);

            if (str_contains($url, 'pageToken')) {
                return new JsonMockResponse(['models' => [['name' => 'models/gemini-99-flash', 'supportedGenerationMethods' => ['generateContent']]]]);
            }

            return new JsonMockResponse([
                'models' => [['name' => 'models/gemini-99-pro', 'supportedGenerationMethods' => ['generateContent']]],
                'nextPageToken' => 'next',
            ]);
        });

        $catalog = new ModelApiCatalog($httpClient, 'test-key', 'https://gemini.example.com/');

        $this->assertSame(['gemini-99-flash', 'gemini-99-pro'], array_keys($catalog->getModels()));
        $this->assertSame('gemini-99-pro', $catalog->getModel('gemini-99-pro')->getName());
        $this->assertSame([
            ['GET', 'https://gemini.example.com/v1beta/models?pageSize=1000'],
            ['GET', 'https://gemini.example.com/v1beta/models?pageSize=1000&pageToken=next'],
        ], $requests);
    }

    public function testInvalidApiKeyIsReported()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['error' => ['message' => 'API key not valid.']], ['http_code' => 400]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot retrieve models from the Gemini API');

        (new ModelApiCatalog($httpClient, 'test-key'))->getModels();
    }

    public function testRateLimitIsReportedWithTheRetryDelay()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([], ['http_code' => 429, 'response_headers' => ['retry-after' => '7']]));

        try {
            (new ModelApiCatalog($httpClient, 'test-key'))->getModels();
            $this->fail('Expected RateLimitExceededException to be thrown.');
        } catch (RateLimitExceededException $e) {
            $this->assertSame(7, $e->getRetryAfter());
        }
    }

    public function testFailureOnALaterPageKeepsNoPartialList()
    {
        $firstPage = ['models' => [['name' => 'models/gemini-99-pro', 'supportedGenerationMethods' => ['generateContent']]], 'nextPageToken' => 'next'];
        $catalog = new ModelApiCatalog(new MockHttpClient([
            new JsonMockResponse($firstPage),
            new MockResponse('', ['http_code' => 503]),
            new JsonMockResponse($firstPage),
            new JsonMockResponse(['models' => [['name' => 'models/gemini-99-flash', 'supportedGenerationMethods' => ['generateContent']]]]),
        ]), 'test-key');

        try {
            $catalog->getModels();
            $this->fail('Expected ServerException to be thrown.');
        } catch (ServerException) {
        }

        $this->assertSame(['gemini-99-flash', 'gemini-99-pro'], array_keys($catalog->getModels()));
    }

    #[TestWith(['{}'])]
    #[TestWith(['{"models": "gemini-99-pro"}'])]
    #[TestWith(['<html></html>'])]
    public function testMalformedResponseIsReported(string $body)
    {
        $catalog = new ModelApiCatalog(new MockHttpClient(new MockResponse($body)), 'test-key');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The Gemini API returned a malformed response');

        $catalog->getModels();
    }

    public function testRepeatedPageTokenIsReported()
    {
        $tokens = ['A', 'B', 'A'];
        $catalog = new ModelApiCatalog(new MockHttpClient(static function () use (&$tokens): JsonMockResponse {
            return new JsonMockResponse(['models' => [], 'nextPageToken' => array_shift($tokens)]);
        }), 'test-key');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The Gemini API returned a malformed response, the list of models does not end.');

        $catalog->getModels();
    }

    public function testLaterPageWithoutModelsIsAccepted()
    {
        $catalog = new ModelApiCatalog(new MockHttpClient([
            new JsonMockResponse(['models' => [['name' => 'models/gemini-99-pro', 'supportedGenerationMethods' => ['generateContent']]], 'nextPageToken' => 'next']),
            new MockResponse('{}'),
        ]), 'test-key');

        $this->assertSame(['gemini-99-pro'], array_keys($catalog->getModels()));
    }

    public function testNamesWithoutPrefixAreKeptAndInvalidEntriesSkipped()
    {
        $catalog = new ModelApiCatalog(new MockHttpClient(new JsonMockResponse(['models' => [
            ['name' => 'gemini-99-pro', 'supportedGenerationMethods' => ['generateContent']],
            ['supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/gemini-99-flash', 'supportedGenerationMethods' => 'generateContent'],
        ]])), 'test-key');

        $this->assertSame(['gemini-99-pro'], array_keys($catalog->getModels()));
    }

    public function testModelsAreFetchedAgainAfterAConnectionFailure()
    {
        $catalog = new ModelApiCatalog(new MockHttpClient([
            new MockResponse('', ['error' => 'Connection refused']),
            new JsonMockResponse(['models' => [['name' => 'models/gemini-99-pro', 'supportedGenerationMethods' => ['generateContent']]]]),
        ]), 'test-key');

        try {
            $catalog->getModels();
            $this->fail('Expected TransportException to be thrown.');
        } catch (TransportException $e) {
            $this->assertSame('Cannot connect to the Gemini API: "Connection refused".', $e->getMessage());
        }

        $this->assertSame('gemini-99-pro', $catalog->getModel('gemini-99-pro')->getName());
    }

    /**
     * @param list<string> $methods
     */
    private function createCatalog(string $name, array $methods, bool $thinking = false): ModelApiCatalog
    {
        $model = ['name' => 'models/'.$name, 'supportedGenerationMethods' => $methods];

        if ($thinking) {
            $model['thinking'] = true;
        }

        return new ModelApiCatalog(new MockHttpClient(new JsonMockResponse(['models' => [$model]])), 'test-key');
    }
}
