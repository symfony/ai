<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Tests\Api;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Cursor\Factory;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Goes through the factory, which selects the API when only a key is given.
 */
final class ResultConverterTest extends TestCase
{
    private MockHttpClient $client;

    public function testReturnsTheResultOfTheRunWithItsUsage()
    {
        $result = $this->invoke($this->events());

        $this->assertSame('Hello there', $result->asText());
        $this->assertSame('bc-1', $result->getMetadata()->get('session_id'));

        $usage = $result->getMetadata()->get('token_usage');
        $this->assertInstanceOf(TokenUsageInterface::class, $usage);
        $this->assertSame(10, $usage->getPromptTokens());
    }

    public function testStreamsTheDeltas()
    {
        $result = $this->invoke($this->events(), ['stream' => true]);

        $text = [];
        $thinking = '';
        foreach ($result->asStream() as $delta) {
            if ($delta instanceof TextDelta) {
                $text[] = $delta->getText();
            } elseif ($delta instanceof ThinkingDelta) {
                $thinking .= $delta->getThinking();
            }
        }

        $this->assertSame(['Hello', ' there'], $text);
        $this->assertSame('Hmm', $thinking);
        $this->assertSame('bc-1', $result->getMetadata()->get('session_id'));
        $this->assertInstanceOf(TokenUsageInterface::class, $result->getMetadata()->get('token_usage'));
    }

    public function testKeepsOneThinkingBlockAcrossOtherEvents()
    {
        $result = $this->invoke([
            $this->event('thinking', ['text' => 'Hm']),
            $this->event('interaction_update', ['type' => 'thinking-delta', 'text' => 'Hm']),
            $this->event('thinking', ['text' => 'm']),
            $this->event('status', ['runId' => 'run-1', 'status' => 'RUNNING']),
            $this->event('assistant', ['text' => 'Hello']),
            $this->event('result', ['runId' => 'run-1', 'status' => 'FINISHED', 'text' => 'Hello']),
            $this->event('done', []),
        ], ['stream' => true]);

        $blocks = [];
        foreach ($result->asStream() as $delta) {
            if ($delta instanceof ThinkingComplete) {
                $blocks[] = $delta->getThinking();
            }
        }

        $this->assertSame(['Hmm'], $blocks);
    }

    public function testEndsTheStreamWhenTheTurnEndsIfAsked()
    {
        $result = $this->invoke($this->eventsWithTheEndOfTheTurn(), ['stream' => true, 'wait_for_result' => false]);

        $this->assertSame(['Hello', ' there'], $this->text($result));
        $this->assertSame('bc-1', $result->getMetadata()->get('session_id'));
        // The run is not over, so its usage is not final: the request for it is not sent.
        $this->assertFalse($result->getMetadata()->has('token_usage'));
        $this->assertSame(2, $this->client->getRequestsCount());
    }

    public function testWaitsForTheResultByDefault()
    {
        $result = $this->invoke($this->eventsWithTheEndOfTheTurn(), ['stream' => true]);

        $this->assertSame(['Hello', ' there'], $this->text($result));
        $this->assertInstanceOf(TokenUsageInterface::class, $result->getMetadata()->get('token_usage'));
        $this->assertSame(3, $this->client->getRequestsCount());
    }

    public function testWaitsForTheResultWhenTheTurnEndsWithoutText()
    {
        $result = $this->invoke([
            $this->event('interaction_update', ['type' => 'turn-ended']),
            $this->event('result', ['runId' => 'run-1', 'status' => 'FINISHED', 'text' => 'Hello']),
            $this->event('done', []),
        ], ['stream' => true, 'wait_for_result' => false]);

        $this->assertSame(['Hello'], $this->text($result));
        $this->assertInstanceOf(TokenUsageInterface::class, $result->getMetadata()->get('token_usage'));
    }
    public function testKeepsTheAnswerWhenTheUsageIsUnavailable()
    {
        $result = $this->invoke($this->events(), [], new JsonMockResponse([], ['http_code' => 404]));

        $this->assertSame('Hello there', $result->asText());
        $this->assertFalse($result->getMetadata()->has('token_usage'));
    }

    public function testReportsAnAgentError()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('out of credits');

        $this->invoke([$this->event('error', ['code' => 'quota', 'message' => 'out of credits'])])->asText();
    }

    public function testReportsARunThatFailed()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"CANCELLED"');

        $this->invoke([$this->event('result', ['runId' => 'run-1', 'status' => 'CANCELLED'])])->asText();
    }

    public function testRefusesAStreamWithoutResult()
    {
        $this->expectException(IncompleteStreamException::class);

        iterator_to_array($this->invoke([$this->event('assistant', ['text' => 'Hel']), $this->event('done', [])], ['stream' => true])->asStream());
    }

    /**
     * @param list<string>         $events
     * @param array<string, mixed> $options
     */
    private function invoke(array $events, array $options = [], ?JsonMockResponse $usage = null): DeferredResult
    {
        $this->client = new MockHttpClient([
            new JsonMockResponse(['agent' => ['id' => 'bc-1'], 'run' => ['id' => 'run-1']], ['http_code' => 201]),
            new MockResponse($events, ['response_headers' => ['content-type' => 'text/event-stream']]),
            $usage ?? new JsonMockResponse(['runs' => [['id' => 'run-1', 'usage' => ['inputTokens' => 10, 'outputTokens' => 2]]]]),
        ]);

        return Factory::createPlatform('key', httpClient: $this->client)->invoke('auto', 'Hi', $options);
    }

    /**
     * @return list<string>
     */
    private function text(DeferredResult $result): array
    {
        $text = [];
        foreach ($result->asStream() as $delta) {
            if ($delta instanceof TextDelta) {
                $text[] = $delta->getText();
            }
        }

        return $text;
    }

    /**
     * The agent ends its turn as soon as its text is sent, and the run finishes a few seconds later.
     *
     * @return list<string>
     */
    private function eventsWithTheEndOfTheTurn(): array
    {
        return [
            $this->event('assistant', ['text' => 'Hello']),
            $this->event('assistant', ['text' => ' there']),
            $this->event('interaction_update', ['type' => 'turn-ended']),
            $this->event('status', ['runId' => 'run-1', 'status' => 'FINISHED']),
            $this->event('result', ['runId' => 'run-1', 'status' => 'FINISHED', 'text' => 'Hello there']),
            $this->event('done', []),
        ];
    }

    /**
     * @return list<string>
     */
    private function events(): array
    {
        return [
            $this->event('status', ['runId' => 'run-1', 'status' => 'RUNNING']),
            $this->event('thinking', ['text' => 'Hmm']),
            $this->event('heartbeat', []),
            $this->event('assistant', ['text' => 'Hello']),
            $this->event('assistant', ['text' => ' there']),
            $this->event('result', ['runId' => 'run-1', 'status' => 'FINISHED', 'text' => 'Hello there']),
            $this->event('done', []),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function event(string $name, array $data): string
    {
        return "id: 1-0\nevent: ".$name."\ndata: ".json_encode((object) $data, \JSON_THROW_ON_ERROR)."\n\n";
    }
}
