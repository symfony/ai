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
use Symfony\AI\Agent\Execution\Cancellation;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\PendingInjections;
use Symfony\AI\Platform\CallerStack;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Template;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Model;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 *
 * @phpstan-type AgentData array{
 *     input: string|MessageBag|UserMessage,
 *     options: array<string, mixed>,
 *     called_at: \DateTimeImmutable,
 * }
 */
final class TraceableAgent implements AgentInterface, ResetInterface
{
    /**
     * @var AgentData[]
     */
    private array $calls = [];

    /**
     * @param CallerStack|null $callerStack attributes the calls made while the agent runs to its call, internal to the profiler
     */
    public function __construct(
        private readonly AgentInterface $agent,
        private readonly ClockInterface $clock = new MonotonicClock(),
        private readonly ?Stopwatch $stopwatch = null,
        private readonly ?CallerStack $callerStack = null,
    ) {
    }

    public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
    {
        $this->calls[] = [
            'input' => $input,
            'options' => $options,
            'called_at' => $this->clock->now(),
        ];

        $callerStack = $this->callerStack;
        $caller = ['agent' => $this->agent->getName(), 'call' => \count($this->calls) - 1, 'instance' => $this];

        if (null === $callerStack) {
            $execution = $this->agent->call($input, $options);
        } else {
            $execution = $callerStack->within($caller, fn (): ExecutionInterface => $this->agent->call($input, $options));
        }

        if (null === $this->stopwatch && null === $callerStack) {
            return $execution;
        }

        $stopwatch = $this->stopwatch;
        $eventName = \sprintf('ai.agent.call "%s"', $this->agent->getName());
        $cancellation = new Cancellation();
        $injections = new PendingInjections();
        $injections->forward($execution);

        // The agent only runs while its execution is consumed, so the event spans the consumption
        return new Execution(static function () use ($execution, $stopwatch, $eventName, $cancellation, $callerStack, $caller): \Generator {
            $event = $stopwatch?->start($eventName, 'ai');

            try {
                if (null === $callerStack) {
                    yield from $cancellation->forward($execution);

                    return;
                }

                $updates = (static fn (): \Generator => yield from $cancellation->forward($execution))();

                // Executions can be consumed interleaved, so only the steps of this one are attributed to its call
                $callerStack->within($caller, $updates->rewind(...));
                while ($callerStack->within($caller, $updates->valid(...))) {
                    yield $updates->key() => $updates->current();

                    $callerStack->within($caller, $updates->next(...));
                }
            } finally {
                // The profiler may have already closed the event when the execution is consumed late
                if (null !== $event && $event->isStarted()) {
                    $event->stop();
                }
            }
        }, $execution->isStreamed(), $cancellation, $injections);
    }

    /**
     * @throws LogicException when the inner agent doesn't provide a model
     */
    public function getModel(): string|Model
    {
        if (!\is_callable([$this->agent, 'getModel'])) {
            throw new LogicException(\sprintf('The agent "%s" of class "%s" does not provide a model.', $this->agent->getName(), $this->agent::class));
        }

        return $this->agent->getModel();
    }

    public function getInstructions(): \Stringable|TranslatableInterface|string|File|Template|null
    {
        if (!\is_callable([$this->agent, 'getInstructions'])) {
            return null;
        }

        return $this->agent->getInstructions();
    }

    public function getName(): string
    {
        return $this->agent->getName();
    }

    /**
     * @return AgentData[]
     */
    public function getCalls(): array
    {
        return $this->calls;
    }

    public function reset(): void
    {
        $this->calls = [];
    }
}
