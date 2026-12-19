<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Audio;

use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Creates an {@see Audio} from a recording of assets/lib/audio_recorder.js, backed by a temporary file until the request ends.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class RecordingFactory
{
    // Whisper picks the decoder by file extension, so it has to match what MediaRecorder produced
    private const EXTENSIONS = [
        'audio/webm' => 'webm',
        'audio/ogg' => 'ogg',
        'audio/mp4' => 'mp4',
        'audio/mpeg' => 'mp3',
        'audio/wav' => 'wav',
    ];

    /**
     * @var list<string>
     */
    private array $paths = [];

    public function __construct(
        private readonly Filesystem $filesystem,
    ) {
    }

    /**
     * @param string $audio  base64 encoded recording
     * @param string $format MIME type of the recording, codec parameters included
     *
     * @throws \InvalidArgumentException if the format is not supported
     */
    public function createAudio(string $audio, string $format): Audio
    {
        $extension = self::EXTENSIONS[strtok($format, ';')] ?? null;
        if (null === $extension) {
            throw new \InvalidArgumentException(\sprintf('Recordings in "%s" format are not supported.', $format));
        }

        $path = $this->filesystem->tempnam(sys_get_temp_dir(), 'recording-', '.'.$extension);
        $this->paths[] = $path;
        $this->filesystem->dumpFile($path, base64_decode($audio, true) ?: '');

        return Audio::fromFile($path);
    }

    // after the profiler, which reads the recordings when it stores the profile on terminate
    #[AsEventListener(KernelEvents::TERMINATE, priority: -2048)]
    public function removeFiles(): void
    {
        $this->filesystem->remove($this->paths);
        $this->paths = [];
    }
}
