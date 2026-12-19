<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Audio;

use App\Audio\RecordingFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\Component\Filesystem\Filesystem;

final class RecordingFactoryTest extends TestCase
{
    #[DataProvider('provideFormats')]
    public function testRecordingIsStoredWithMatchingExtension(string $format, string $extension)
    {
        $recordingFactory = new RecordingFactory(new Filesystem());
        $audio = $recordingFactory->toFile(new Audio('recorded bytes', $format));

        $this->assertSame('recorded bytes', $audio->asBinary());
        $this->assertStringEndsWith('.'.$extension, (string) $audio->asPath());

        $recordingFactory->removeFiles();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideFormats(): iterable
    {
        yield 'Chrome & Firefox' => ['audio/webm;codecs=opus', 'webm'];
        yield 'Safari' => ['audio/mp4', 'mp4'];
        yield 'Ogg' => ['audio/ogg;codecs=opus', 'ogg'];
    }

    public function testRecordingsAreRemovedAtTheEndOfTheRequest()
    {
        $recordingFactory = new RecordingFactory(new Filesystem());
        $first = (string) $recordingFactory->toFile(new Audio('first', 'audio/webm'))->asPath();
        $second = (string) $recordingFactory->toFile(new Audio('second', 'audio/webm'))->asPath();

        $recordingFactory->removeFiles();

        $this->assertFileDoesNotExist($first);
        $this->assertFileDoesNotExist($second);
    }

    public function testUnsupportedFormatIsRejected()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Recordings in "audio/x-unknown" format are not supported.');

        (new RecordingFactory(new Filesystem()))->toFile(new Audio('recorded bytes', 'audio/x-unknown'));
    }
}
