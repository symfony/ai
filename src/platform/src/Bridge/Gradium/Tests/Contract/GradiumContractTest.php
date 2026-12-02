<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Gradium\Tests\Contract;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Gradium\Contract\GradiumContract;
use Symfony\AI\Platform\Bridge\Gradium\Gradium;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class GradiumContractTest extends TestCase
{
    public function testNormalizesAudioFromMemory()
    {
        $payload = GradiumContract::create()->createRequestPayload(
            new Gradium('default', [Capability::SPEECH_TO_TEXT]),
            new Audio('bytes', 'audio/wav'),
        );

        $this->assertSame([
            'input_audio' => [
                'data' => base64_encode('bytes'),
                'path' => null,
                'format' => 'audio/wav',
            ],
        ], $payload);
    }

    public function testNormalizesAudioFromFileWithoutLoadingIt()
    {
        $payload = GradiumContract::create()->createRequestPayload(
            new Gradium('default', [Capability::SPEECH_TO_TEXT]),
            new Audio(static fn (): string => throw new \LogicException('The audio must not be loaded.'), 'audio/ogg', '/tmp/audio.ogg'),
        );

        $this->assertSame([
            'input_audio' => [
                'data' => null,
                'path' => '/tmp/audio.ogg',
                'format' => 'audio/ogg',
            ],
        ], $payload);
    }

    public function testNormalizesText()
    {
        $payload = GradiumContract::create()->createRequestPayload(
            new Gradium('default', [Capability::TEXT_TO_SPEECH]),
            new Text('Hello world'),
        );

        $this->assertSame(['type' => 'text', 'text' => 'Hello world'], $payload);
    }

    public function testCreateAcceptsExtraNormalizers()
    {
        $custom = new class implements NormalizerInterface {
            public function normalize(mixed $data, ?string $format = null, array $context = []): array
            {
                return ['custom' => true];
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return $data instanceof \stdClass;
            }

            public function getSupportedTypes(?string $format): array
            {
                return [\stdClass::class => true];
            }
        };

        $payload = GradiumContract::create([$custom])->createRequestPayload(new Gradium('default'), new \stdClass());

        $this->assertSame(['custom' => true], $payload);
    }
}
