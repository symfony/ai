<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Toolbox\Event;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Event\ToolResultConverted;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\ToolCallRound;
use Symfony\AI\Platform\Result\ToolCall;

final class ToolResultConvertedTest extends TestCase
{
    public function testContentIsReadAndReplaced()
    {
        $toolCall = new ToolCall('id1', 'news');
        $toolResult = new ToolResult($toolCall, ['headline' => 'Hello']);
        $round = new ToolCallRound(new AssistantMessage($toolCall));
        $event = new ToolResultConverted($toolResult, '{"headline":"Hello"}', $round, 'assistant');

        $this->assertSame($toolResult, $event->getToolResult());
        $this->assertSame('{"headline":"Hello"}', $event->getContent());
        $this->assertSame($round, $event->getRound());
        $this->assertSame('assistant', $event->getAgentName());

        $event->setContent('Redacted');

        $this->assertSame('Redacted', $event->getContent());
    }
}
