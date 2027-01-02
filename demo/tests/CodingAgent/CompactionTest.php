<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\CodingAgent;

use App\CodingAgent\Compaction;
use App\CodingAgent\Screen;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Execution\Event\PreModelRequest;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

final class CompactionTest extends TestCase
{
    public function testALongConversationContinuesWithASummaryAndTheLastRounds()
    {
        $messages = $this->conversation(3, 30_000);
        $event = new PreModelRequest($messages, 'coding');

        $this->compaction()($event);

        $branch = $event->getBranch();
        $this->assertNotNull($branch);
        $this->assertSame((string) $messages->getId(), (string) $branch->getParent()?->getConversationId());

        $recent = \array_slice($messages->getMessages(), -4);
        $this->assertSame('Be brief.', $branch->getSystemMessage()?->getContent());
        $this->assertSame('Summary of the work so far: They read a file.', $branch->getUserMessage()?->asText());
        $this->assertSame($this->ids($recent), $this->ids(\array_slice($branch->getMessages(), 2)));
    }

    public function testMessagesSinceTheLastAnswerCountToo()
    {
        $messages = $this->conversation(3, 20_000)->with(Message::ofUser(str_repeat('word ', 10_000)));
        $event = new PreModelRequest($messages, 'coding');

        $this->compaction()($event);

        $this->assertNotNull($event->getBranch());
    }

    #[DataProvider('provideConversationsToKeep')]
    public function testTheConversationIsKept(int $rounds, int $tokens, string $agent)
    {
        $event = new PreModelRequest($this->conversation($rounds, $tokens), $agent);

        $this->compaction()($event);

        $this->assertNull($event->getBranch());
    }

    /**
     * @return iterable<string, array{int, int, string}>
     */
    public static function provideConversationsToKeep(): iterable
    {
        yield 'few tokens' => [3, 29_900, 'coding'];
        yield 'nothing older than the last rounds' => [2, 30_000, 'coding'];
        yield 'another agent' => [3, 30_000, 'movies'];
    }

    private function compaction(): Compaction
    {
        return new Compaction(MockPlatformFactory::createPlatform('They read a file.'), new Screen());
    }

    private function conversation(int $rounds, int $tokens): MessageBag
    {
        $messages = new MessageBag(Message::forSystem('Be brief.'), Message::ofUser('Read the files.'));
        for ($i = 1; $i <= $rounds; ++$i) {
            $toolCall = new ToolCall('call_'.$i, 'filesystem_read', ['path' => $i.'.txt']);
            $assistant = new AssistantMessage($toolCall);
            $assistant->getMetadata()->add('token_usage', new TokenUsage($tokens - 100, 100));
            $messages = $messages->with($assistant)->with(new ToolCallMessage($toolCall, new Text('Content '.$i)));
        }

        return $messages;
    }

    /**
     * @param list<MessageInterface> $messages
     *
     * @return list<string>
     */
    private function ids(array $messages): array
    {
        return \array_map(static fn (MessageInterface $message): string => (string) $message->getId(), $messages);
    }
}
