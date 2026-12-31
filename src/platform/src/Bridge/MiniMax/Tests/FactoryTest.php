<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\MiniMax\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\MiniMax\Factory;
use Symfony\AI\Platform\Bridge\MiniMax\MiniMax;
use Symfony\AI\Platform\Bridge\MiniMax\ModelCatalog;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Video;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class FactoryTest extends TestCase
{
    public function testM4RoutesMultimodalMessagesWithTheRequestedEffort()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('https://api.minimax.io/v1/chat/completions', $url);
            $body = json_decode($options['body'], true);
            $this->assertSame('MiniMax-M4', $body['model']);
            $this->assertSame('xhigh', $body['reasoning_effort']);
            $this->assertSame([
                ['type' => 'text', 'text' => 'Compare these.'],
                ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,aW1hZ2U=']],
                ['type' => 'video_url', 'video_url' => ['url' => 'data:video/mp4;base64,dmlkZW8=']],
            ], $body['messages'][0]['content']);

            return new JsonMockResponse(['choices' => [['message' => ['content' => 'Different colors.'], 'finish_reason' => 'stop']]]);
        });

        $result = Factory::createPlatform('key', $client)->invoke('MiniMax-M4', new MessageBag(Message::ofUser(
            'Compare these.',
            new Image('image', 'image/png'),
            new Video('video', 'video/mp4'),
        )), [PlatformOptions::PROVIDER_OPTIONS => ['reasoning_effort' => 'xhigh']]);

        $this->assertSame('Different colors.', $result->asText());
    }

    public function testVideoNormalizationRespectsTheModelCapabilities()
    {
        $client = new MockHttpClient(new JsonMockResponse(['choices' => [['message' => ['content' => 'Blue.']]]]));
        $platform = Factory::createPlatform('key', $client, 'https://api.minimax.io/v1', new ModelCatalog([
            'text-only' => ['class' => MiniMax::class, 'capabilities' => [Capability::INPUT_MESSAGES, Capability::OUTPUT_TEXT]],
        ]));
        $messages = new MessageBag(Message::ofUser('Which color?', new Video('video', 'video/mp4')));

        $this->assertSame('Blue.', $platform->invoke('MiniMax-M4', $messages)->asText());

        $this->expectException(NotNormalizableValueException::class);
        $platform->invoke('text-only', $messages);
    }

    public function testTheJobHandleCarriesTheNameTheProviderWasCreatedWith()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['task_id' => '789', 'base_resp' => ['status_code' => 0]]));

        $handle = Factory::createProvider('key', $httpClient, 'https://api.minimax.io/v1', new ModelCatalog(), null, null, 'minimax-eu')
            ->invoke('MiniMax-Hailuo-02', 'A cat playing piano')
            ->asJob();

        $this->assertSame('789', $handle->getId());
        $this->assertSame('minimax-eu', $handle->getProvider());
    }
}
