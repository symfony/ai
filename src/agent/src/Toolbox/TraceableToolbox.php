<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox;

use Symfony\AI\Agent\Execution\CancellationInterface;
use Symfony\AI\Platform\CallerStack;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class TraceableToolbox implements ToolboxInterface, ResetInterface
{
    /**
     * @var ToolResult[]
     */
    private array $calls = [];

    /**
     * @var list<array{tool_call: ToolCall, class: class-string, message: string}>
     */
    private array $failures = [];

    /**
     * @param CallerStack|null $callerStack attributes the calls made while a tool runs to its execution, internal to the profiler
     */
    public function __construct(
        private readonly ToolboxInterface $toolbox,
        private readonly ?Stopwatch $stopwatch = null,
        private readonly ?CallerStack $callerStack = null,
    ) {
    }

    public function getTools(): array
    {
        return $this->toolbox->getTools();
    }

    public function execute(ToolCall $toolCall, ?CancellationInterface $cancellation = null): ToolResult
    {
        $event = $this->stopwatch?->start(\sprintf('ai.toolbox.execute "%s"', $toolCall->getName()), 'ai');

        try {
            if (null === $this->callerStack) {
                return $this->calls[] = $this->toolbox->execute($toolCall, $cancellation);
            }

            return $this->calls[] = $this->callerStack->within(['tool_call' => $toolCall], fn (): ToolResult => $this->toolbox->execute($toolCall, $cancellation));
        } catch (\Throwable $e) {
            $this->failures[] = ['tool_call' => $toolCall, 'class' => $e::class, 'message' => $e->getMessage()];

            throw $e;
        } finally {
            $event?->stop();
        }
    }

    /**
     * @return ToolResult[]
     */
    public function getCalls(): array
    {
        return $this->calls;
    }

    /**
     * @internal
     *
     * @return list<array{tool_call: ToolCall, class: class-string, message: string}>
     */
    public function getFailures(): array
    {
        return $this->failures;
    }

    public function reset(): void
    {
        $this->calls = [];
        $this->failures = [];
    }
}
