<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Mistral\Batch;

use Symfony\AI\Platform\Bridge\Mistral\Llm\ModelClient;
use Symfony\AI\Platform\Bridge\Mistral\Llm\ResultConverter;
use Symfony\AI\Platform\Exception\ExceptionInterface;
use Symfony\AI\Platform\Exception\JobFailedException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Job\JobClientInterface;
use Symfony\AI\Platform\Job\JobHandle;
use Symfony\AI\Platform\Job\JobStateCase;
use Symfony\AI\Platform\Job\JobStatus;
use Symfony\AI\Platform\Result\BatchItem;
use Symfony\AI\Platform\Result\BatchResult;
use Symfony\AI\Platform\Result\HttpExceptionConverter;
use Symfony\AI\Platform\Result\HttpStatusErrorHandlingTrait;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Resolves the batches this bridge hands out, needing neither a platform nor a provider.
 *
 * The results arrive as a file of one chat completion per line, converted by the bridge's own converter.
 *
 * @author Anthony Hacart <anthony.hacart@gmail.com>
 */
final class JobClient implements JobClientInterface
{
    use HttpStatusErrorHandlingTrait;

    /**
     * Stated on every handle this bridge hands out, so a client does not pick up the batch of
     * another provider.
     */
    public const KIND = 'mistral_batch';

    /**
     * The timeout Mistral gives a batch that states none of its own.
     */
    public const DEFAULT_MAX_DURATION = 86400;

    /**
     * A batch usually finishes within minutes, so asking about it twice a minute is often enough.
     */
    public const DEFAULT_POLL_INTERVAL = 30.0;

    /**
     * `CANCELLATION_REQUESTED` is not terminal: the batch is still finishing what it started.
     */
    private const STATES = [
        'QUEUED' => JobStateCase::QUEUED,
        'RUNNING' => JobStateCase::RUNNING,
        'CANCELLATION_REQUESTED' => JobStateCase::RUNNING,
        'SUCCESS' => JobStateCase::SUCCEEDED,
        'FAILED' => JobStateCase::FAILED,
        'TIMEOUT_EXCEEDED' => JobStateCase::EXPIRED,
        'CANCELLED' => JobStateCase::CANCELED,
    ];

    private readonly string $baseUrl;

    /**
     * @param string $baseUrl Base URL of a Mistral-compatible endpoint, with or without a trailing slash
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[\SensitiveParameter] private readonly string $apiKey,
        string $baseUrl = 'https://api.mistral.ai',
        private readonly ResultConverter $itemConverter = new ResultConverter(),
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function supports(JobHandle $handle): bool
    {
        return self::KIND === $handle->get('kind');
    }

    public function getStatus(JobHandle $handle): JobStatus
    {
        return self::toStatus($this->fetch($handle));
    }

    /**
     * The items of the batch, read from whichever result files Mistral wrote for it.
     */
    public function getResult(JobHandle $handle): BatchResult
    {
        $data = $this->fetch($handle);

        $outputFileId = $data['output_file'] ?? null;
        $errorFileId = $data['error_file'] ?? null;

        if (!\is_string($outputFileId) && !\is_string($errorFileId)) {
            $status = self::toStatus($data);

            throw new JobFailedException($status, \sprintf('The Mistral batch "%s" has no results to fetch, its status is "%s".%s', $handle->getId(), $status->getRaw(), null !== $status->getError() ? ' '.$status->getError() : ''));
        }

        $endpoint = $handle->get('endpoint', ModelClient::PATH);

        if (ModelClient::PATH !== $endpoint) {
            throw new RuntimeException(\sprintf('The Mistral batch "%s" was submitted to "%s", which this bridge cannot convert the results of.', $handle->getId(), \is_string($endpoint) ? $endpoint : get_debug_type($endpoint)));
        }

        return new BatchResult($this->readItems($outputFileId, $errorFileId));
    }

    /**
     * Asks Mistral to stop the batch.
     */
    public function cancel(JobHandle $handle): JobStatus
    {
        try {
            $response = $this->httpClient->request('POST', \sprintf('%s/v1/batch/jobs/%s/cancel', $this->baseUrl, urlencode($handle->getId())), [
                'auth_bearer' => $this->apiKey,
            ]);

            $this->throwOnError($response);

            return self::toStatus($response->toArray(false));
        } catch (HttpClientExceptionInterface $e) {
            throw (new HttpExceptionConverter())->convert($e);
        }
    }

    /**
     * Where the batch stands and how far Mistral has come, in requests - both from one request, since
     * the two are polled together.
     *
     * @return array{status: JobStatus, total: int, completed: int, failed: int}
     */
    public function getProgress(JobHandle $handle): array
    {
        $data = $this->fetch($handle);

        return [
            'status' => self::toStatus($data),
            'total' => (int) ($data['total_requests'] ?? 0),
            'completed' => (int) ($data['succeeded_requests'] ?? 0),
            'failed' => (int) ($data['failed_requests'] ?? 0),
        ];
    }

    /**
     * @return \Generator<BatchItem>
     */
    private function readItems(?string $outputFileId, ?string $errorFileId): \Generator
    {
        foreach ([$outputFileId, $errorFileId] as $fileId) {
            if (!\is_string($fileId)) {
                continue;
            }

            foreach ($this->readLines($fileId) as $line) {
                yield $this->toItem($line);
            }
        }
    }

    /**
     * @param array<string, mixed> $line
     */
    private function toItem(array $line): BatchItem
    {
        $customId = (string) ($line['custom_id'] ?? '');

        if (null !== ($error = $line['error'] ?? null)) {
            $error = \is_array($error) ? $error : ['message' => (string) $error];

            return BatchItem::errored($customId, (string) ($error['message'] ?? 'unknown error'));
        }

        $response = \is_array($line['response'] ?? null) ? $line['response'] : [];
        $statusCode = $response['status_code'] ?? null;
        $body = $response['body'] ?? [];

        // The body of a failed request is the error as a JSON string, where a successful one is an object.
        if (\is_string($body)) {
            $body = json_decode($body, true);
        }

        if (!\is_array($body)) {
            $body = [];
        }

        if (!\is_int($statusCode) || $statusCode >= 400) {
            $type = $body['type'] ?? null;

            return BatchItem::errored(
                $customId,
                \is_string($body['message'] ?? null) ? $body['message'] : \sprintf('The request failed with status code "%s".', $statusCode ?? 'unknown'),
                \is_string($type) ? $type : null,
            );
        }

        try {
            return BatchItem::succeeded($customId, $this->itemConverter->convertData($body));
        } catch (ExceptionInterface $exception) {
            // One unreadable response is that request's problem, not the batch's.
            return BatchItem::errored($customId, $exception->getMessage());
        }
    }

    /**
     * @return \Generator<array<string, mixed>>
     */
    private function readLines(string $fileId): \Generator
    {
        try {
            $response = $this->httpClient->request('GET', \sprintf('%s/v1/files/%s/content', $this->baseUrl, urlencode($fileId)), [
                'auth_bearer' => $this->apiKey,
            ]);

            $this->throwOnError($response);

            $buffer = '';

            foreach ($this->httpClient->stream($response) as $chunk) {
                $buffer .= $chunk->getContent();

                while (false !== $end = strpos($buffer, "\n")) {
                    $line = substr($buffer, 0, $end);
                    $buffer = substr($buffer, $end + 1);

                    if (null !== $decoded = self::decodeLine($line)) {
                        yield $decoded;
                    }
                }
            }

            if (null !== $decoded = self::decodeLine($buffer)) {
                yield $decoded;
            }
        } catch (HttpClientExceptionInterface $e) {
            throw (new HttpExceptionConverter())->convert($e);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decodeLine(string $line): ?array
    {
        if ('' === trim($line)) {
            return null;
        }

        try {
            $decoded = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException(\sprintf('A line of the Mistral batch result file is not valid JSON: "%s"', $exception->getMessage()), previous: $exception);
        }

        if (!\is_array($decoded)) {
            throw new RuntimeException(\sprintf('A line of the Mistral batch result file does not decode to an object, "%s" given.', get_debug_type($decoded)));
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(JobHandle $handle): array
    {
        try {
            $response = $this->httpClient->request('GET', \sprintf('%s/v1/batch/jobs/%s', $this->baseUrl, urlencode($handle->getId())), [
                'auth_bearer' => $this->apiKey,
            ]);

            $this->throwOnError($response);

            return $response->toArray(false);
        } catch (HttpClientExceptionInterface $e) {
            throw (new HttpExceptionConverter())->convert($e);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function toStatus(array $data): JobStatus
    {
        $raw = (string) ($data['status'] ?? '');
        $case = self::STATES[$raw] ?? JobStateCase::UNKNOWN;
        // A batch that succeeded lists what went wrong with single requests, which is theirs to report.
        $error = JobStateCase::SUCCEEDED === $case ? null : ($data['errors'][0]['message'] ?? null);

        return new JobStatus($case, $raw, \is_string($error) && '' !== $error ? $error : null);
    }

    private function throwOnError(ResponseInterface $response): void
    {
        $this->throwOnHttpError($response);

        // e.g. a 403 would otherwise read as an unknown state and be polled until the budget runs out
        if (400 <= $response->getStatusCode()) {
            throw new RuntimeException($this->buildHttpErrorMessage($response));
        }
    }
}
