<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Mistral\Tests\Batch;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Mistral\Batch\JobClient;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\JobFailedException;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\AI\Platform\Job\JobHandle;
use Symfony\AI\Platform\Job\JobStateCase;
use Symfony\AI\Platform\Result\BatchItem;
use Symfony\AI\Platform\Result\BatchItemCase;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException as HttpClientInvalidArgumentException;
use Symfony\Component\HttpClient\Exception\TransportException as HttpClientTransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Anthony Hacart <anthony.hacart@gmail.com>
 */
final class JobClientTest extends TestCase
{
    private const SUCCEEDED_LINE = '{"id":"batch-376c235c-cf3d1837-0","custom_id":"capital-fr","response":{"status_code":200,"body":{"id":"cc8d8fd515a94379a58f5c21329b41c5","object":"chat.completion","model":"mistral-small-latest","usage":{"prompt_tokens":22,"completion_tokens":8,"total_tokens":30},"created":1796251987,"choices":[{"index":0,"finish_reason":"stop","message":{"role":"assistant","content":"The capital of France is Paris.","tool_calls":null,"prefix":false}}]}},"error":null}';

    private const FAILED_LINE = '{"id":"batch-376c235c-cf3d1837-1008","custom_id":"bad-tool-choice","response":{"status_code":400,"body":"{\"object\":\"error\",\"message\":\"No tools provided for tool choice `any`\",\"type\":\"invalid_request_invalid_args\",\"param\":null,\"code\":\"3051\",\"raw_status_code\":400}"},"error":null}';

    public function testItOnlySupportsItsOwnBatchHandles()
    {
        $jobClient = new JobClient(new MockHttpClient(), 'test-api-key');

        $this->assertTrue($jobClient->supports(self::handle()));
        $this->assertFalse($jobClient->supports(new JobHandle('batch_123', ['kind' => 'openai_batch'])));
        $this->assertFalse($jobClient->supports(new JobHandle('376c235c')));
    }

    #[TestWith(['QUEUED', JobStateCase::QUEUED])]
    #[TestWith(['RUNNING', JobStateCase::RUNNING])]
    #[TestWith(['CANCELLATION_REQUESTED', JobStateCase::RUNNING])]
    #[TestWith(['SUCCESS', JobStateCase::SUCCEEDED])]
    #[TestWith(['FAILED', JobStateCase::FAILED])]
    #[TestWith(['TIMEOUT_EXCEEDED', JobStateCase::EXPIRED])]
    #[TestWith(['CANCELLED', JobStateCase::CANCELED])]
    #[TestWith(['SOMETHING_NEW', JobStateCase::UNKNOWN])]
    public function testItMapsTheStatesMistralReports(string $raw, JobStateCase $expected)
    {
        $jobClient = new JobClient(new MockHttpClient(new JsonMockResponse(['id' => '376c235c', 'status' => $raw])), 'test-api-key');

        $status = $jobClient->getStatus(self::handle());

        $this->assertSame($expected, $status->getCase());
        $this->assertSame($raw, $status->getRaw());
    }

    public function testItReportsTheFailureMistralStates()
    {
        $jobClient = new JobClient(new MockHttpClient(new JsonMockResponse([
            'status' => 'FAILED',
            'errors' => [['message' => 'The input file could not be read.', 'count' => 1]],
        ])), 'test-api-key');

        $this->assertSame('The input file could not be read.', $jobClient->getStatus(self::handle())->getError());
    }

    public function testASucceededBatchLeavesTheFailuresOfSingleRequestsToItsItems()
    {
        $jobClient = new JobClient(new MockHttpClient(new JsonMockResponse([
            'status' => 'SUCCESS',
            'errors' => [['message' => 'HTTP Error, status code: 400', 'count' => 1]],
        ])), 'test-api-key');

        $this->assertNull($jobClient->getStatus(self::handle())->getError());
    }

    public function testItAsksTheBatchOfTheConfiguredBaseUrl()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('GET', $method);
            $this->assertSame('https://mistral.example.com/v1/batch/jobs/376c235c', $url);
            $this->assertSame('Authorization: Bearer test-api-key', $options['normalized_headers']['authorization'][0]);

            return new JsonMockResponse(['status' => 'RUNNING']);
        });

        (new JobClient($httpClient, 'test-api-key', 'https://mistral.example.com/'))->getStatus(self::handle());
    }

    public function testItReportsABatchMistralDoesNotKnow()
    {
        $jobClient = new JobClient(new MockHttpClient(new JsonMockResponse(['detail' => 'Batch job not found'], ['http_code' => 404])), 'test-api-key');

        $this->expectException(ModelNotFoundException::class);
        $this->expectExceptionMessage('Batch job not found');

        $jobClient->getStatus(self::handle());
    }

    public function testItReadsTheResultsOfAFinishedBatch()
    {
        $requested = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $method.' '.$url;

            return str_contains($url, '/v1/files/')
                ? new MockResponse(self::SUCCEEDED_LINE."\n")
                : new JsonMockResponse(['status' => 'SUCCESS', 'output_file' => 'b8701b7c', 'error_file' => null]);
        });

        $items = self::items(new JobClient($httpClient, 'test-api-key'));

        $this->assertSame(['GET https://api.mistral.ai/v1/batch/jobs/376c235c', 'GET https://api.mistral.ai/v1/files/b8701b7c/content'], $requested);
        $this->assertCount(1, $items);
        $this->assertSame('capital-fr', $items[0]->getId());
        $this->assertTrue($items[0]->isSuccess());
        $this->assertInstanceOf(TextResult::class, $items[0]->getResult());
        $this->assertSame('The capital of France is Paris.', $items[0]->getResult()->getContent());
    }

    public function testItReadsALastLineWithoutTrailingNewline()
    {
        $httpClient = new MockHttpClient(static fn (string $method, string $url): MockResponse => str_contains($url, '/v1/files/')
            ? new MockResponse([self::SUCCEEDED_LINE."\n\n", substr(self::SUCCEEDED_LINE, 0, 80), substr(self::SUCCEEDED_LINE, 80)])
            : new JsonMockResponse(['status' => 'SUCCESS', 'output_file' => 'b8701b7c']));

        $this->assertCount(2, self::items(new JobClient($httpClient, 'test-api-key')));
    }

    public function testItReportsTheRequestsThatFailedAlongTheOnesThatDidNot()
    {
        $httpClient = new MockHttpClient(static fn (string $method, string $url): MockResponse => match (true) {
            str_contains($url, '/v1/files/b8701b7c/') => new MockResponse(self::SUCCEEDED_LINE."\n"),
            str_contains($url, '/v1/files/a0c49a81/') => new MockResponse(self::FAILED_LINE."\n"),
            default => new JsonMockResponse(['status' => 'SUCCESS', 'output_file' => 'b8701b7c', 'error_file' => 'a0c49a81']),
        });

        $items = self::items(new JobClient($httpClient, 'test-api-key'));

        $this->assertCount(2, $items);
        $this->assertTrue($items[0]->isSuccess());

        $this->assertSame('bad-tool-choice', $items[1]->getId());
        $this->assertSame(BatchItemCase::ERRORED, $items[1]->getCase());
        $this->assertSame('No tools provided for tool choice `any`', $items[1]->getError());
        $this->assertSame('invalid_request_invalid_args', $items[1]->getRaw());
    }

    public function testItReportsAFailedRequestWithoutAReadableBody()
    {
        $httpClient = new MockHttpClient(static fn (string $method, string $url): MockResponse => str_contains($url, '/v1/files/')
            ? new MockResponse('{"custom_id":"first","response":{"status_code":500,"body":"Internal Server Error"},"error":null}'."\n".'{"custom_id":"second","response":null,"error":"The request was never sent."}')
            : new JsonMockResponse(['status' => 'FAILED', 'error_file' => 'a0c49a81']));

        $items = self::items(new JobClient($httpClient, 'test-api-key'));

        $this->assertSame('The request failed with status code "500".', $items[0]->getError());
        $this->assertSame(BatchItemCase::ERRORED, $items[1]->getCase());
        $this->assertSame('The request was never sent.', $items[1]->getError());
    }

    public function testItTurnsAnUnreadableResponseIntoAFailedItemRatherThanFailingTheBatch()
    {
        $httpClient = new MockHttpClient(static fn (string $method, string $url): MockResponse => str_contains($url, '/v1/files/')
            ? new MockResponse('{"custom_id":"first","response":{"status_code":200,"body":{"object":"chat.completion"}},"error":null}'."\n".self::SUCCEEDED_LINE)
            : new JsonMockResponse(['status' => 'SUCCESS', 'output_file' => 'b8701b7c']));

        $items = self::items(new JobClient($httpClient, 'test-api-key'));

        $this->assertSame(BatchItemCase::ERRORED, $items[0]->getCase());
        $this->assertSame('Response does not contain choices.', $items[0]->getError());
        $this->assertTrue($items[1]->isSuccess());
    }

    public function testItReadsTheResultFilesOfABatchThatDidNotSucceed()
    {
        $httpClient = new MockHttpClient(static fn (string $method, string $url): MockResponse => str_contains($url, '/v1/files/')
            ? new MockResponse(self::SUCCEEDED_LINE)
            : new JsonMockResponse(['status' => 'CANCELLED', 'output_file' => 'b8701b7c', 'error_file' => null]));

        $this->assertCount(1, self::items(new JobClient($httpClient, 'test-api-key')));
    }

    public function testItFailsWhenTheBatchHasNoResultsAtAll()
    {
        $jobClient = new JobClient(new MockHttpClient(new JsonMockResponse(['status' => 'CANCELLED', 'output_file' => null, 'error_file' => null, 'errors' => []])), 'test-api-key');

        try {
            $jobClient->getResult(self::handle());
            $this->fail('A batch without result files cannot hand out results.');
        } catch (JobFailedException $exception) {
            $this->assertSame('The Mistral batch "376c235c" has no results to fetch, its status is "CANCELLED".', $exception->getMessage());
            $this->assertSame(JobStateCase::CANCELED, $exception->getStatus()->getCase());
        }
    }

    public function testItRefusesABatchOfAnEndpointItCannotConvert()
    {
        $jobClient = new JobClient(new MockHttpClient(new JsonMockResponse(['status' => 'SUCCESS', 'output_file' => 'b8701b7c'])), 'test-api-key');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The Mistral batch "376c235c" was submitted to "/v1/embeddings", which this bridge cannot convert the results of.');

        $jobClient->getResult(new JobHandle('376c235c', ['kind' => JobClient::KIND, 'endpoint' => '/v1/embeddings']));
    }

    public function testItFailsOnAResultFileThatIsNotJsonLines()
    {
        $httpClient = new MockHttpClient(static fn (string $method, string $url): MockResponse => str_contains($url, '/v1/files/')
            ? new MockResponse('<html>Bad Gateway</html>')
            : new JsonMockResponse(['status' => 'SUCCESS', 'output_file' => 'b8701b7c']));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A line of the Mistral batch result file is not valid JSON');

        self::items(new JobClient($httpClient, 'test-api-key'));
    }

    public function testItReportsWhereTheBatchStandsAndHowFarItHasComeInOneRequest()
    {
        $httpClient = new MockHttpClient([new JsonMockResponse([
            'status' => 'RUNNING',
            'total_requests' => 3,
            'completed_requests' => 3,
            'succeeded_requests' => 2,
            'failed_requests' => 1,
        ])]);

        $progress = (new JobClient($httpClient, 'test-api-key'))->getProgress(self::handle());

        $this->assertSame(JobStateCase::RUNNING, $progress['status']->getCase());
        $this->assertSame(3, $progress['total']);
        $this->assertSame(2, $progress['completed']);
        $this->assertSame(1, $progress['failed']);
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItCancelsABatch()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.mistral.ai/v1/batch/jobs/376c235c/cancel', $url);

            return new JsonMockResponse(['id' => '376c235c', 'status' => 'CANCELLATION_REQUESTED']);
        });

        $status = (new JobClient($httpClient, 'test-api-key'))->cancel(self::handle());

        $this->assertSame(JobStateCase::RUNNING, $status->getCase());
        $this->assertSame('CANCELLATION_REQUESTED', $status->getRaw());
    }

    public function testAForbiddenRequestIsNotReadAsAnUnknownState()
    {
        $httpClient = new MockHttpClient(new MockResponse('{"error": {"message": "Not allowed."}}', ['http_code' => 403]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Not allowed.');

        (new JobClient($httpClient, 'key'))->getStatus(self::handle());
    }

    public function testAForbiddenResultFileIsNotReadAsAnItem()
    {
        $httpClient = new MockHttpClient([
            new MockResponse('{"id": "batch_123", "status": "SUCCESS", "output_file": "file-out"}'),
            new MockResponse('{"error": {"message": "Not allowed."}}', ['http_code' => 403]),
        ]);
        $items = (new JobClient($httpClient, 'key'))->getResult(self::handle())->getContent();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Not allowed.');

        iterator_to_array($items, false);
    }

    /**
     * @param \Closure(): MockResponse $response
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('provideFailures')]
    public function testItOnlyThrowsExceptionsOfThePlatform(\Closure $response, string $exception)
    {
        $httpClient = new MockHttpClient($response, 'https://example.com');

        $this->expectException($exception);

        (new JobClient($httpClient, 'test-key'))->getStatus(new JobHandle('batch-1', ['kind' => 'mistral_batch']));
    }

    /**
     * @return iterable<string, array{\Closure(): MockResponse, class-string<\Throwable>}>
     */
    public static function provideFailures(): iterable
    {
        yield 'invalid request' => [static fn () => throw new HttpClientInvalidArgumentException('Invalid URL.'), InvalidArgumentException::class];
        yield 'connection failed' => [static fn () => new MockResponse('', ['error' => 'Connection refused']), TransportException::class];
        yield 'wrong key' => [static fn () => new MockResponse('{}', ['http_code' => 401]), AuthenticationException::class];
        yield 'rate limit' => [static fn () => new MockResponse('{}', ['http_code' => 429]), RateLimitExceededException::class];
        yield 'server error' => [static fn () => new MockResponse('{}', ['http_code' => 503]), ServerException::class];
        yield 'invalid JSON' => [static fn () => new MockResponse('{', ['response_headers' => ['content-type: application/json']]), RuntimeException::class];
    }

    public function testCancelingThrowsExceptionsOfThePlatform()
    {
        $httpClient = new MockHttpClient([new MockResponse('', ['error' => 'Connection reset by peer'])], 'https://example.com');

        $this->expectException(TransportException::class);

        (new JobClient($httpClient, 'test-key'))->cancel(new JobHandle('batch-1', ['kind' => 'mistral_batch']));
    }

    public function testReadingTheItemsThrowsExceptionsOfThePlatform()
    {
        $httpClient = new MockHttpClient([new MockResponse('{"output_file": "file-1"}'), new MockResponse('', ['error' => 'Connection reset by peer'])], 'https://example.com');

        $this->expectException(TransportException::class);

        iterator_to_array((new JobClient($httpClient, 'test-key'))->getResult(new JobHandle('batch-1', ['kind' => 'mistral_batch']))->getContent());
    }

    public function testLosingTheConnectionBetweenItemsThrowsATransportExceptionOfThePlatform()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse(['status' => 'SUCCESS', 'output_file' => 'b8701b7c']),
            new MockResponse([self::SUCCEEDED_LINE."\n", new HttpClientTransportException('Connection reset by peer')]),
        ]);

        $items = [];

        try {
            foreach ((new JobClient($httpClient, 'test-api-key'))->getResult(self::handle())->getContent() as $item) {
                $items[] = $item;
            }

            $this->fail('Losing the connection should have thrown an exception.');
        } catch (TransportException $exception) {
            $this->assertSame('Connection reset by peer', $exception->getMessage());
        }

        $this->assertCount(1, $items);
        $this->assertSame('capital-fr', $items[0]->getId());
        $this->assertSame(BatchItemCase::SUCCEEDED, $items[0]->getCase());
    }

    private static function handle(): JobHandle
    {
        return new JobHandle('376c235c', ['kind' => JobClient::KIND, 'endpoint' => '/v1/chat/completions'], 'mistral');
    }

    /**
     * @return list<BatchItem>
     */
    private static function items(JobClient $jobClient): array
    {
        return iterator_to_array($jobClient->getResult(self::handle())->getContent(), false);
    }
}
