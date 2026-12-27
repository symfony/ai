<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Serializer;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Template;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Serializer\MessageBagNormalizer;
use Symfony\AI\Platform\Serializer\MessageNormalizer;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\City;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Uid\Uuid;

final class MessageBagNormalizerTest extends TestCase
{
    public function testRoundTripKeepsIdMetadataAndMessages()
    {
        $toolCall = new ToolCall('call_1', 'weather', ['city' => 'Berlin']);
        $messages = new MessageBag(
            Message::forSystem('You are a helpful assistant.'),
            Message::ofUser('How is the weather?'),
            new AssistantMessage(new Text('Checking'), $toolCall),
            Message::ofToolCall($toolCall, 'Sunny'),
            Message::ofAssistant('It is sunny.'),
        );
        $messages->getMetadata()->add('sticky_agent', 'weather');
        $messages->getMetadata()->add('token_usage', new TokenUsage(10));
        $normalizer = new MessageBagNormalizer();
        $serializer = new Serializer([$normalizer], [new JsonEncoder()]);

        $restored = $serializer->deserialize($serializer->serialize($messages, 'json'), MessageBag::class, 'json');

        $this->assertTrue($messages->getId()->equals($restored->getId()));
        $this->assertSame('weather', $restored->getMetadata()->get('sticky_agent'));
        $this->assertEquals(new TokenUsage(10), $restored->getMetadata()->get('token_usage'));
        $this->assertSame($normalizer->normalize($messages), $normalizer->normalize($restored));
    }

    public function testTrustedDataRestoresTemplatesAndOtherMetadataObjects()
    {
        $template = Template::string('You are a {role} assistant.');
        $answer = Message::ofAssistant('Berlin');
        $answer->getMetadata()->add('city', new City('Berlin', 3500000));
        $messages = new MessageBag(Message::forSystem($template), $answer);
        $messages->getMetadata()->add('city', new City('Paris'));
        $serializer = new Serializer([new MessageBagNormalizer(), new ObjectNormalizer()], [new JsonEncoder()]);

        $restored = $serializer->deserialize($serializer->serialize($messages, 'json'), MessageBag::class, 'json', [MessageNormalizer::TRUSTED_DATA => true]);

        $this->assertEquals($template, $restored->getSystemMessage()?->getContent());
        $this->assertEquals(new City('Berlin', 3500000), $restored->getMessages()[1]->getMetadata()->get('city'));
        $this->assertEquals(new City('Paris'), $restored->getMetadata()->get('city'));
    }

    public function testItRejectsOtherMetadataObjectsWithoutTrustedData()
    {
        $serializer = new Serializer([new MessageBagNormalizer(), new ObjectNormalizer()]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Cannot denormalize the metadata value of type "%s" without the "trusted_data" context option.', City::class));

        $serializer->denormalize([
            'id' => Uuid::v7()->toRfc4122(),
            'messages' => [],
            'metadata' => ['city' => ['@type' => City::class, '@value' => ['name' => 'Paris']]],
        ], MessageBag::class);
    }

    public function testItRejectsInvalidData()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The normalized message bag must be an array with an "id" and a "messages" key.');

        (new MessageBagNormalizer())->denormalize(['messages' => []], MessageBag::class);
    }

    public function testRoundTripKeepsTheParentAndTheContinuation()
    {
        $messages = new MessageBag($message = Message::ofUser('First'));
        $branch = $messages->branch($message->getId(), Message::ofUser('Summary'));
        $messages = $messages->withContinuation($branch->getId());
        $serializer = new Serializer([new MessageBagNormalizer()], [new JsonEncoder()]);

        $restoredParent = $serializer->deserialize($serializer->serialize($messages, 'json'), MessageBag::class, 'json');
        $restoredBranch = $serializer->deserialize($serializer->serialize($branch, 'json'), MessageBag::class, 'json');

        $this->assertTrue($branch->getId()->equals($restoredParent->getContinuation()));
        $this->assertNull($restoredParent->getParent());
        $this->assertEquals($branch->getParent(), $restoredBranch->getParent());
        $this->assertNull($restoredBranch->getContinuation());
    }

    public function testRoundTripKeepsAParentBranchedBeforeItsFirstMessage()
    {
        $branch = (new MessageBag(Message::ofUser('First')))->branch(null, Message::ofUser('First, but edited'));
        $serializer = new Serializer([new MessageBagNormalizer()], [new JsonEncoder()]);

        $restored = $serializer->deserialize($serializer->serialize($branch, 'json'), MessageBag::class, 'json');

        $this->assertNotNull($restored->getParent());
        $this->assertEquals($branch->getParent(), $restored->getParent());
    }
}
