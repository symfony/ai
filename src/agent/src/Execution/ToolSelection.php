<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Execution;

use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;

/**
 * The tools a run exposes to the model, narrowed down by the tool names given in the tools option.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class ToolSelection
{
    /**
     * @param array<string, mixed> $options
     * @param list<string>|null    $allowedTools the names of the tools allowed to be executed, null if unrestricted
     */
    private function __construct(
        private readonly array $options,
        private readonly ?array $allowedTools = null,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function fromOptions(array $options, ?ToolboxInterface $toolbox): self
    {
        if (null === $toolbox) {
            return new self($options);
        }

        $allowedTools = null;
        $serverTools = [];

        if (isset($options['tools']) && \is_array($options['tools'])) {
            $names = array_values(array_filter($options['tools'], static fn (mixed $tool): bool => \is_string($tool)));
            $serverTools = array_values(array_filter($options['tools'], static fn (mixed $tool): bool => \is_array($tool)));

            // only restrict tools if tool names are provided as option, an empty option allows no tool at all
            if ([] !== $names || [] === $options['tools']) {
                $allowedTools = $names;
            }
        }

        $tools = $toolbox->getTools();
        if ([] === $tools && null === $allowedTools) {
            return new self($options, $allowedTools);
        }

        if (null !== $allowedTools) {
            $tools = array_values(array_filter($tools, static fn (Tool $tool): bool => \in_array($tool->getName(), $allowedTools, true)));
        }

        $options['tools'] = [...$tools, ...$serverTools];

        return new self($options, $allowedTools);
    }

    /**
     * @return array<string, mixed> the options of the run, with the exposed tools
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * Rejects calls of tools the tools option did not allow, whether the toolbox knows them or not.
     *
     * @param list<ToolCall> $toolCalls
     *
     * @throws ToolNotFoundException
     */
    public function denyRestricted(array $toolCalls): void
    {
        if (null === $this->allowedTools) {
            return;
        }

        foreach ($toolCalls as $toolCall) {
            if (!\in_array($toolCall->getName(), $this->allowedTools, true)) {
                throw ToolNotFoundException::notFoundForToolCall($toolCall);
            }
        }
    }
}
