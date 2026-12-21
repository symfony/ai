<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent;

use Symfony\AI\Agent\Exception\LogicException;
use Symfony\AI\Agent\Exception\OutOfBoundsException;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as ResultUpdate;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;

/**
 * A test-friendly agent implementation that doesn't make actual AI calls.
 *
 * This agent provides predictable responses without making external API calls,
 * making it ideal for unit tests and development environments.
 *
 * It tracks all calls made and provides assertion methods for verification.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class MockAgent implements AgentInterface
{
    /**
     * @var array<string, string|MockResponse|\Closure>
     */
    private array $responses = [];

    private int $callCount = 0;

    /**
     * @var array<array{messages: MessageBag, options: array<string, mixed>, input: string, response: string}>
     */
    private array $calls = [];

    /**
     * @param array<string, string|MockResponse|StreamResult|\Closure> $responses Predefined responses for specific inputs
     * @param string[]                                                 $examples  example prompts showing what the agent can handle
     */
    public function __construct(
        array $responses = [],
        private string $name = 'mock',
        private ?string $description = null,
        private array $examples = [],
    ) {
        $this->responses = $responses;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
    {
        $messages = InputNormalizer::toMessageBag($input);
        $content = $this->extractText($messages);

        if (!isset($this->responses[$content])) {
            throw new RuntimeException(\sprintf('No response configured for input "%s".', $content));
        }

        $response = $this->responses[$content];

        // Handle callable responses (similar to MockHttpClient)
        if (\is_callable($response)) {
            $response = $response($messages, $options, $content);
        }

        $result = match (true) {
            $response instanceof MockResponse => $response->toResult(),
            \is_string($response) => MockResponse::create($response)->toResult(),
            $response instanceof StreamResult => $response,
            default => throw new RuntimeException(\sprintf('Invalid response type for input "%s".', $content)),
        };

        $responseText = $response instanceof MockResponse
            ? $response->getContent()
            : $response;

        // Track the call
        ++$this->callCount;
        $this->calls[] = [
            'messages' => $messages,
            'options' => $options,
            'input' => $content,
            'response' => $responseText,
        ];

        if ($result instanceof StreamResult) {
            // mirror a streamed agent call: every delta is reported as an update, the answer is assembled from the text deltas
            return new Execution(static function () use ($result, $messages): \Generator {
                $text = '';
                foreach ($result->getContent() as $delta) {
                    if ($delta instanceof TextDelta) {
                        $text .= $delta->getText();
                    }

                    yield new Progress(Progress::STAGE_DELTA, 'Received a streamed delta.', $delta);
                }

                $final = new TextResult($text);
                $final->getMetadata()->merge($result->getMetadata());

                yield new ResultUpdate($final, static fn (): MessageBag => $messages->with(self::toAssistantMessage($final)));
            }, true);
        }

        return new Execution(static function () use ($result, $messages): \Generator {
            yield new ResultUpdate($result, static fn (): MessageBag => $messages->with(self::toAssistantMessage($result)));
        });
    }

    /**
     * Add a response for a specific input.
     */
    public function addResponse(string $input, string|MockResponse|\Closure $response): self
    {
        $this->responses[$input] = $response;

        return $this;
    }

    /**
     * Clear all configured responses.
     */
    public function clearResponses(): self
    {
        $this->responses = [];

        return $this;
    }

    /**
     * Get all configured responses.
     *
     * @return array<string, string|MockResponse|\Closure>
     */
    public function getResponses(): array
    {
        return $this->responses;
    }

    /**
     * Get the number of times call() was invoked.
     */
    public function getCallCount(): int
    {
        return $this->callCount;
    }

    /**
     * Get all recorded calls.
     *
     * @return array<array{messages: MessageBag, options: array<string, mixed>, input: string, response: string}>
     */
    public function getCalls(): array
    {
        return $this->calls;
    }

    /**
     * Get a specific call by index.
     *
     * @return array{messages: MessageBag, options: array<string, mixed>, input: string, response: string}
     *
     * @throws \OutOfBoundsException If the call index doesn't exist
     */
    public function getCall(int $index): array
    {
        if (!isset($this->calls[$index])) {
            throw new OutOfBoundsException(\sprintf('Call at index %d does not exist. Only %d calls have been made.', $index, \count($this->calls)));
        }

        return $this->calls[$index];
    }

    /**
     * Get the last call made (most recent).
     *
     * @return array{messages: MessageBag, options: array<string, mixed>, input: string, response: string}
     *
     * @throws \LogicException If no calls have been made
     */
    public function getLastCall(): array
    {
        if (0 === \count($this->calls)) {
            throw new LogicException('No calls have been made yet.');
        }

        return $this->calls[\count($this->calls) - 1];
    }

    /**
     * Assert that the agent was called exactly once.
     *
     * @throws \AssertionError If the call count is not exactly 1
     */
    public function assertCallCount(int $expectedCount): void
    {
        if ($this->callCount !== $expectedCount) {
            throw new \AssertionError(\sprintf('Expected %d calls, but %d calls were made.', $expectedCount, $this->callCount));
        }
    }

    /**
     * Assert that the agent was called at least once.
     *
     * @throws \AssertionError If no calls were made
     */
    public function assertCalled(): void
    {
        if (0 === $this->callCount) {
            throw new \AssertionError('Expected at least one call, but no calls were made.');
        }
    }

    /**
     * Assert that the agent was never called.
     *
     * @throws \AssertionError If any calls were made
     */
    public function assertNotCalled(): void
    {
        if ($this->callCount > 0) {
            throw new \AssertionError(\sprintf('Expected no calls, but %d calls were made.', $this->callCount));
        }
    }

    /**
     * Assert that a specific input was passed to the agent.
     *
     * @throws \AssertionError If the input was not found in any call
     */
    public function assertCalledWith(string $expectedInput): void
    {
        foreach ($this->calls as $call) {
            if ($call['input'] === $expectedInput) {
                return;
            }
        }

        throw new \AssertionError(\sprintf('Expected to be called with input "%s", but it was not found in any of the %d calls made.', $expectedInput, \count($this->calls)));
    }

    /**
     * Reset call tracking (similar to MockHttpClient::reset()).
     */
    public function reset(): self
    {
        $this->callCount = 0;
        $this->calls = [];

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * @return string[]
     */
    public function getExamples(): array
    {
        return $this->examples;
    }

    private function extractText(MessageBag $messages): string
    {
        $lastMessage = $messages->getMessages()[\count($messages->getMessages()) - 1];
        if (!$lastMessage instanceof UserMessage) {
            return '';
        }

        $content = '';
        foreach ($lastMessage->getContent() as $messageContent) {
            if ($messageContent instanceof Text) {
                $content .= $messageContent->getText();
            }
        }

        return $content;
    }

    private static function toAssistantMessage(ResultInterface $result): AssistantMessage
    {
        $message = Message::ofAssistant($result);
        $message->getMetadata()->set($result->getMetadata()->all());

        return $message;
    }
}
