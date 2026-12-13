<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\MiniMax\Contract;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\Message\Content\Video;
use Symfony\AI\Platform\Model;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * @author octo-patch
 *
 * @internal
 */
final class VideoNormalizer implements NormalizerInterface
{
    /**
     * @param Video $data
     *
     * @return array{type: 'video_url', video_url: array{url: string}}
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        return ['type' => 'video_url', 'video_url' => ['url' => $data->asDataUrl()]];
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        $model = $context[Contract::CONTEXT_MODEL] ?? null;

        return $data instanceof Video && $model instanceof Model && $model->supports(Capability::INPUT_VIDEO);
    }

    public function getSupportedTypes(?string $format): array
    {
        return [Video::class => false];
    }
}
