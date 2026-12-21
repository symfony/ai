<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Venice\Contract;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Model;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 *
 * @phpstan-type AudioData array{
 *     type: 'input_audio',
 *     input_audio: array{
 *         data: string,
 *         path: string|null,
 *         file?: resource|false|null,
 *         format: 'mp3'|'wav'|string,
 *     }
 * }
 */
final class AudioNormalizer implements NormalizerInterface
{
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof Audio;
    }

    public function getSupportedTypes(?string $format): array
    {
        return [
            Audio::class => true,
        ];
    }

    /**
     * @param Audio $data
     *
     * @return AudioData
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        $normalized = [
            'type' => 'input_audio',
            'input_audio' => [
                'data' => $data->asBase64(),
                'path' => $data->asPath(),
                'format' => match ($data->getFormat()) {
                    'audio/mpeg' => 'mp3',
                    'audio/wav' => 'wav',
                    default => $data->getFormat(),
                },
            ],
        ];

        // Only the transcription endpoint uploads the file, completions send the audio as JSON
        $model = $context[Contract::CONTEXT_MODEL] ?? null;
        if ($model instanceof Model && $model->supports(Capability::SPEECH_TO_TEXT)) {
            $normalized['input_audio']['file'] = null !== $data->asPath() ? $data->asResource() : null;
        }

        return $normalized;
    }
}
