<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\MiniMax;

use Symfony\AI\Platform\Exception\JobFailedException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Job\JobClientInterface;
use Symfony\AI\Platform\Job\JobHandle;
use Symfony\AI\Platform\Job\JobStateCase;
use Symfony\AI\Platform\Job\JobStatus;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\HttpExceptionConverter;
use Symfony\AI\Platform\Result\HttpStatusErrorHandlingTrait;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Resolves the asynchronous tasks MiniMax hands out for video generation and async speech synthesis.
 *
 * MiniMax answers such a request with a `task_id`, exposes the task under an endpoint-specific query
 * path, and delivers the payload as a file that has to be looked up and downloaded separately. Both
 * the query path and the expected MIME type are carried in the {@see JobHandle}, put there by
 * {@see MiniMaxResultConverter} which knows the endpoint the task came from.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class MiniMaxJobClient implements JobClientInterface
{
    use HttpStatusErrorHandlingTrait {
        extractErrorMessage as private extractSharedErrorMessage;
    }

    /**
     * The states MiniMax reports, lowercased. Anything else is left as
     * {@see JobStateCase::UNKNOWN} so a new provider state does not abort a running job.
     */
    private const STATES = [
        'queueing' => JobStateCase::QUEUED,
        'preparing' => JobStateCase::QUEUED,
        'processing' => JobStateCase::RUNNING,
        'success' => JobStateCase::SUCCEEDED,
        'fail' => JobStateCase::FAILED,
        'failed' => JobStateCase::FAILED,
        'expired' => JobStateCase::EXPIRED,
    ];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $endpoint = 'https://api.minimax.io/v1',
    ) {
    }

    public function supports(JobHandle $handle): bool
    {
        return \is_string($handle->get('query_path'));
    }

    public function getStatus(JobHandle $handle): JobStatus
    {
        return $this->toStatus($this->query($handle));
    }

    public function getResult(JobHandle $handle): ResultInterface
    {
        $data = $this->query($handle);
        $status = $this->toStatus($data);

        if (!$status->is(JobStateCase::SUCCEEDED)) {
            throw new JobFailedException($status, \sprintf('The MiniMax task "%s" is not ready to be fetched, its status is "%s".', $handle->getId(), $status->getRaw()));
        }

        // The file identifier can already be known from the submit response; the query response wins
        // when it carries one, since it is the more recent of the two.
        $fileId = $data['file_id'] ?? $handle->get('file_id');

        if (null === $fileId) {
            throw new RuntimeException(\sprintf('The MiniMax task "%s" did not return a file identifier.', $handle->getId()));
        }

        $payload = $this->download($fileId);

        if (\is_string($member = $handle->get('archive_member'))) {
            $payload = TarArchive::findByExtension($payload, $member)
                ?? throw new RuntimeException(\sprintf('The archive downloaded for the MiniMax task "%s" contains no "%s" file.', $handle->getId(), $member));
        }

        $mimeType = $handle->get('mime_type');

        return new BinaryResult($payload, \is_string($mimeType) ? $mimeType : null);
    }

    /**
     * `status_msg` is a failure message only when `status_code` is not 0 - a healthy one says "success".
     *
     * @param array<string, mixed> $data
     */
    private function toStatus(array $data): JobStatus
    {
        $raw = (string) ($data['status'] ?? '');
        $case = self::STATES[strtolower($raw)] ?? JobStateCase::UNKNOWN;

        $statusCode = $data['base_resp']['status_code'] ?? 0;

        if (0 === $statusCode) {
            return new JobStatus($case, $raw);
        }

        $message = $data['base_resp']['status_msg'] ?? null;

        // No state at all next to an error code is a task MiniMax will not talk about.
        if ('' === $raw) {
            $case = JobStateCase::FAILED;
            $raw = 'status code '.(\is_scalar($statusCode) ? (string) $statusCode : 'unknown');
        }

        return new JobStatus($case, $raw, \is_string($message) && '' !== $message ? $message : null);
    }

    /**
     * @return array<string, mixed>
     */
    private function query(JobHandle $handle): array
    {
        $queryPath = $handle->get('query_path');

        if (!\is_string($queryPath)) {
            throw new RuntimeException(\sprintf('The job handle "%s" does not carry a MiniMax query path.', $handle->getId()));
        }

        try {
            $response = $this->httpClient->request('GET', \sprintf('%s/%s?task_id=%s', $this->endpoint, $queryPath, urlencode($handle->getId())), [
                'auth_bearer' => $this->apiKey,
            ]);

            $this->throwOnError($response);

            return $response->toArray(false);
        } catch (HttpClientExceptionInterface $e) {
            throw (new HttpExceptionConverter())->convert($e);
        }
    }

    private function download(mixed $fileId): string
    {
        try {
            $response = $this->httpClient->request('GET', \sprintf('%s/files/retrieve?file_id=%s', $this->endpoint, urlencode((string) $fileId)), [
                'auth_bearer' => $this->apiKey,
            ]);

            $this->throwOnError($response);

            $file = $response->toArray(false);

            $downloadUrl = $file['file']['download_url'] ?? throw new RuntimeException('The MiniMax file does not contain a download URL.');

            $download = $this->httpClient->request('GET', $downloadUrl);

            $this->throwOnError($download);

            return $download->getContent();
        } catch (HttpClientExceptionInterface $e) {
            throw (new HttpExceptionConverter())->convert($e);
        }
    }

    private function throwOnError(ResponseInterface $response): void
    {
        $this->throwOnHttpError($response);

        // e.g. a 403 would otherwise read as an unknown state and be polled until the budget runs out
        if (400 <= $response->getStatusCode()) {
            throw new RuntimeException($this->buildHttpErrorMessage($response));
        }
    }

    /**
     * Overrides the shared lookup: MiniMax puts its message into `base_resp.status_msg`.
     */
    private function extractErrorMessage(ResponseInterface $response): ?string
    {
        try {
            $message = $response->toArray(false)['base_resp']['status_msg'] ?? null;
        } catch (DecodingExceptionInterface) {
            return null;
        }

        return \is_string($message) && '' !== $message ? $message : $this->extractSharedErrorMessage($response);
    }
}
