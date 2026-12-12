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

use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\Component\HttpClient\Chunk\ServerSentEvent;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The event stream of one run of a Cloud Agent.
 *
 * @author Gumbraise
 */
final class RawApiResult implements RawResultInterface
{
    use HttpErrorHandlingTrait;

    private const ENDED_BADLY = ['ERROR', 'CANCELLED', 'EXPIRED'];

    /** @var array<string, mixed>|null */
    private ?array $data = null;

    /** @var array<string, int>|null */
    private ?array $usage = null;

    /**
     * @param \Closure(): array<string, mixed> $fetchUsage
     */
    public function __construct(
        private readonly ResponseInterface $response,
        private readonly string $agentId,
        private readonly \Closure $fetchUsage,
    ) {
    }

    /**
     * Waits for the end of the run.
     */
    public function getData(): array
    {
        if (null !== $this->data) {
            return $this->data;
        }

        $text = '';
        foreach ($this->getDataStream() as $event) {
            if ('assistant' === $event['type']) {
                $text .= $event['text'] ?? '';
            } elseif ('result' === $event['type']) {
                return $this->data = ['result' => $event['text'] ?? $text, 'session_id' => $this->agentId];
            }
        }

        throw new RuntimeException('The Cursor API stream ended before the result of the run.');
    }

    /**
     * Yields the events, each with its name under "type", and stops at "done".
     * The "type" of an "interaction_update" is under "update".
     */
    public function getDataStream(): \Generator
    {
        $this->assertSuccessful($this->response);

        foreach ((new EventSourceHttpClient())->stream($this->response) as $chunk) {
            if (!$chunk instanceof ServerSentEvent) {
                continue;
            }

            $type = $chunk->getType();
            if ('done' === $type) {
                return;
            }

            $data = json_decode($chunk->getData(), true);
            $data = \is_array($data) ? $data : [];

            if ('error' === $type) {
                throw new RuntimeException(\sprintf('Cursor agent error "%s": "%s"', $data['code'] ?? 'unknown', $data['message'] ?? 'no message'));
            }

            if (\in_array($data['status'] ?? null, self::ENDED_BADLY, true)) {
                throw new RuntimeException(\sprintf('The Cursor agent run ended with status "%s".', $data['status']));
            }

            // An update of the interaction has its own "type", such as "turn-ended", which must not hide the name of the event.
            if ('interaction_update' === $type && isset($data['type'])) {
                $data['update'] = $data['type'];
                unset($data['type']);
            }

            yield ['type' => $type] + $data;
        }
    }

    public function getObject(): ResponseInterface
    {
        return $this->response;
    }

    public function getSessionId(): string
    {
        return $this->agentId;
    }

    /**
     * Token counts of the run. Empty when unavailable: this must not fail an answer already received.
     *
     * @return array<string, int>
     */
    public function getUsage(): array
    {
        if (null === $this->usage) {
            try {
                $this->usage = ($this->fetchUsage)()['runs'][0]['usage'] ?? [];
            } catch (HttpClientExceptionInterface) {
                $this->usage = [];
            }
        }

        return $this->usage;
    }
}
