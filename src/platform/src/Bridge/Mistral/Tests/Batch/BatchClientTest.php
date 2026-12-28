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

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Mistral\Batch\BatchClient;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Anthony Hacart <anthony.hacart@gmail.com>
 */
final class BatchClientTest extends TestCase
{
    public function testItUploadsTheRequestsAsJsonLinesAndCreatesTheBatch()
    {
        $recorded = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$recorded): MockResponse {
            $recorded[] = [$method, $url, self::body($options)];

            return str_contains($url, '/v1/files')
                ? new MockResponse('{"id": "2708037b-5cbf-4cfd-9c80-bbb35b93d7e7"}')
                : new MockResponse('{"id": "2ef2b184-f653-4ae0-af4d-54d2cf57d0c3", "status": "QUEUED"}');
        });

        $result = (new BatchClient($httpClient, 'test-api-key', 'https://api.mistral.ai', '/v1/chat/completions'))->submit('mistral-small-latest', [
            'first' => ['messages' => [['role' => 'user', 'content' => 'What is the capital of France?']]],
            'second' => ['messages' => [['role' => 'user', 'content' => 'What is the capital of Germany?']]],
        ]);

        $this->assertSame(['id' => '2ef2b184-f653-4ae0-af4d-54d2cf57d0c3', 'status' => 'QUEUED'], $result->getData());
        $this->assertCount(2, $recorded);

        [$method, $url, $body] = $recorded[0];

        $this->assertSame('POST', $method);
        $this->assertSame('https://api.mistral.ai/v1/files', $url);
        $this->assertStringContainsString('name="purpose"', $body);
        $this->assertStringContainsString('batch', $body);
        $this->assertStringContainsString('filename="batch.jsonl"', $body);
        $this->assertStringContainsString('Content-Type: application/jsonl', $body);
        $this->assertStringContainsString('{"custom_id":"first","body":{"messages":[{"role":"user","content":"What is the capital of France?"}]}}', $body);
        $this->assertStringContainsString('{"custom_id":"second","body":{"messages":[{"role":"user","content":"What is the capital of Germany?"}]}}', $body);

        [$method, $url, $body] = $recorded[1];

        $this->assertSame('POST', $method);
        $this->assertSame('https://api.mistral.ai/v1/batch/jobs', $url);
        $this->assertSame('{"input_files":["2708037b-5cbf-4cfd-9c80-bbb35b93d7e7"],"endpoint":"\/v1\/chat\/completions","model":"mistral-small-latest"}', $body);
    }

    public function testItNamesTheRequestMistralRejectsOnUpload()
    {
        $httpClient = new MockHttpClient(new MockResponse(
            '{"detail": "Invalid file format.", "description": "Found 1 error in this file.", "errors": [{"message": "Conversation cannot contain only assistant messages", "line_number": 2}]}',
            ['http_code' => 422],
        ));

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Mistral rejected the request "second" of the batch: "Conversation cannot contain only assistant messages"');

        (new BatchClient($httpClient, 'test-api-key', 'https://api.mistral.ai', '/v1/chat/completions'))->submit('mistral-small-latest', [
            'first' => ['messages' => [['role' => 'user', 'content' => 'Hello']]],
            'second' => ['messages' => [['role' => 'assistant', 'content' => 'Hello']]],
        ]);
    }

    public function testItReportsAnUploadMistralRejectsWithoutNamingALine()
    {
        $httpClient = new MockHttpClient(new MockResponse('{"detail": "Invalid file format."}', ['http_code' => 422]));

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Invalid file format.');

        (new BatchClient($httpClient, 'test-api-key', 'https://api.mistral.ai', '/v1/chat/completions'))->submit('mistral-small-latest', [
            'first' => ['messages' => []],
        ]);
    }

    public function testItDeletesTheInputFileOfABatchMistralRejects()
    {
        $recorded = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$recorded): MockResponse {
            $recorded[] = $method.' '.$url;

            return str_contains($url, '/v1/files') && 'POST' === $method
                ? new MockResponse('{"id": "file-abc"}')
                : new MockResponse('{"detail": [{"msg": "Value error, Model must be provided"}]}', ['http_code' => 422]);
        });

        $result = (new BatchClient($httpClient, 'test-api-key', 'https://api.mistral.ai', '/v1/chat/completions'))->submit('', [
            'first' => ['messages' => []],
        ]);

        $this->assertSame([
            'POST https://api.mistral.ai/v1/files',
            'POST https://api.mistral.ai/v1/batch/jobs',
            'DELETE https://api.mistral.ai/v1/files/file-abc',
        ], $recorded);

        // Reporting the rejection is still the result converter's job.
        $this->assertSame(422, $result->getObject()->getStatusCode());
    }

    public function testItKeepsTheInputFileOfABatchMistralAccepts()
    {
        $recorded = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$recorded): MockResponse {
            $recorded[] = $method.' '.$url;

            return new MockResponse('{"id": "abc"}');
        });

        (new BatchClient($httpClient, 'test-api-key', 'https://api.mistral.ai', '/v1/chat/completions'))->submit('mistral-small-latest', [
            'first' => ['messages' => []],
        ]);

        $this->assertSame(['POST https://api.mistral.ai/v1/files', 'POST https://api.mistral.ai/v1/batch/jobs'], $recorded);
    }

    public function testAFailingDeleteDoesNotFailTheSubmission()
    {
        $httpClient = new MockHttpClient(static fn (string $method, string $url): MockResponse => match (true) {
            'DELETE' === $method => new MockResponse('', ['http_code' => 500]),
            str_contains($url, '/v1/files') => new MockResponse('{"id": "file-abc"}'),
            default => new MockResponse('{"detail": "File file-abc not found"}', ['http_code' => 404]),
        });

        $result = (new BatchClient($httpClient, 'test-api-key', 'https://api.mistral.ai', '/v1/chat/completions'))->submit('mistral-small-latest', [
            'first' => ['messages' => []],
        ]);

        $this->assertSame(404, $result->getObject()->getStatusCode());
    }

    public function testItRejectsAnEmptyBatch()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A batch needs at least one request.');

        (new BatchClient(new MockHttpClient(), 'test-api-key', 'https://api.mistral.ai', '/v1/chat/completions'))->submit('mistral-small-latest', []);
    }

    public function testItFailsWhenTheUploadReturnsNoFileIdentifier()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The upload of the batch file did not return a file identifier.');

        (new BatchClient(new MockHttpClient(new MockResponse('{}')), 'test-api-key', 'https://api.mistral.ai', '/v1/chat/completions'))->submit('mistral-small-latest', [
            'first' => ['messages' => []],
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function body(array $options): string
    {
        $body = $options['body'] ?? '';

        if (!\is_callable($body)) {
            return (string) $body;
        }

        $collected = '';

        while ('' !== $chunk = $body(8192)) {
            $collected .= $chunk;
        }

        return $collected;
    }
}
