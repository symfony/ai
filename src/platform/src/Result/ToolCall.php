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
use Symfony\AI\Platform\Message\MessageBag;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolCall implements ContentInterface
{
    /**
     * @param array<string, mixed>      $arguments
     * @param array<string, mixed>|null $requestedArguments the arguments of the model, if the approval replaced them
     * @param MessageBag|null           $delegation         the conversation of the subagent the call waits for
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
        private readonly ?MessageBag $delegation = null,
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
     * A copy of this requested or started tool call, held back until the calls its subagent suspended are decided.
     *
     * @param MessageBag $delegation the conversation of the subagent
     *
     * @throws LogicException if the tool call is neither requested nor started, or has no id to decide on it by
     */
    public function delegate(MessageBag $delegation, ?string $reason = null): self
    {
        if (ToolCallState::Requested !== $this->state && ToolCallState::Started !== $this->state) {
            throw new LogicException(\sprintf('Only a requested or started tool call can be delegated, the tool call "%s" with id "%s" is "%s".', $this->name, $this->id, $this->state->value));
        }

        if ('' === $this->id) {
            throw new LogicException(\sprintf('The call of tool "%s" has no id, so it cannot be suspended.', $this->name));
        }

        return new self($this->id, $this->name, $this->arguments, $this->signature, ToolCallState::Suspended, $reason, null, $this->requestedArguments, null, $delegation);
    }

    /**
     * A copy of this suspended tool call with the decisions made in the conversation of its subagent. It is approved
     * once none of the calls the subagent waits for is undecided.
     *
     * @throws LogicException if the tool call is not suspended by a subagent
     */
    public function withDelegation(MessageBag $delegation): self
    {
        if (ToolCallState::Suspended !== $this->state || null === $this->delegation) {
            throw new LogicException(\sprintf('The tool call "%s" with id "%s" does not wait for a subagent.', $this->name, $this->id));
        }

        $isDecided = [] === $delegation->getOpenToolCalls(ToolCallState::Suspended, ToolCallState::Started);

        return new self($this->id, $this->name, $this->arguments, $this->signature, $isDecided ? ToolCallState::Approved : $this->state, $isDecided ? null : $this->reason, null, $this->requestedArguments, null, $delegation);
    }

    /**
     * A copy of this suspended tool call, to be executed by the next agent call.
     *
     * @param array<string, mixed>|null $arguments replace the arguments of the model
     *
     * @throws LogicException if the tool call is not suspended, or waits for a subagent
     */
    public function approve(?array $arguments = null): self
    {
        if (ToolCallState::Suspended !== $this->state) {
            throw new LogicException(\sprintf('Only a suspended tool call can be approved, the tool call "%s" with id "%s" is "%s".', $this->name, $this->id, $this->state->value));
        }

        if (null !== $this->delegation) {
            throw new LogicException(\sprintf('The tool call "%s" with id "%s" waits for a subagent, decide on the tool calls of its conversation with MessageBag::withDecidedToolCalls() instead.', $this->name, $this->id));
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
     * @throws LogicException if the tool call is not approved
     */
    public function start(): self
    {
        if (ToolCallState::Approved !== $this->state) {
            throw new LogicException(\sprintf('Only an approved tool call can be started, the tool call "%s" with id "%s" is "%s".', $this->name, $this->id, $this->state->value));
        }

        return new self($this->id, $this->name, $this->arguments, $this->signature, ToolCallState::Started, null, null, $this->requestedArguments, bin2hex(random_bytes(16)), $this->delegation);
    }

    /**
     * A copy of this requested, suspended or started tool call, answered with the reason instead of being executed.
     *
     * @throws LogicException if the tool call is neither requested, suspended nor started
     */
    public function reject(?string $reason = null): self
    {
        if (ToolCallState::Requested !== $this->state && ToolCallState::Suspended !== $this->state && ToolCallState::Started !== $this->state) {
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
        if (ToolCallState::Suspended !== $this->state && ToolCallState::Started !== $this->state) {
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
     * Whether an agent call started this tool call to execute it, see {@see self::start()}.
     */
    public function isStarted(): bool
    {
        return ToolCallState::Started === $this->state;
    }

    /**
     * Unique per start, so two agent calls starting the same tool call conflict.
     */
    public function getStartToken(): ?string
    {
        return $this->startToken;
    }

    /**
     * The conversation of the subagent this tool call waits for, or continues once it is approved.
     */
    public function getDelegation(): ?MessageBag
    {
        return $this->delegation;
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
