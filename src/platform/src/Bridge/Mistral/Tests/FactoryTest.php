<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Mistral\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Mistral\Batch\JobClient;
use Symfony\AI\Platform\Bridge\Mistral\Factory;
use Symfony\AI\Platform\Bridge\Mistral\ModelCatalog;
use Symfony\AI\Platform\Job\JobHandle;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Anthony Hacart <anthony.hacart@gmail.com>
 */
final class FactoryTest extends TestCase
{
    public function testABatchInvocationUploadsOneRequestPerInputAndHandsOutAJobHandle()
    {
        $upload = '';
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$upload): MockResponse {
            if (!str_contains($url, '/v1/files')) {
                return new JsonMockResponse(['id' => '2ef2b184', 'endpoint' => '/v1/chat/completions', 'status' => 'QUEUED']);
            }

            while ('' !== $chunk = $options['body'](8192)) {
                $upload .= $chunk;
            }

            return new JsonMockResponse(['id' => '2708037b']);
        });

        $handle = Factory::createPlatform('test-api-key', $httpClient, new ModelCatalog(), null, null, 'mistral-eu')
            ->invoke('mistral-small-latest', [
                'capital-fr' => new MessageBag(Message::forSystem('Answer in one word.'), Message::ofUser('What is the capital of France?')),
                'capital-de' => new MessageBag(Message::ofUser('What is the capital of Germany?')),
            ], ['max_output_tokens' => 50, PlatformOptions::PROVIDER_OPTIONS => ['batch' => true]])
            ->asJob();

        $this->assertSame('2ef2b184', $handle->getId());
        $this->assertSame('mistral-eu', $handle->getProvider());
        $this->assertSame(JobClient::KIND, $handle->get('kind'));

        $this->assertStringContainsString('{"custom_id":"capital-fr","body":{"max_tokens":50,"messages":[{"role":"system","content":"Answer in one word."},{"role":"user","content":"What is the capital of France?"}],"model":"mistral-small-latest"}}', $upload);
        $this->assertStringContainsString('{"custom_id":"capital-de","body":{"max_tokens":50,"messages":[{"role":"user","content":"What is the capital of Germany?"}],"model":"mistral-small-latest"}}', $upload);
    }

    public function testTheJobClientResolvesTheHandlesThisBridgeHandsOut()
    {
        $handle = new JobHandle('2ef2b184', ['kind' => JobClient::KIND], 'mistral');

        $this->assertTrue(Factory::createJobClient('test-api-key')->supports($handle));
    }
}
