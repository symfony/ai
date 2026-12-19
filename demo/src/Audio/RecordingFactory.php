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
 * Writes a recording of assets/lib/audio_recorder.js to a temporary file for speech-to-text, removed when the request ends.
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
     * @throws \InvalidArgumentException if the format is not supported
     */
    public function toFile(Audio $recording): Audio
    {
        $extension = self::EXTENSIONS[strtok($recording->getFormat(), ';')] ?? null;
        if (null === $extension) {
            throw new \InvalidArgumentException(\sprintf('Recordings in "%s" format are not supported.', $recording->getFormat()));
        }

        $path = $this->filesystem->tempnam(sys_get_temp_dir(), 'recording-', '.'.$extension);
        $this->paths[] = $path;
        $this->filesystem->dumpFile($path, $recording->asBinary());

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
