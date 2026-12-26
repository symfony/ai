<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Ollama\Tests\Contract;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Ollama\Contract\ToolCallMessageNormalizer;
use Symfony\AI\Platform\Bridge\Ollama\Ollama;
use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\ToolCall;

final class ToolCallMessageNormalizerTest extends TestCase
{
    public function testSupportsOnlyToolCallMessagesOfOllamaModels()
    {
        $normalizer = new ToolCallMessageNormalizer();
        $message = Message::ofToolCall(new ToolCall('call_efgwrd83', 'clock'), '12:00');

        $this->assertTrue($normalizer->supportsNormalization($message, null, [Contract::CONTEXT_MODEL => new Ollama('llama3.2')]));
        $this->assertFalse($normalizer->supportsNormalization($message, null, [Contract::CONTEXT_MODEL => new Model('any-model')]));
        $this->assertFalse($normalizer->supportsNormalization('not a tool call message', null, [Contract::CONTEXT_MODEL => new Ollama('llama3.2')]));
        $this->assertSame([ToolCallMessage::class => true], $normalizer->getSupportedTypes(null));
    }

    public function testNormalize()
    {
        $message = Message::ofToolCall(new ToolCall('call_efgwrd83', 'clock'), '12:00');

        $this->assertSame(
            ['role' => 'tool', 'content' => '12:00', 'tool_call_id' => 'call_efgwrd83', 'tool_name' => 'clock'],
            (new ToolCallMessageNormalizer())->normalize($message),
        );
    }

    public function testNormalizeWithoutText()
    {
        $message = new ToolCallMessage(new ToolCall('call_efgwrd83', 'clock'));

        $this->assertSame('', (new ToolCallMessageNormalizer())->normalize($message)['content']);
    }
}
