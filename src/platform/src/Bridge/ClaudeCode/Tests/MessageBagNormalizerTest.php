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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Bridge\ClaudeCode\ClaudeCode;
use Symfony\AI\Platform\Bridge\ClaudeCode\Contract\MessageBagNormalizer;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\MissingModelSupportException;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\DocumentUrl;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\ImageUrl;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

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
        $this->assertArrayNotHasKey('content', $result);
    }

    public function testNormalizeExtractsBase64ImagesAndTextInOrder()
    {
        $messageBag = new MessageBag(
            Message::ofUser(
                'Before:',
                new Image('png-bytes', 'image/png'),
                'After:',
                new Image('jpg-bytes', 'image/jpg'),
            ),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame("Before:\n\nAfter:", $result['prompt']);
        $this->assertSame([
            ['type' => 'text', 'text' => 'Before:'],
            [
                'type' => 'image',
                'source' => [
                    'type' => 'base64',
                    'media_type' => 'image/png',
                    'data' => base64_encode('png-bytes'),
                ],
            ],
            ['type' => 'text', 'text' => 'After:'],
            [
                'type' => 'image',
                'source' => [
                    'type' => 'base64',
                    'media_type' => 'image/jpeg',
                    'data' => base64_encode('jpg-bytes'),
                ],
            ],
        ], $result['content']);
    }

    public function testNormalizeExtractsImageUrl()
    {
        $messageBag = new MessageBag(
            Message::ofUser('Describe this', new ImageUrl('https://example.com/cat.png')),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame('Describe this', $result['prompt']);
        $this->assertSame([
            ['type' => 'text', 'text' => 'Describe this'],
            [
                'type' => 'image',
                'source' => [
                    'type' => 'url',
                    'url' => 'https://example.com/cat.png',
                ],
            ],
        ], $result['content']);
    }

    public function testNormalizeHandlesImageOnlyUserMessage()
    {
        $messageBag = new MessageBag(
            Message::ofUser(new Image('png-bytes', 'image/png')),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame('', $result['prompt']);
        $this->assertSame([
            [
                'type' => 'image',
                'source' => [
                    'type' => 'base64',
                    'media_type' => 'image/png',
                    'data' => base64_encode('png-bytes'),
                ],
            ],
        ], $result['content']);
    }

    public function testNormalizeHandlesPdfOnlyUserMessage()
    {
        $model = new ClaudeCode('sonnet', [Capability::INPUT_PDF]);
        $contract = Contract::create([new MessageBagNormalizer()]);

        $result = $contract->createRequestPayload($model, new MessageBag(
            Message::ofUser(new Document('pdf-bytes', 'application/pdf')),
        ));

        $this->assertSame('', $result['prompt']);
        $this->assertSame([
            [
                'type' => 'document',
                'source' => [
                    'type' => 'base64',
                    'media_type' => 'application/pdf',
                    'data' => base64_encode('pdf-bytes'),
                ],
            ],
        ], $result['content']);
    }

    public function testNormalizeExtractsDocumentUrl()
    {
        $url = 'https://example.com/download?id=42';
        $result = $this->normalize(new MessageBag(
            Message::ofUser(new DocumentUrl($url), 'Summarize this'),
        ));

        $this->assertSame('Summarize this', $result['prompt']);
        $this->assertSame([
            ['type' => 'document', 'source' => ['type' => 'url', 'url' => $url]],
            ['type' => 'text', 'text' => 'Summarize this'],
        ], $result['content']);
    }

    public function testNormalizeIgnoresMediaFromEarlierTurns()
    {
        $messageBag = new MessageBag(
            Message::ofUser(
                'Old turn',
                new Image('old-bytes', 'image/png'),
                new Audio('audio-bytes', 'audio/mpeg'),
                new Document('pdf-bytes', 'application/pdf'),
            ),
            Message::ofAssistant('Old answer'),
            Message::ofUser('Follow-up question'),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame('Follow-up question', $result['prompt']);
        $this->assertArrayNotHasKey('content', $result);
    }

    public function testNormalizeIncludesImagesFromLastUserMessageWhenBagEndsWithAssistantMessage()
    {
        $messageBag = new MessageBag(
            Message::ofUser('Describe', new Image('png-bytes', 'image/png')),
            Message::ofAssistant('Answer'),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame('Describe', $result['prompt']);
        $this->assertCount(2, $result['content']);
        $this->assertSame('image', $result['content'][1]['type']);
    }

    public function testNormalizeThrowsOnAudioInput()
    {
        $messageBag = new MessageBag(
            Message::ofUser('Transcribe this', new Audio('audio-bytes', 'audio/mpeg')),
        );

        $this->expectException(MissingModelSupportException::class);
        $this->expectExceptionMessage('does not support "audio input"');

        $this->normalize($messageBag);
    }

    public function testNormalizeThrowsOnImageForTextOnlyModel()
    {
        $model = new ClaudeCode('sonnet', [Capability::INPUT_MESSAGES, Capability::INPUT_TEXT]);
        $contract = Contract::create([new MessageBagNormalizer()]);

        $this->expectException(MissingModelSupportException::class);
        $this->expectExceptionMessage('does not support "image input"');

        $contract->createRequestPayload($model, new MessageBag(
            Message::ofUser('What is in this image?', new Image('png-bytes', 'image/png')),
        ));
    }

    #[DataProvider('pdfInputs')]
    public function testNormalizeThrowsOnPdfForModelWithoutPdfSupport(Document|DocumentUrl $document)
    {
        $model = new ClaudeCode('sonnet', [Capability::INPUT_MESSAGES, Capability::INPUT_TEXT, Capability::INPUT_IMAGE]);
        $contract = Contract::create([new MessageBagNormalizer()]);

        $this->expectException(MissingModelSupportException::class);
        $this->expectExceptionMessage('does not support "PDF input"');

        $contract->createRequestPayload($model, new MessageBag(Message::ofUser($document)));
    }

    /**
     * @return iterable<string, array{Document|DocumentUrl}>
     */
    public static function pdfInputs(): iterable
    {
        yield 'binary' => [new Document('pdf-bytes', 'application/pdf')];
        yield 'url' => [new DocumentUrl('https://example.com/report.pdf')];
    }

    public function testNormalizeThrowsOnNonPdfDocument()
    {
        $messageBag = new MessageBag(
            Message::ofUser('Summarize this', new Document('some text', 'text/plain')),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Claude Code only supports PDF documents, "text/plain" given.');

        $this->normalize($messageBag);
    }

    public function testNormalizeThrowsOnUnsupportedCustomNormalizedBlock()
    {
        $customContent = new class implements ContentInterface {};
        $customNormalizer = new class($customContent::class) implements NormalizerInterface {
            public function __construct(private readonly string $class)
            {
            }

            /**
             * @return array{type: 'document', data: string}
             */
            public function normalize(mixed $data, ?string $format = null, array $context = []): array
            {
                return ['type' => 'document', 'data' => 'pdf-bytes'];
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return $data instanceof $this->class;
            }

            public function getSupportedTypes(?string $format): array
            {
                return [$this->class => true];
            }
        };

        $contract = Contract::create([new MessageBagNormalizer(), $customNormalizer]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not supported by Claude Code user messages');

        $contract->createRequestPayload(new ClaudeCode('sonnet'), new MessageBag(
            Message::ofUser('Summarize this', $customContent),
        ));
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
