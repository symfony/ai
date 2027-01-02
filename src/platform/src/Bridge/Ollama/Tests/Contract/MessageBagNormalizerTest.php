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
use Symfony\AI\Platform\Bridge\Ollama\Contract\OllamaContract;
use Symfony\AI\Platform\Bridge\Ollama\Ollama;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;

final class MessageBagNormalizerTest extends TestCase
{
    public function testAnswersOfAResumedRoundAreSentInTheOrderOfTheirToolCalls()
    {
        $delete = new ToolCall('0', 'delete_file');
        $clock = new ToolCall('1', 'clock');

        $payload = $this->payload(new MessageBag(
            Message::ofUser('Delete the file and tell me the time'),
            new AssistantMessage($delete, $clock),
            Message::ofToolCall($clock, '12:00'),
            Message::ofToolCall($delete, 'Deleted'),
        ));

        $this->assertSame(['Delete the file and tell me the time', 'assistant', 'Deleted', '12:00'], $this->contents($payload));
        $this->assertSame('llama3.2', $payload['model']);
    }

    public function testAnswersOfEarlierRoundsAreSortedAndAnAnswerWithoutToolCallComesLast()
    {
        $weather = new ToolCall('0', 'weather');
        $clock = new ToolCall('1', 'clock');

        $payload = $this->payload(new MessageBag(
            Message::ofUser('Weather and time?'),
            new AssistantMessage($weather, $clock),
            Message::ofToolCall(new ToolCall('9', 'news'), 'Hello'),
            Message::ofToolCall($clock, '12:00'),
            Message::ofToolCall($weather, 'Sunny'),
            Message::ofAssistant('Sunny at 12:00.'),
            Message::ofUser('Thanks'),
        ));

        $this->assertSame(['Weather and time?', 'assistant', 'Sunny', '12:00', 'Hello', 'Sunny at 12:00.', 'Thanks'], $this->contents($payload));
    }

    public function testAnswersCarryTheIdAndTheNameOfTheirToolCall()
    {
        $weather = new ToolCall('call_efgwrd83', 'weather', ['city' => 'Berlin']);
        $clock = new ToolCall('call_z0y55qn7', 'clock');

        $payload = $this->payload(new MessageBag(
            Message::ofUser('Weather and time?'),
            new AssistantMessage($weather, $clock),
            Message::ofToolCall($weather, 'Sunny'),
            Message::ofToolCall($clock, '12:00'),
        ));

        $this->assertSame(['call_efgwrd83', 'call_z0y55qn7'], array_column($payload['messages'][1]['tool_calls'], 'id'));
        $this->assertSame([
            ['role' => 'tool', 'content' => 'Sunny', 'tool_call_id' => 'call_efgwrd83', 'tool_name' => 'weather'],
            ['role' => 'tool', 'content' => '12:00', 'tool_call_id' => 'call_z0y55qn7', 'tool_name' => 'clock'],
        ], \array_slice($payload['messages'], 2));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(MessageBag $messages): array
    {
        $payload = OllamaContract::create()->createRequestPayload(new Ollama('llama3.2'), $messages);
        $this->assertIsArray($payload);

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private function contents(array $payload): array
    {
        return \array_map(static fn (array $message): string => ($message['content'] ?? '') ?: $message['role'], $payload['messages']);
    }
}
