<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox\Tool;

use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolErrorException;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Subagent implements HasSourcesInterface
{
    use HasSourcesTrait;

    public function __construct(
        private readonly AgentInterface $agent,
    ) {
    }

    /**
     * @param string $message the message to pass to the subagent
     */
    public function __invoke(string $message): string
    {
        $execution = $this->agent->call($message);
        $result = $execution->getResult();

        if ($execution->isSuspended()) {
            $names = array_map(static fn (ToolCall $toolCall): string => $toolCall->getName(), $execution->getPendingToolCalls());

            throw new ToolErrorException(\sprintf('The agent "%s" suspended its calls of "%s", which cannot be approved when it runs as a tool.', $this->agent->getName(), implode('", "', $names)));
        }

        \assert($result instanceof TextResult || $result instanceof MultiPartResult);

        foreach ($result->getMetadata()->get('sources', []) as $source) {
            $this->addSource($source);
        }

        return $result instanceof MultiPartResult ? $result->asText() : $result->getContent();
    }
}
