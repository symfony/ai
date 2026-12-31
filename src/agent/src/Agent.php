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

use Symfony\AI\Agent\Exception\ConflictException;
use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Execution\Cancellation;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\PendingInjections;
use Symfony\AI\Agent\Execution\Runner;
use Symfony\AI\Agent\Execution\ToolCallHandler;
use Symfony\AI\Agent\Execution\Update\Result as ResultUpdate;
use Symfony\AI\Agent\InputProcessor\SystemPromptInputProcessor;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Agent\MessageStore\StoredConversation;
use Symfony\AI\Agent\Toolbox\SequentialToolExecutor;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolExecutorInterface;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\Template;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Agent implements AgentInterface
{
    private readonly Runner $runner;

    /**
     * @param InputProcessorInterface[]             $inputProcessors
     * @param OutputProcessorInterface[]            $outputProcessors
     * @param non-empty-string|Model                $model
     * @param ToolExecutorInterface|null            $toolExecutor     runs the tool calls of the toolbox, one after another by default
     * @param bool                                  $includeSources   exposes the sources collected during tool calling as `sources` result metadata
     * @param MessageStoreInterface|null            $messageStore     continues the conversation stored under the id of the given messages and saves its progress
     * @param \Stringable|string|File|Template|null $instructions     the system prompt of the agent, use a SystemPromptInputProcessor instead to translate it or to append the tools
     */
    public function __construct(
        PlatformInterface $platform,
        private readonly string|Model $model,
        private readonly iterable $inputProcessors = [],
        private readonly iterable $outputProcessors = [],
        private readonly string $name = 'agent',
        ?ToolboxInterface $toolbox = null,
        ?ToolExecutorInterface $toolExecutor = null,
        ?int $maxToolCalls = 50,
        bool $includeSources = false,
        ?EventDispatcherInterface $eventDispatcher = null,
        ToolResultConverter $toolResultConverter = new ToolResultConverter(),
        private readonly ?MessageStoreInterface $messageStore = null,
        private readonly \Stringable|string|File|Template|null $instructions = null,
    ) {
        if (null === $toolbox && null !== $toolExecutor) {
            throw new InvalidArgumentException(\sprintf('The agent "%s" has a tool executor, but no toolbox.', $name));
        }

        $this->runner = new Runner(
            $platform,
            null === $toolbox ? null : new ToolCallHandler($toolbox, $toolExecutor ?? new SequentialToolExecutor(), $toolResultConverter, $includeSources, $eventDispatcher, $name),
            $toolbox,
            $maxToolCalls,
            $includeSources,
            $eventDispatcher,
            $name,
        );
    }

    /**
     * @return non-empty-string|Model
     */
    public function getModel(): string|Model
    {
        return $this->model;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * The instructions as configured, not necessarily the system message the model gets.
     */
    public function getInstructions(): \Stringable|TranslatableInterface|string|File|Template|null
    {
        if (null !== $this->instructions) {
            return $this->instructions;
        }

        foreach ($this->inputProcessors as $inputProcessor) {
            if ($inputProcessor instanceof SystemPromptInputProcessor) {
                return $inputProcessor->getSystemPrompt();
            }
        }

        return null;
    }

    /**
     * Starts the agent and returns a lazy {@see ExecutionInterface} that is also the result it produces.
     *
     * Read it eagerly with `->getContent()`/`->getResult()`, iterate it to observe every model request, tool call
     * and streamed delta as an update, or register callbacks via `->onProgress(...)`. With the "stream" option
     * set, `->getContent()` yields the answer's deltas.
     *
     * @param array<string, mixed> $options
     */
    public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
    {
        $cancellation = new Cancellation();
        $injections = new PendingInjections();
        $factory = function () use ($input, $options, $cancellation, $injections): \Generator {
            $input = InputNormalizer::toMessageBag($input);
            if (null !== $this->messageStore) {
                $input = StoredConversation::load($this->messageStore, $input);
            }

            // a new message leaves the undecided tool calls of the last round behind, and platforms reject unanswered calls
            $input = $input->withAnsweredToolCalls();

            if (null !== $this->messageStore) {
                $this->messageStore->save($input);
            }

            $request = new Input($this->getModel(), $input, $options);
            // before the input processors, as the prompt is skipped once one of them has added a system message
            if (null !== $this->instructions) {
                (new SystemPromptInputProcessor($this->instructions))->processInput($request);
            }

            foreach ($this->inputProcessors as $inputProcessor) {
                if (!$inputProcessor instanceof InputProcessorInterface) {
                    throw new InvalidArgumentException(\sprintf('Input processor "%s" must implement "%s".', $inputProcessor::class, InputProcessorInterface::class));
                }

                if (null !== $this->instructions && $inputProcessor instanceof SystemPromptInputProcessor) {
                    throw new InvalidArgumentException(\sprintf('The agent "%s" has instructions, so its "%s" would be ignored. Configure only one of both.', $this->name, SystemPromptInputProcessor::class));
                }

                if ($inputProcessor instanceof AgentAwareInterface) {
                    $inputProcessor->setAgent($this);
                }

                $inputProcessor->processInput($request);
            }

            $model = $request->getModel();
            // input processors may have created a new bag
            $messages = $request->getMessageBag()->withId($input->getId());
            $processedOptions = $request->getOptions();

            $result = null;
            $resultUpdate = null;
            $onToolRound = null;
            // the runner appends to the processed request, the stored conversation only gets the new messages
            $toConversation = static function (MessageBag $round) use (&$input, &$messages): MessageBag {
                return $input->merge(new MessageBag(...\array_slice($round->getMessages(), \count($messages))));
            };
            $onBranch = function (MessageBag $round, MessageBag $branch) use (&$input, &$messages, $toConversation): void {
                $parent = $toConversation($round)->withContinuation($branch->getId());
                $conversation = self::withoutProcessed($branch, $messages, $input);

                if (null !== $this->messageStore) {
                    // the branch first, so the parent never points to a conversation that is not stored
                    $this->messageStore->save($conversation);
                    try {
                        $this->messageStore->save($parent);
                    } catch (ConflictException $exception) {
                        // nothing points to the branch, so deleting the conversation would leave it behind
                        $this->messageStore->delete($conversation->getId());

                        throw $exception;
                    }
                }

                $input = $conversation;
                $messages = $branch;
            };
            if (null !== $this->messageStore) {
                $store = $this->messageStore;
                $onToolRound = static function (MessageBag $round) use ($store, $toConversation, $cancellation): void {
                    try {
                        $store->save($toConversation($round));
                    } catch (\Throwable $exception) {
                        $cancellation->setSaveError($exception);

                        throw $exception;
                    }
                };
            }

            // changes a message of the input, which the messages of the run don't include
            $updateInput = function (array $toolCalls) use (&$input): void {
                $openIds = array_map(static fn (ToolCall $toolCall): string => $toolCall->getId(), $input->getOpenToolCalls());
                foreach ($toolCalls as $toolCall) {
                    // the call can come from an input processor, but with a store it must not run without its start being saved
                    if (null !== $this->messageStore || \in_array($toolCall->getId(), $openIds, true)) {
                        $input = $input->withToolCall($toolCall);
                    }
                }
            };

            // saved before the tools run, so the start token conflicts for any other agent call resuming the same calls
            $onStart = function (array $toolCalls) use (&$input, $updateInput): void {
                $updateInput($toolCalls);

                $this->messageStore?->save($input);
            };

            foreach ($this->runner->run($model, $messages, $processedOptions, $cancellation, $onToolRound, $onStart, $injections, $onBranch, $updateInput) as $update) {
                if ($update instanceof ResultUpdate) {
                    $result = $update->getResult();
                    $resultUpdate = $update;

                    continue;
                }

                yield $update;
            }

            if ($cancellation->isRequested()) {
                return;
            }

            \assert($result instanceof ResultInterface && $resultUpdate instanceof ResultUpdate);

            $output = new Output($model, $result, $messages, $processedOptions);
            foreach ($this->outputProcessors as $outputProcessor) {
                if (!$outputProcessor instanceof OutputProcessorInterface) {
                    throw new InvalidArgumentException(\sprintf('Output processor "%s" must implement "%s".', $outputProcessor::class, OutputProcessorInterface::class));
                }

                if ($outputProcessor instanceof AgentAwareInterface) {
                    $outputProcessor->setAgent($this);
                }

                $outputProcessor->processOutput($output);
            }

            $finalResult = $output->getResult();
            $conversation = static function () use ($resultUpdate, $messages, $input, $result, $finalResult): MessageBag {
                $runMessages = $resultUpdate->getMessages($finalResult !== $result ? $finalResult : null);

                // the runner appended to the processed request, the caller's input only gets the new messages
                $newMessages = \array_slice($runMessages?->getMessages() ?? [], \count($messages));

                return $input->merge(new MessageBag(...$newMessages));
            };

            if (null !== $this->messageStore) {
                $conversation = $conversation();
                $this->messageStore->save($conversation);
            }

            yield new ResultUpdate($finalResult, $conversation);
        };

        return new Execution($factory, true === ($options['stream'] ?? false), $cancellation, $injections);
    }

    /**
     * The branch without the messages that input processors added to the request, since they add them to every request.
     */
    private static function withoutProcessed(MessageBag $branch, MessageBag $request, MessageBag $input): MessageBag
    {
        $id = static fn (MessageInterface $message): string => $message->getId()->toRfc4122();
        $added = array_diff(array_map($id, $request->getMessages()), array_map($id, $input->getMessages()));

        $originals = self::originals($request, $input);
        $requestIds = array_map($id, $request->getMessages());
        // input processors may merge several system messages into one
        $systemMessages = array_filter($input->getMessages(), static fn (MessageInterface $message): bool => $message instanceof SystemMessage && !\in_array($id($message), $requestIds, true));

        $messages = [];
        foreach ($branch->getMessages() as $message) {
            if (isset($originals[$id($message)])) {
                $messages[] = $originals[$id($message)];
            } elseif (!\in_array($id($message), $added, true)) {
                $messages[] = $message;
            } elseif ($message instanceof SystemMessage) {
                array_push($messages, ...$systemMessages);
                $systemMessages = [];
            }
        }

        $conversation = MessageBag::forId($branch->getId(), ...$messages);
        $conversation->getMetadata()->set($branch->getMetadata()->all());

        return null === $branch->getParent() ? $conversation : $conversation->withParent($branch->getParent());
    }

    /**
     * The messages of the input that input processors replaced, keyed by the id of the replacement.
     *
     * @return array<string, MessageInterface>
     */
    private static function originals(MessageBag $request, MessageBag $input): array
    {
        $id = static fn (MessageInterface $message): string => $message->getId()->toRfc4122();
        $requestIds = array_map($id, $request->getMessages());
        $rest = $input->getMessages();

        $originals = [];
        foreach (array_reverse($request->getMessages()) as $message) {
            $position = array_search($id($message), array_map($id, $rest), true);
            if (false === $position) {
                if ($message instanceof SystemMessage) {
                    continue;
                }

                $last = array_key_last($rest);
                // an added message has no counterpart, a replaced one takes the place of a message of the same role
                if (null === $last || $rest[$last]->getRole() !== $message->getRole() || \in_array($id($rest[$last]), $requestIds, true)) {
                    continue;
                }

                $position = $last;
            }

            if ($rest[$position] !== $message) {
                $originals[$id($message)] = $rest[$position];
            }

            $rest = \array_slice($rest, 0, $position);
        }

        return $originals;
    }
}
