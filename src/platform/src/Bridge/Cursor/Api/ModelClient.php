<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Api;

use Symfony\AI\Platform\Bridge\Cursor\Cursor;
use Symfony\AI\Platform\Bridge\Cursor\PromptTrait;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Runs each prompt as a Cursor Cloud Agent without repository. Tools of the agent run on Cursor's machines.
 *
 * @author Gumbraise
 */
final class ModelClient implements ModelClientInterface
{
    use HttpErrorHandlingTrait;
    use PromptTrait;

    /**
     * @param HttpClientInterface $httpClient An EventSourceHttpClient, to read the reply
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[\SensitiveParameter]
        private readonly string $apiKey,
        private readonly ?float $timeout = 300,
        private readonly string $baseUrl = 'https://api.cursor.com',
    ) {
    }

    public function supports(Model $model): bool
    {
        return $model instanceof Cursor;
    }

    /**
     * Supported options: "session_id" (the agent to send a follow-up to) and "mode" ("agent" or "plan").
     */
    public function request(Model $model, array|string $payload, array $options = []): RawApiResult
    {
        $body = ['prompt' => ['text' => $this->buildPrompt($payload, $options)]];

        if (isset($options['mode'])) {
            if (!\in_array($options['mode'], ['agent', 'plan'], true)) {
                throw new InvalidArgumentException('The "mode" option of the Cursor API must be "agent" or "plan".');
            }

            $body['mode'] = $options['mode'];
        }

        if (isset($options['session_id'])) {
            $agentId = (string) $options['session_id'];
            $path = \sprintf('/v1/agents/%s/runs', rawurlencode($agentId));
        } else {
            $agentId = null;
            $path = '/v1/agents';

            // "auto" is the choice of the CLI: the API picks its default when no model is given.
            if ('auto' !== $model->getName()) {
                $body['model'] = ['id' => $model->getName()];
            }
        }

        $response = $this->httpClient->request('POST', $this->url($path), ['auth_bearer' => $this->apiKey, 'json' => $body]);
        $this->assertSuccessful($response);

        $data = $response->toArray();
        $agentId ??= $data['agent']['id'] ?? null;
        $runId = $data['run']['id'] ?? null;

        if (!\is_string($agentId) || !\is_string($runId)) {
            throw new RuntimeException('The Cursor API did not return the agent and run identifiers.');
        }

        $agentPath = '/v1/agents/'.rawurlencode($agentId);
        $options = ['auth_bearer' => $this->apiKey];
        if (null !== $this->timeout) {
            $options += ['timeout' => $this->timeout, 'max_duration' => $this->timeout];
        }

        $stream = $this->httpClient->request('GET', $this->url($agentPath.'/runs/'.rawurlencode($runId).'/stream'), $options + ['headers' => ['Accept' => 'text/event-stream']]);

        return new RawApiResult($stream, $agentId, fn (): array => $this->httpClient->request('GET', $this->url($agentPath.'/usage'), [
            'auth_bearer' => $this->apiKey,
            'query' => ['runId' => $runId],
        ])->toArray());
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').$path;
    }
}
