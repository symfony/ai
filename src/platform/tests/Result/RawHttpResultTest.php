<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Result;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\Stream\SseStream;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Component\HttpClient\Exception\TransportException as HttpClientTransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class RawHttpResultTest extends TestCase
{
    public function testGetData()
    {
        $responseData = ['key' => 'value', 'nested' => ['foo' => 'bar']];
        $response = new MockResponse(json_encode($responseData));

        $httpClient = new MockHttpClient([$response]);
        $actualResponse = $httpClient->request('GET', 'https://example.com');

        $rawResult = new RawHttpResult($actualResponse);

        $this->assertSame($responseData, $rawResult->getData());
    }

    public function testGetObject()
    {
        $response = new MockResponse('{"key": "value"}');

        $httpClient = new MockHttpClient([$response]);
        $actualResponse = $httpClient->request('GET', 'https://example.com');

        $rawResult = new RawHttpResult($actualResponse);

        $this->assertInstanceOf(ResponseInterface::class, $rawResult->getObject());
        $this->assertSame($actualResponse, $rawResult->getObject());
    }

    public function testGetDataWithEmptyResponse()
    {
        $response = new MockResponse('{}');

        $httpClient = new MockHttpClient([$response]);
        $actualResponse = $httpClient->request('GET', 'https://example.com');

        $rawResult = new RawHttpResult($actualResponse);

        $this->assertSame([], $rawResult->getData());
    }

    public function testGetDataWithArrayResponse()
    {
        $responseData = [
            'choices' => [
                ['message' => ['content' => 'Hello']],
            ],
            'usage' => [
                'prompt_tokens' => 10,
                'completion_tokens' => 5,
            ],
        ];
        $response = new MockResponse(json_encode($responseData));

        $httpClient = new MockHttpClient([$response]);
        $actualResponse = $httpClient->request('GET', 'https://example.com');

        $rawResult = new RawHttpResult($actualResponse);

        $this->assertSame($responseData, $rawResult->getData());
    }

    public function testGracefullyHandleEmptyColonInResponseAsCommentAndIgnore()
    {
        $httpClient = new MockHttpClient(new MockResponse(': OPENROUTER PROCESSING, data: {"foo": "bar"}'));
        $eventSourceClient = new EventSourceHttpClient($httpClient);
        $actualResponse = $eventSourceClient->request('GET', 'https://example.com');

        $rawResult = new RawHttpResult($actualResponse, new SseStream());

        $results = iterator_to_array($rawResult->getDataStream());

        $this->assertSame([], $results);
    }

    public function testDebugInfoDoesNotCallAnyMethodOnTheResponse()
    {
        $response = new class implements ResponseInterface {
            public function getStatusCode(): int
            {
                throw new \LogicException(__METHOD__.'() must not be called when dumping.');
            }

            /**
             * @return array<string, list<string>>
             */
            public function getHeaders(bool $throw = true): array
            {
                throw new \LogicException(__METHOD__.'() must not be called when dumping.');
            }

            public function getContent(bool $throw = true): string
            {
                throw new \LogicException(__METHOD__.'() must not be called when dumping.');
            }

            /**
             * @return array<string, mixed>
             */
            public function toArray(bool $throw = true): array
            {
                throw new \LogicException(__METHOD__.'() must not be called when dumping.');
            }

            public function cancel(): void
            {
                throw new \LogicException(__METHOD__.'() must not be called when dumping.');
            }

            public function getInfo(?string $type = null): mixed
            {
                throw new \LogicException(__METHOD__.'() must not be called when dumping.');
            }
        };

        $rawResult = new RawHttpResult($response);

        // Would throw if __debugInfo() called any method on the still-live, not-yet-consumed response.
        $debugInfo = $rawResult->__debugInfo();

        $this->assertIsString($debugInfo["\0Symfony\\AI\\Platform\\Result\\RawHttpResult\0response"]);
        $this->assertStringContainsString($response::class, $debugInfo["\0Symfony\\AI\\Platform\\Result\\RawHttpResult\0response"]);
    }

    public function testDebugInfoKeepsHttpStreamVisible()
    {
        $response = new MockResponse('{}');
        $httpClient = new MockHttpClient([$response]);
        $actualResponse = $httpClient->request('GET', 'https://example.com');
        $httpStream = new SseStream();

        $rawResult = new RawHttpResult($actualResponse, $httpStream);

        $debugInfo = $rawResult->__debugInfo();

        $this->assertSame($httpStream, $debugInfo["\0Symfony\\AI\\Platform\\Result\\RawHttpResult\0httpStream"]);
    }

    public function testGetDataStreamConvertsConnectionLostMidStream()
    {
        $body = static function (): \Generator {
            yield "data: {\"text\": \"Hello\"}\n\n";
            throw new HttpClientTransportException('Connection reset by peer');
        };
        $httpClient = new MockHttpClient(new MockResponse($body(), ['response_headers' => ['content-type' => 'text/event-stream']]));
        $response = (new EventSourceHttpClient($httpClient))->request('GET', 'https://example.com');

        $stream = (new RawHttpResult($response))->getDataStream();
        $this->assertInstanceOf(\Generator::class, $stream);
        $this->assertSame(['text' => 'Hello'], $stream->current());

        try {
            $stream->next();
            $this->fail('Expected TransportException to be thrown.');
        } catch (TransportException $exception) {
            $this->assertInstanceOf(TransportExceptionInterface::class, $exception->getPrevious());
        }
    }

    public function testGetDataStreamConvertsInvalidJson()
    {
        $httpClient = new MockHttpClient(new MockResponse("data: {invalid\n\n", ['response_headers' => ['content-type' => 'text/event-stream']]));
        $response = (new EventSourceHttpClient($httpClient))->request('GET', 'https://example.com');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The response of the provider could not be decoded: "Syntax error');

        iterator_to_array((new RawHttpResult($response))->getDataStream());
    }
}
