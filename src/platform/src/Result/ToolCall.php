<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Result;

use Symfony\AI\Platform\Exception\LogicException;
use Symfony\AI\Platform\Message\Content\ContentInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolCall implements ContentInterface
{
    /**
     * @param array<string, mixed>      $arguments
     * @param array<string, mixed>|null $requestedArguments the arguments of the model, if the approval replaced them
     */
    public function __construct(
        private readonly string $id,
        private readonly string $name,
        private readonly array $arguments = [],
        private readonly ?string $signature = null,
        private readonly ToolCallState $state = ToolCallState::Requested,
        private readonly ?string $reason = null,
        private readonly ?string $content = null,
        private readonly ?array $requestedArguments = null,
        private readonly ?string $startToken = null,
    ) {
    }

    /**
     * A copy of this requested tool call, held back until it gets approved, rejected or fulfilled.
     *
     * @throws LogicException if the tool call is not requested, or has no id to decide on it by
     */
    public function suspend(?string $reason = null): self
    {
        if (ToolCallState::Requested !== $this->state) {
            throw new LogicException(\sprintf('Only a requested tool call can be suspended, the tool call "%s" with id "%s" is "%s".', $this->name, $this->id, $this->state->value));
        }

        // some providers, like Gemini before 3.0, leave the id empty, which would mix up parallel calls on resume
        if ('' === $this->id) {
            throw new LogicException(\sprintf('The call of tool "%s" has no id, so it cannot be suspended.', $this->name));
        }

        return new self($this->id, $this->name, $this->arguments, $this->signature, ToolCallState::Suspended, $reason);
    }

    /**
     * A copy of this suspended tool call, to be executed by the next agent call.
     *
     * @param array<string, mixed>|null $arguments replace the arguments of the model
     *
     * @throws LogicException if the tool call is not suspended
     */
    public function approve(?array $arguments = null): self
    {
        if (ToolCallState::Suspended !== $this->state) {
            throw new LogicException(\sprintf('Only a suspended tool call can be approved, the tool call "%s" with id "%s" is "%s".', $this->name, $this->id, $this->state->value));
        }

        $requestedArguments = null !== $arguments && $arguments !== $this->arguments ? $this->arguments : null;

        return new self($this->id, $this->name, $arguments ?? $this->arguments, $this->signature, ToolCallState::Approved, null, null, $requestedArguments);
    }

    /**
     * A copy of this approved tool call, started by the agent call that is about to execute it.
     *
     * Stored before the tool runs, so a second agent call, e.g. after a crash, neither executes it again nor starts
     * it as well: a started call without an answer waits to be rejected or fulfilled.
     *
     * @throws LogicException if the tool call is not approved, or started already
     */
    public function start(): self
    {
        if (ToolCallState::Approved !== $this->state || null !== $this->startToken) {
            throw new LogicException(\sprintf('Only an approved tool call that is not started yet can be started, the tool call "%s" with id "%s" is "%s".', $this->name, $this->id, null !== $this->startToken ? 'started' : $this->state->value));
        }

        return new self($this->id, $this->name, $this->arguments, $this->signature, $this->state, null, null, $this->requestedArguments, bin2hex(random_bytes(16)));
    }

    /**
     * A copy of this requested, suspended or started tool call, answered with the reason instead of being executed.
     *
     * @throws LogicException if the tool call is neither requested, suspended nor started
     */
    public function reject(?string $reason = null): self
    {
        if (ToolCallState::Requested !== $this->state && ToolCallState::Suspended !== $this->state && !$this->isStarted()) {
            throw new LogicException(\sprintf('Only a requested, suspended or started tool call can be rejected, the tool call "%s" with id "%s" is "%s".', $this->name, $this->id, $this->state->value));
        }

        return new self($this->id, $this->name, $this->arguments, $this->signature, ToolCallState::Rejected, $reason, null, $this->requestedArguments);
    }

    /**
     * A copy of this suspended or started tool call, answered with the content instead of being executed.
     *
     * @throws LogicException if the tool call is neither suspended nor started
     */
    public function fulfill(string $content): self
    {
        if (ToolCallState::Suspended !== $this->state && !$this->isStarted()) {
            throw new LogicException(\sprintf('Only a suspended or started tool call can be fulfilled, the tool call "%s" with id "%s" is "%s".', $this->name, $this->id, $this->state->value));
        }

        return new self($this->id, $this->name, $this->arguments, $this->signature, ToolCallState::Fulfilled, null, $content, $this->requestedArguments);
    }

    public function getState(): ToolCallState
    {
        return $this->state;
    }

    public function isSuspended(): bool
    {
        return ToolCallState::Suspended === $this->state;
    }

    public function isApproved(): bool
    {
        return ToolCallState::Approved === $this->state;
    }

    /**
     * Whether an agent call started this approved tool call to execute it, see {@see self::start()}.
     */
    public function isStarted(): bool
    {
        return null !== $this->startToken;
    }

    public function getStartToken(): ?string
    {
        return $this->startToken;
    }

    public function isRejected(): bool
    {
        return ToolCallState::Rejected === $this->state;
    }

    public function isFulfilled(): bool
    {
        return ToolCallState::Fulfilled === $this->state;
    }

    /**
     * Why the tool call is suspended or rejected.
     */
    public function getReason(): ?string
    {
        return $this->reason;
    }

    /**
     * The content a fulfilled tool call is answered with.
     */
    public function getContent(): ?string
    {
        return $this->content;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return array<string, mixed>
     */
    public function getArguments(): array
    {
        return $this->arguments;
    }

    /**
     * The arguments of the model, which differ from {@see self::getArguments()} if the approval replaced them.
     *
     * @return array<string, mixed>
     */
    public function getRequestedArguments(): array
    {
        return $this->requestedArguments ?? $this->arguments;
    }

    /**
     * Provider-scoped signature guarding this tool call when replayed on a subsequent turn.
     * Currently only Google Gemini / Vertex AI emit signatures on function-call parts (for
     * parallel calls, only the first part carries one).
     */
    public function getSignature(): ?string
    {
        return $this->signature;
    }
}
