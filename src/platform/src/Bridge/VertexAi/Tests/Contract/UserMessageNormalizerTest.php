<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\VertexAi\Tests\Contract;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\VertexAi\Contract\UserMessageNormalizer;
use Symfony\AI\Platform\Bridge\VertexAi\Gemini\Model;
use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\DocumentUrl;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\ImageUrl;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\UserMessage;

final class UserMessageNormalizerTest extends TestCase
{
    public function testSupportsNormalization()
    {
        $normalizer = new UserMessageNormalizer();

        $this->assertTrue($normalizer->supportsNormalization(new UserMessage(new Text('Hello')), null, [
            Contract::CONTEXT_MODEL => new Model('gemini-2.5-pro'),
        ]));
        $this->assertFalse($normalizer->supportsNormalization('not a user message'));
    }

    public function testGetSupportedTypes()
    {
        $normalizer = new UserMessageNormalizer();

        $this->assertSame([UserMessage::class => true], $normalizer->getSupportedTypes(null));
    }

    public function testNormalizeTextContent()
    {
        $normalizer = new UserMessageNormalizer();
        $message = new UserMessage(new Text('Write a story about a magic backpack.'));

        $normalized = $normalizer->normalize($message);

        $this->assertSame([['text' => 'Write a story about a magic backpack.']], $normalized);
    }

    /**
     * @return iterable<string, array{0: File, 1: string, 2: string}>
     */
    public static function binaryContentProvider(): iterable
    {
        yield 'image' => [Image::fromFile(\dirname(__DIR__).'/Fixtures/image.jpg'), 'image/jpeg', '/9j/'];
        yield 'document' => [Document::fromFile(\dirname(__DIR__).'/Fixtures/document.pdf'), 'application/pdf', 'JVBE'];
        yield 'audio' => [Audio::fromFile(\dirname(__DIR__).'/Fixtures/audio.mp3'), 'audio/mpeg', 'SUQz'];
    }

    #[DataProvider('binaryContentProvider')]
    public function testNormalizeBinaryContent(File $content, string $expectedMimeType, string $expectedPrefix)
    {
        $normalizer = new UserMessageNormalizer();
        $message = new UserMessage(new Text('Tell me about this instrument'), $content);

        $normalized = $normalizer->normalize($message);

        $this->assertCount(2, $normalized);
        $this->assertSame(['text' => 'Tell me about this instrument'], $normalized[0]);
        $this->assertArrayHasKey('inlineData', $normalized[1]);
        $this->assertSame($expectedMimeType, $normalized[1]['inlineData']['mimeType']);
        $this->assertNotEmpty($normalized[1]['inlineData']['data']);

        $this->assertStringStartsWith($expectedPrefix, $normalized[1]['inlineData']['data']);
    }

    /**
     * @return iterable<string, array{0: ContentInterface, 1: string, 2: string}>
     */
    public static function urlContentProvider(): iterable
    {
        yield 'image url' => [new ImageUrl('https://example.com/image.PNG'), 'image/png', 'https://example.com/image.PNG'];
        yield 'document url with query' => [new DocumentUrl('https://example.com/report.pdf?token=abc'), 'application/pdf', 'https://example.com/report.pdf?token=abc'];
        yield 'cloud storage video' => [new DocumentUrl('gs://bucket/videos/clip.mp4'), 'video/mp4', 'gs://bucket/videos/clip.mp4'];
    }

    #[DataProvider('urlContentProvider')]
    public function testNormalizeUrlContent(ContentInterface $content, string $expectedMimeType, string $expectedUri)
    {
        $normalizer = new UserMessageNormalizer();
        $message = new UserMessage(new Text('Describe this file'), $content);

        $normalized = $normalizer->normalize($message);

        $this->assertSame([
            ['text' => 'Describe this file'],
            ['fileData' => ['mimeType' => $expectedMimeType, 'fileUri' => $expectedUri]],
        ], $normalized);
    }

    public function testNormalizeUrlContentWithUnknownExtensionThrows()
    {
        $normalizer = new UserMessageNormalizer();
        $message = new UserMessage(new DocumentUrl('https://example.com/download'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot guess the MIME type of "https://example.com/download"');

        $normalizer->normalize($message);
    }
}
