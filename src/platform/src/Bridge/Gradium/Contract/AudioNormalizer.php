<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Gradium\Contract;

use Symfony\AI\Platform\Bridge\Gradium\Gradium;
use Symfony\AI\Platform\Contract\Normalizer\ModelContractNormalizer;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Model;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class AudioNormalizer extends ModelContractNormalizer
{
    /**
     * @param Audio $data
     *
     * @return array{input_audio: array{data: string|null, path: string|null, format: string}}
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        $path = $data->asPath();

        // the client streams files from disk, so their content is only loaded when there is no path
        return [
            'input_audio' => [
                'data' => null === $path ? $data->asBase64() : null,
                'path' => $path,
                'format' => $data->getFormat(),
            ],
        ];
    }

    protected function supportedDataClass(): string
    {
        return Audio::class;
    }

    protected function supportsModel(Model $model): bool
    {
        return $model instanceof Gradium;
    }
}
