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
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\TextResult;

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
        $result = $this->agent->call($message)->getResult();

        \assert($result instanceof TextResult || $result instanceof MultiPartResult);

        foreach ($result->getMetadata()->get('sources', []) as $source) {
            $this->addSource($source);
        }

        return $result instanceof MultiPartResult ? $result->asText() : $result->getContent();
    }
}
