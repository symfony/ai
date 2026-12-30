<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\OpenRouter\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Bridge\Generic\EmbeddingsModel;
use Symfony\AI\Platform\Bridge\OpenRouter\DecisionModel;
use Symfony\AI\Platform\Bridge\OpenRouter\ModelApiCatalog;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class ModelApiCatalogTest extends TestCase
{
    public function testGetModelLoadsFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'anthropic/claude-3-opus',
                        'architecture' => [
                            'input_modalities' => ['text', 'image'],
                            'output_modalities' => ['text'],
                        ],
                    ],
                ],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
        ]);

        $catalog = new ModelApiCatalog($httpClient);
        $model = $catalog->getModel('anthropic/claude-3-opus');

        $this->assertSame('anthropic/claude-3-opus', $model->getName());
        $this->assertContains(Capability::INPUT_TEXT, $model->getCapabilities());
        $this->assertContains(Capability::INPUT_IMAGE, $model->getCapabilities());
        $this->assertContains(Capability::OUTPUT_TEXT, $model->getCapabilities());
        $this->assertSame(3, $httpClient->getRequestsCount());
    }

    public function testGetModelsLoadsFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'openai/gpt-4',
                        'architecture' => [
                            'input_modalities' => ['text'],
                            'output_modalities' => ['text'],
                        ],
                    ],
                    [
                        'id' => 'google/gemini-pro-vision',
                        'architecture' => [
                            'input_modalities' => ['text', 'image'],
                            'output_modalities' => ['text'],
                        ],
                    ],
                ],
            ]),
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'openai/text-embedding-ada-002',
                    ],
                ],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
        ]);

        $catalog = new ModelApiCatalog($httpClient);
        $models = $catalog->getModels();

        // Should include base models (openrouter/auto, @preset) + API models + embeddings
        $this->assertArrayHasKey('openrouter/auto', $models);
        $this->assertArrayHasKey('openrouter/free', $models);
        $this->assertArrayHasKey('@preset', $models);
        $this->assertArrayHasKey('openai/gpt-4', $models);
        $this->assertArrayHasKey('google/gemini-pro-vision', $models);
        $this->assertArrayHasKey('openai/text-embedding-ada-002', $models);

        $this->assertSame(CompletionsModel::class, $models['openai/gpt-4']['class']);
        $this->assertSame(CompletionsModel::class, $models['google/gemini-pro-vision']['class']);
        $this->assertSame(EmbeddingsModel::class, $models['openai/text-embedding-ada-002']['class']);

        $this->assertSame(3, $httpClient->getRequestsCount());
    }

    public function testModelsAreOnlyLoadedOnce()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'test/model',
                        'architecture' => [
                            'input_modalities' => ['text'],
                            'output_modalities' => ['text'],
                        ],
                    ],
                ],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
        ]);

        $catalog = new ModelApiCatalog($httpClient);

        // Call getModels twice
        $catalog->getModels();
        $catalog->getModels();

        // Should only make 3 API calls total (models + embeddings + decisions), not 6
        $this->assertSame(3, $httpClient->getRequestsCount());
    }

    public function testGetModelWithAudioInputModality()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'openai/whisper',
                        'architecture' => [
                            'input_modalities' => ['audio'],
                            'output_modalities' => ['text'],
                        ],
                    ],
                ],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
        ]);

        $catalog = new ModelApiCatalog($httpClient);
        $model = $catalog->getModel('openai/whisper');

        $this->assertContains(Capability::INPUT_AUDIO, $model->getCapabilities());
        $this->assertContains(Capability::OUTPUT_TEXT, $model->getCapabilities());
    }

    public function testGetModelWithFileInputModality()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'anthropic/claude-pdf',
                        'architecture' => [
                            'input_modalities' => ['text', 'file'],
                            'output_modalities' => ['text'],
                        ],
                    ],
                ],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
        ]);

        $catalog = new ModelApiCatalog($httpClient);
        $model = $catalog->getModel('anthropic/claude-pdf');

        $this->assertContains(Capability::INPUT_TEXT, $model->getCapabilities());
        $this->assertContains(Capability::INPUT_PDF, $model->getCapabilities());
        $this->assertContains(Capability::OUTPUT_TEXT, $model->getCapabilities());
    }

    public function testGetModelWithVideoInputModality()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'google/gemini-video',
                        'architecture' => [
                            'input_modalities' => ['text', 'video'],
                            'output_modalities' => ['text'],
                        ],
                    ],
                ],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
        ]);

        $catalog = new ModelApiCatalog($httpClient);
        $model = $catalog->getModel('google/gemini-video');

        $this->assertContains(Capability::INPUT_TEXT, $model->getCapabilities());
        $this->assertContains(Capability::INPUT_VIDEO, $model->getCapabilities());
        $this->assertContains(Capability::OUTPUT_TEXT, $model->getCapabilities());
    }

    public function testGetModelWithImageOutputModality()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'openai/dall-e',
                        'architecture' => [
                            'input_modalities' => ['text'],
                            'output_modalities' => ['image'],
                        ],
                    ],
                ],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
        ]);

        $catalog = new ModelApiCatalog($httpClient);
        $model = $catalog->getModel('openai/dall-e');

        $this->assertContains(Capability::INPUT_TEXT, $model->getCapabilities());
        $this->assertContains(Capability::OUTPUT_IMAGE, $model->getCapabilities());
    }

    public function testGetModelWithVideoOutputModality()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'google/gemini-omni-1.2-flash',
                        'architecture' => [
                            'input_modalities' => ['text'],
                            'output_modalities' => ['text', 'video'],
                        ],
                    ],
                ],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
        ]);

        $catalog = new ModelApiCatalog($httpClient);
        $model = $catalog->getModel('google/gemini-omni-1.2-flash');

        $this->assertContains(Capability::OUTPUT_TEXT, $model->getCapabilities());
        $this->assertContains(Capability::OUTPUT_VIDEO, $model->getCapabilities());
    }

    public function testPresetModelStillWorksWithApiCatalog()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
        ]);

        $catalog = new ModelApiCatalog($httpClient);
        $model = $catalog->getModel('@preset/my-preset');

        $this->assertSame('@preset/my-preset', $model->getName());
        $this->assertSame(Capability::cases(), $model->getCapabilities());
    }

    public function testItUsesTheConfiguredBaseUrl()
    {
        $modelsResponse = new JsonMockResponse([
            'data' => [
                [
                    'id' => 'anthropic/claude-3-opus',
                    'architecture' => [
                        'input_modalities' => ['text'],
                        'output_modalities' => ['text'],
                    ],
                ],
            ],
        ]);
        $embeddingsResponse = new JsonMockResponse([
            'data' => [],
        ]);
        $decisionsResponse = new JsonMockResponse([
            'data' => [],
        ]);

        $httpClient = new MockHttpClient([$modelsResponse, $embeddingsResponse, $decisionsResponse]);

        $catalog = new ModelApiCatalog($httpClient, 'https://gateway.internal/api/');
        $catalog->getModels();

        $this->assertSame(3, $httpClient->getRequestsCount());
        $this->assertSame('https://gateway.internal/api/v1/models', $modelsResponse->getRequestUrl());
        $this->assertSame('https://gateway.internal/api/v1/embeddings/models', $embeddingsResponse->getRequestUrl());
        $this->assertSame('https://gateway.internal/api/v1/models?output_modalities=decisions', $decisionsResponse->getRequestUrl());
    }

    public function testAutoRouterModelStillWorksWithApiCatalog()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
        ]);

        $catalog = new ModelApiCatalog($httpClient);
        $model = $catalog->getModel('openrouter/auto');

        $this->assertSame('openrouter/auto', $model->getName());
        $this->assertSame(Capability::cases(), $model->getCapabilities());
    }

    public function testGetModelLoadsDecisionModelsFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [],
            ]),
            new JsonMockResponse([
                'data' => [],
            ]),
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'typesafe/jev-1.13',
                        'architecture' => [
                            'input_modalities' => ['text', 'image'],
                            'output_modalities' => ['decisions'],
                        ],
                    ],
                ],
            ]),
        ]);

        $catalog = new ModelApiCatalog($httpClient);
        $model = $catalog->getModel('typesafe/jev-1.13');

        $this->assertInstanceOf(DecisionModel::class, $model);
        $this->assertSame('typesafe/jev-1.13', $model->getName());
        $this->assertSame([Capability::DECISION, Capability::INPUT_TEXT], $model->getCapabilities());
    }

    public function testUnreachableApiThrowsTransportExceptionAndCanBeRetried()
    {
        $httpClient = new MockHttpClient([
            new MockResponse('', ['error' => 'Connection refused']),
            new JsonMockResponse(['data' => []]),
            new JsonMockResponse(['data' => [['id' => 'acme/embed']]]),
            new JsonMockResponse(['data' => []]),
        ]);
        $catalog = new ModelApiCatalog($httpClient);

        try {
            $catalog->getModels();
            $this->fail('Expected TransportException to be thrown.');
        } catch (TransportException $exception) {
            $this->assertSame('Cannot connect to the OpenRouter API: "Connection refused".', $exception->getMessage());
        }

        $this->assertArrayHasKey('acme/embed', $catalog->getModels());
    }

    public function testMalformedResponseThrowsRuntimeException()
    {
        $catalog = new ModelApiCatalog(new MockHttpClient(new MockResponse('<html>'), 'https://example.com'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The OpenRouter API returned a malformed response.');

        $catalog->getModels();
    }

    public function testErrorStatusThrowsRuntimeException()
    {
        $catalog = new ModelApiCatalog(new MockHttpClient(new MockResponse('', ['http_code' => 503]), 'https://example.com'));

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('Cannot retrieve models from the OpenRouter API');

        $catalog->getModels();
    }
}
