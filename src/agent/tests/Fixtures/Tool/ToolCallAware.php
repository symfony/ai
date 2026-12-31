<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Fixtures\Tool;

use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * @author Andrey Bolonin <andreybolonin1989@gmail.com>
 */
#[AsTool('call_aware', 'Return the current tool call')]
final class ToolCallAware
{
    /**
     * @return array{query: string, id: string}
     */
    public function __invoke(string $query, ToolCall $call): array
    {
        return ['query' => $query, 'id' => $call->getId()];
    }
}
