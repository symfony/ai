<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Decart\Tests\Contract;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Decart\Contract\DecartContract;
use Symfony\AI\Platform\Bridge\Decart\Decart;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Video;

final class DecartContractTest extends TestCase
{
    public function testItCanCreatePayloadWithImage()
    {
        $image = Image::fromFile(\dirname(__DIR__, 7).'/fixtures/image.jpg');

        $contract = DecartContract::create();

        $payload = $contract->createRequestPayload(new Decart('lucy-pro-i2i'), $image);

        $this->assertIsArray($payload);
        $this->assertSame('input_image', $payload['type']);
        $this->assertSame($image->asBase64(), $payload['input_image']['data']);
        $this->assertSame($image->asPath(), $payload['input_image']['path']);
        $this->assertIsResource($payload['input_image']['file']);
        $this->assertSame('jpg', $payload['input_image']['format']);
    }

    public function testItCanCreatePayloadWithVideo()
    {
        $image = Video::fromFile(\dirname(__DIR__, 7).'/fixtures/ocean.mp4');

        $contract = DecartContract::create();

        $payload = $contract->createRequestPayload(new Decart('lucy-pro-v2v'), $image);

        $this->assertIsArray($payload);
        $this->assertSame('input_video', $payload['type']);
        $this->assertSame($image->asBase64(), $payload['input_video']['data']);
        $this->assertSame($image->asPath(), $payload['input_video']['path']);
        $this->assertIsResource($payload['input_video']['file']);
        $this->assertSame('video/mp4', $payload['input_video']['format']);
    }
}
