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

use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\JsonBodyEncodingTrait;
use Symfony\AI\Platform\Result\HttpStatusErrorHandlingTrait;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Hands a set of requests to the Mistral batch endpoint, which takes them as an uploaded JSONL file.
 *
 * @author Anthony Hacart <anthony.hacart@gmail.com>
 *
 * @internal
 */
final class BatchClient
{
    use HttpStatusErrorHandlingTrait;
    use JsonBodyEncodingTrait;

    /**
     * @param string $path the endpoint the batched requests are for
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $baseUrl,
        private readonly string $path,
    ) {
    }

    /**
     * @param string                                  $model       the model every request of the batch runs on, whatever its own body says
     * @param array<string|int, array<string, mixed>> $requests    the request bodies, keyed by the
     *                                                             identifier to report them back under
     * @param array<string, mixed>                    $httpOptions the HTTP client options of the requests starting the batch
     */
    public function submit(string $model, array $requests, array $httpOptions = []): RawHttpResult
    {
        if ([] === $requests) {
            throw new InvalidArgumentException('A batch needs at least one request.');
        }

        $fileId = $this->upload($requests, $httpOptions);

        $response = $this->httpClient->request('POST', $this->baseUrl.'/v1/batch/jobs', [
            'auth_bearer' => $this->apiKey,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => $this->encodeJsonBody([
                'input_files' => [$fileId],
                'endpoint' => $this->path,
                'model' => $model,
            ]),
        ] + $httpOptions);

        try {
            // A rejected batch will never read its input file, so it is deleted here rather than
            // left behind; reporting the rejection stays with the result converter.
            if (400 <= $response->getStatusCode()) {
                $this->delete($fileId);
            }
        } catch (TransportExceptionInterface) {
            // Whether the batch was created is unknown, so its input file has to stay.
        }

        return new RawHttpResult($response);
    }

    private function delete(string $fileId): void
    {
        try {
            $this->httpClient->request('DELETE', \sprintf('%s/v1/files/%s', $this->baseUrl, urlencode($fileId)), [
                'auth_bearer' => $this->apiKey,
            ])->getStatusCode();
        } catch (ExceptionInterface) {
            // Best effort: a leftover input file costs nothing but a slot in the workspace.
        }
    }

    /**
     * @param array<string|int, array<string, mixed>> $requests
     * @param array<string, mixed>                    $httpOptions
     */
    private function upload(array $requests, array $httpOptions): string
    {
        $file = fopen('php://temp', 'r+');

        if (false === $file) {
            throw new RuntimeException('Unable to open a temporary stream for the batch file.');
        }

        stream_context_set_option($file, 'http', 'filename', 'batch.jsonl');
        stream_context_set_option($file, 'http', 'content_type', 'application/jsonl');

        foreach ($requests as $customId => $body) {
            fwrite($file, $this->encodeJsonBody(['custom_id' => (string) $customId, 'body' => $body])."\n");
        }

        rewind($file);

        $response = $this->httpClient->request('POST', $this->baseUrl.'/v1/files', [
            'auth_bearer' => $this->apiKey,
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'body' => ['purpose' => 'batch', 'file' => $file],
        ] + $httpOptions);

        $this->throwOnRejectedRequest($response, array_keys($requests));
        $this->throwOnHttpError($response);

        $fileId = $response->toArray(false)['id'] ?? null;

        if (!\is_string($fileId) || '' === $fileId) {
            throw new RuntimeException('The upload of the batch file did not return a file identifier.');
        }

        return $fileId;
    }

    /**
     * Mistral validates every request when the file is uploaded and names the offending line, which
     * is translated back into the identifier the caller knows it under.
     *
     * @param list<string|int> $customIds
     */
    private function throwOnRejectedRequest(ResponseInterface $response, array $customIds): void
    {
        if (422 !== $response->getStatusCode()) {
            return;
        }

        $error = $response->toArray(false)['errors'][0] ?? null;

        if (!\is_array($error) || !\is_string($error['message'] ?? null) || !\is_int($error['line_number'] ?? null)) {
            return;
        }

        $customId = $customIds[$error['line_number'] - 1] ?? null;

        if (null === $customId) {
            return;
        }

        throw new BadRequestException(\sprintf('Mistral rejected the request "%s" of the batch: "%s"', $customId, $error['message']));
    }
}
