<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Codex\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Codex\Codex;
use Symfony\AI\Platform\Bridge\Codex\Contract\MessageBagNormalizer;
use Symfony\AI\Platform\Bridge\Codex\ModelCatalog;
use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\MissingModelSupportException;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\ImageUrl;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class MessageBagNormalizerTest extends TestCase
{
    public function testSupportsCodexModel()
    {
        $normalizer = new MessageBagNormalizer();

        $this->assertTrue($normalizer->supportsNormalization(
            new MessageBag(),
            null,
            [Contract::CONTEXT_MODEL => new Codex('gpt-5-codex')],
        ));
    }

    public function testDoesNotSupportOtherModels()
    {
        $normalizer = new MessageBagNormalizer();

        $this->assertFalse($normalizer->supportsNormalization(
            new MessageBag(),
            null,
            [Contract::CONTEXT_MODEL => new Model('sonnet')],
        ));
    }

    public function testDoesNotSupportNonMessageBag()
    {
        $normalizer = new MessageBagNormalizer();

        $this->assertFalse($normalizer->supportsNormalization(
            'not a message bag',
            null,
            [Contract::CONTEXT_MODEL => new Codex('gpt-5-codex')],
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
        $this->assertArrayNotHasKey('images', $result);
    }

    public function testNormalizeExtractsLocalImagePath()
    {
        $imagePath = \dirname(__DIR__, 6).'/fixtures/image.jpg';
        $messageBag = new MessageBag(
            Message::ofUser('What is in this image?', Image::fromFile($imagePath)),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame('What is in this image?', $result['prompt']);
        $this->assertSame([['path' => realpath($imagePath)]], $result['images']);
    }

    public function testNormalizeResolvesRelativeLocalImagePath()
    {
        $fixturesDir = \dirname(__DIR__, 6).'/fixtures';
        $previousCwd = getcwd();
        $this->assertIsString($previousCwd);
        chdir($fixturesDir);

        try {
            $messageBag = new MessageBag(
                Message::ofUser('What is in this image?', Image::fromFile('image.jpg')),
            );

            $result = $this->normalize($messageBag);
        } finally {
            chdir($previousCwd);
        }

        $this->assertSame([['path' => realpath($fixturesDir.'/image.jpg')]], $result['images']);
    }

    public function testNormalizeFallsBackToImageDataWhenOriginalFileIsMissing()
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'symfony_ai_codex_missing_');
        $this->assertIsString($tempFile);
        file_put_contents($tempFile, "\x89PNG\r\n\x1a\nfake");

        $image = unserialize(serialize(Image::fromFile($tempFile)));
        unlink($tempFile);

        $this->assertInstanceOf(Image::class, $image);

        $result = $this->normalize(new MessageBag(Message::ofUser('Describe this', $image)));

        $this->assertSame([
            ['data' => base64_encode("\x89PNG\r\n\x1a\nfake"), 'format' => $image->getFormat()],
        ], $result['images']);
    }

    public function testNormalizeThrowsOnImageForTextOnlyModel()
    {
        $model = (new ModelCatalog())->getModel('gpt-5.3-codex-spark');
        $contract = Contract::create([new MessageBagNormalizer()]);

        $this->expectException(MissingModelSupportException::class);
        $this->expectExceptionMessage('does not support "image input"');

        $contract->createRequestPayload($model, new MessageBag(
            Message::ofUser('What is in this image?', new Image('png-bytes', 'image/png')),
        ));
    }

    public function testNormalizeThrowsOnUnsupportedDocumentContent()
    {
        $messageBag = new MessageBag(
            Message::ofUser('Summarize this', new Document('pdf-bytes', 'application/pdf')),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not supported by Codex user messages');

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
        $this->expectExceptionMessage('is not supported by Codex user messages');

        $contract->createRequestPayload(new Codex('gpt-5.4'), new MessageBag(
            Message::ofUser('Summarize this', $customContent),
        ));
    }

    public function testNormalizeExtractsBinaryImageData()
    {
        $messageBag = new MessageBag(
            Message::ofUser('What is in this image?', new Image('png-bytes', 'image/png')),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame('What is in this image?', $result['prompt']);
        $this->assertSame([
            ['data' => base64_encode('png-bytes'), 'format' => 'image/png'],
        ], $result['images']);
    }

    public function testNormalizeHandlesImageOnlyUserMessage()
    {
        $messageBag = new MessageBag(
            Message::ofUser(new Image('png-bytes', 'image/png')),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame('', $result['prompt']);
        $this->assertSame([
            ['data' => base64_encode('png-bytes'), 'format' => 'image/png'],
        ], $result['images']);
    }

    public function testNormalizeIgnoresImagesAndAudioFromEarlierTurns()
    {
        $messageBag = new MessageBag(
            Message::ofUser('Old turn', new Image('old-bytes', 'image/png'), new Audio('audio-bytes', 'audio/mpeg')),
            Message::ofAssistant('Old answer'),
            Message::ofUser('Follow-up question'),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame('Follow-up question', $result['prompt']);
        $this->assertArrayNotHasKey('images', $result);
    }

    public function testNormalizeIncludesImagesFromLastUserMessageWhenBagEndsWithAssistantMessage()
    {
        $messageBag = new MessageBag(
            Message::ofUser('Describe', new Image('png-bytes', 'image/png')),
            Message::ofAssistant('Answer'),
        );

        $result = $this->normalize($messageBag);

        $this->assertSame('Describe', $result['prompt']);
        $this->assertCount(1, $result['images']);
    }

    public function testNormalizeThrowsOnImageUrl()
    {
        $messageBag = new MessageBag(
            Message::ofUser('Describe this', new ImageUrl('https://example.com/cat.png')),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not support image URLs');

        $this->normalize($messageBag);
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

    /**
     * @return array<string, mixed>
     */
    private function normalize(MessageBag $messageBag): array
    {
        $contract = Contract::create([new MessageBagNormalizer()]);
        $model = new Codex('gpt-5-codex');

        return $contract->createRequestPayload($model, $messageBag);
    }
}
