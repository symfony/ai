<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\ClaudeCode\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Bridge\ClaudeCode\ClaudeCode;
use Symfony\AI\Platform\Bridge\ClaudeCode\Contract\MessageBagNormalizer;
use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\Exception\MissingModelSupportException;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class MessageBagNormalizerTest extends TestCase
{
    public function testSupportsClaudeCodeModel()
    {
        $normalizer = new MessageBagNormalizer();

        $this->assertTrue($normalizer->supportsNormalization(
            new MessageBag(),
            null,
            [Contract::CONTEXT_MODEL => new ClaudeCode('sonnet')],
        ));
    }

    public function testDoesNotSupportOtherModels()
    {
        $normalizer = new MessageBagNormalizer();

        $this->assertFalse($normalizer->supportsNormalization(
            new MessageBag(),
            null,
            [Contract::CONTEXT_MODEL => new Claude('claude-3-5-sonnet-latest')],
        ));
    }

    public function testDoesNotSupportNonMessageBag()
    {
        $normalizer = new MessageBagNormalizer();

        $this->assertFalse($normalizer->supportsNormalization(
            'not a message bag',
            null,
            [Contract::CONTEXT_MODEL => new ClaudeCode('sonnet')],
        ));
    }

    public function testNormalizeExtractsPromptAndSystemPrompt()
    {
        $messageBag = new MessageBag(
            Message::forSystem('You are a pirate.'),
            Message::ofUser('What is PHP?'),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame('What is PHP?', $result['prompt']);
        $this->assertSame('You are a pirate.', $result['system_prompt']);
    }

    public function testNormalizeWithoutSystemMessage()
    {
        $messageBag = new MessageBag(
            Message::ofUser('Hello'),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame('Hello', $result['prompt']);
        $this->assertArrayNotHasKey('system_prompt', $result);
    }

    public function testNormalizeJoinsUserMessagesAfterLastAssistantMessage()
    {
        $messageBag = new MessageBag(
            Message::ofUser('Earlier question'),
            Message::ofAssistant('Earlier answer'),
            Message::ofUser('The task: FIRST'),
            Message::ofUser('The diff: SECOND'),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame("The task: FIRST\n\nThe diff: SECOND", $result['prompt']);
    }

    public function testNormalizeJoinsTextBlocksOfUserMessage()
    {
        $messageBag = new MessageBag(
            Message::ofUser('The task: FIRST', 'The diff: SECOND'),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame("The task: FIRST\n\nThe diff: SECOND", $result['prompt']);
    }

    public function testNormalizeUsesLastUserMessageWhenBagEndsWithAssistantMessage()
    {
        $messageBag = new MessageBag(
            Message::ofUser('Earlier question'),
            Message::ofAssistant('Earlier answer'),
            Message::ofUser('The task: FIRST', 'The diff: SECOND'),
            Message::ofAssistant('Answer'),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame("The task: FIRST\n\nThe diff: SECOND", $result['prompt']);
    }

    public function testNormalizeRefusesAnImageInAUserMessage()
    {
        // The CLI prompt is text only; an image used to be dropped silently, so the model answered
        // about an image it never received (symfony/ai#3043).
        $messageBag = new MessageBag(
            Message::ofUser('What is in this image?', new Image('binary', 'image/png')),
        );

        $this->expectException(MissingModelSupportException::class);
        $this->expectExceptionMessage('does not support "image input"');

        $this->normalize($messageBag);
    }

    /**
     * @return array<string, mixed>
     */
    private function normalize(MessageBag $messageBag): array
    {
        $contract = Contract::create([new MessageBagNormalizer()]);
        $model = new ClaudeCode('sonnet');

        return $contract->createRequestPayload($model, $messageBag);
    }
}
