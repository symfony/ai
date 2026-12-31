<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Venice\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Venice\ModelCatalog;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ModelCatalogTest extends TestCase
{
    public function testModelCatalogCannotReturnModelFromApiWhenUndefined()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse(['data' => []]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $this->expectException(ModelNotFoundException::class);
        $this->expectExceptionMessage('Model "foo" not found in "Symfony\\AI\\Platform\\Bridge\\Venice\\ModelCatalog".');
        $modelCatalog->getModel('foo');
    }

    public function testModelCatalogListsAModelOfAnUnsupportedTypeWithoutCapabilities()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'llama-3.2-3b',
                        'model_spec' => [
                            'capabilities' => [
                                'optimizedForCode' => true,
                                'quantization' => 'fp16',
                                'supportsFunctionCalling' => true,
                                'supportsReasoning' => false,
                                'supportsVision' => false,
                                'supportsWebSearch' => true,
                            ],
                        ],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'text',
                    ],
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'foo',
                        'model_spec' => [],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'unsupported_type',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('foo');

        $this->assertSame('foo', $model->getName());
        $this->assertSame([], $model->getCapabilities());
    }

    public function testModelCatalogCanReturnAsrModelFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'nvidia/parakeet-tdt-0.6b-v3',
                        'model_spec' => [
                            'pricing' => [
                                'per_audio_second' => [
                                    'usd' => 0.0001,
                                    'diem' => 0.0001,
                                ],
                            ],
                        ],
                        'name' => 'Parakeet ASR',
                        'modelSource' => 'https://huggingface.co/nvidia/parakeet-tdt-0.6b-v3',
                        'offline' => false,
                        'privacy' => 'private',
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'asr',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('nvidia/parakeet-tdt-0.6b-v3');

        $this->assertSame('nvidia/parakeet-tdt-0.6b-v3', $model->getName());
        $this->assertSame([
            Capability::SPEECH_TO_TEXT,
            Capability::INPUT_AUDIO,
            Capability::OUTPUT_TEXT,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnEmbeddingModelFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'text-embedding-bge-m3',
                        'model_spec' => [
                            'pricing' => [
                                'input' => [
                                    'usd' => 0.15,
                                    'diem' => 0.15,
                                ],
                                'output' => [
                                    'usd' => 0.6,
                                    'diem' => 0.6,
                                ],
                            ],
                        ],
                        'name' => 'BGE-3',
                        'modelSource' => 'https://huggingface.co/BAAI/bge-m3',
                        'offline' => false,
                        'privacy' => 'private',
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'embedding',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('text-embedding-bge-m3');

        $this->assertSame('text-embedding-bge-m3', $model->getName());
        $this->assertSame([
            Capability::EMBEDDINGS,
            Capability::INPUT_TEXT,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnImageModelFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'fluently-xl',
                        'model_spec' => [
                            'pricing' => [
                                'per_image' => [
                                    'usd' => 0.04,
                                    'diem' => 0.04,
                                ],
                            ],
                        ],
                        'name' => 'Fluently XL',
                        'offline' => false,
                        'privacy' => 'private',
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'image',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('fluently-xl');

        $this->assertSame('fluently-xl', $model->getName());
        $this->assertSame([
            Capability::TEXT_TO_IMAGE,
            Capability::INPUT_TEXT,
            Capability::OUTPUT_IMAGE,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnPlainTextModelFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'venice-uncensored',
                        'model_spec' => [
                            'capabilities' => [
                                'supportsFunctionCalling' => false,
                                'supportsReasoning' => false,
                                'supportsVision' => false,
                                'supportsAudioInput' => false,
                                'supportsVideoInput' => false,
                            ],
                        ],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'text',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('venice-uncensored');

        $this->assertSame('venice-uncensored', $model->getName());
        $this->assertSame([
            Capability::INPUT_TEXT,
            Capability::INPUT_MESSAGES,
            Capability::OUTPUT_TEXT,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnTextModelWithFunctionCallingFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'mistral-small-3-2-24b-instruct',
                        'model_spec' => [
                            'capabilities' => [
                                'supportsFunctionCalling' => true,
                                'supportsReasoning' => false,
                                'supportsVision' => false,
                                'supportsAudioInput' => false,
                                'supportsVideoInput' => false,
                            ],
                        ],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'text',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('mistral-small-3-2-24b-instruct');

        $this->assertSame('mistral-small-3-2-24b-instruct', $model->getName());
        $this->assertSame([
            Capability::INPUT_TEXT,
            Capability::INPUT_MESSAGES,
            Capability::OUTPUT_TEXT,
            Capability::TOOL_CALLING,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnTextModelWithReasoningFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'aion-labs.aion-2-0',
                        'model_spec' => [
                            'capabilities' => [
                                'supportsFunctionCalling' => false,
                                'supportsReasoning' => true,
                                'supportsVision' => false,
                                'supportsAudioInput' => false,
                                'supportsVideoInput' => false,
                            ],
                        ],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'text',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('aion-labs.aion-2-0');

        $this->assertSame('aion-labs.aion-2-0', $model->getName());
        $this->assertSame([
            Capability::INPUT_TEXT,
            Capability::INPUT_MESSAGES,
            Capability::OUTPUT_TEXT,
            Capability::THINKING,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnTextModelWithFunctionCallingAndReasoningFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'deepseek-v3.2',
                        'model_spec' => [
                            'capabilities' => [
                                'supportsFunctionCalling' => true,
                                'supportsReasoning' => true,
                                'supportsVision' => false,
                                'supportsAudioInput' => false,
                                'supportsVideoInput' => false,
                            ],
                        ],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'text',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('deepseek-v3.2');

        $this->assertSame('deepseek-v3.2', $model->getName());
        $this->assertSame([
            Capability::INPUT_TEXT,
            Capability::INPUT_MESSAGES,
            Capability::OUTPUT_TEXT,
            Capability::TOOL_CALLING,
            Capability::THINKING,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnTextModelWithFunctionCallingAndVisionFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'google-gemma-3-27b-it',
                        'model_spec' => [
                            'capabilities' => [
                                'supportsFunctionCalling' => true,
                                'supportsReasoning' => false,
                                'supportsVision' => true,
                                'supportsAudioInput' => false,
                                'supportsVideoInput' => false,
                            ],
                        ],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'text',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('google-gemma-3-27b-it');

        $this->assertSame('google-gemma-3-27b-it', $model->getName());
        $this->assertSame([
            Capability::INPUT_TEXT,
            Capability::INPUT_MESSAGES,
            Capability::OUTPUT_TEXT,
            Capability::TOOL_CALLING,
            Capability::INPUT_IMAGE,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnTextModelWithVisionFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'e2ee-qwen3-vl-30b-a3b-p',
                        'model_spec' => [
                            'capabilities' => [
                                'supportsFunctionCalling' => false,
                                'supportsReasoning' => false,
                                'supportsVision' => true,
                                'supportsAudioInput' => false,
                                'supportsVideoInput' => false,
                            ],
                        ],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'text',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('e2ee-qwen3-vl-30b-a3b-p');

        $this->assertSame('e2ee-qwen3-vl-30b-a3b-p', $model->getName());
        $this->assertSame([
            Capability::INPUT_TEXT,
            Capability::INPUT_MESSAGES,
            Capability::OUTPUT_TEXT,
            Capability::INPUT_IMAGE,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnTextModelWithReasoningAndVisionFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'grok-4-20-multi-agent-beta',
                        'model_spec' => [
                            'capabilities' => [
                                'supportsFunctionCalling' => false,
                                'supportsReasoning' => true,
                                'supportsVision' => true,
                                'supportsAudioInput' => false,
                                'supportsVideoInput' => false,
                            ],
                        ],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'text',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('grok-4-20-multi-agent-beta');

        $this->assertSame('grok-4-20-multi-agent-beta', $model->getName());
        $this->assertSame([
            Capability::INPUT_TEXT,
            Capability::INPUT_MESSAGES,
            Capability::OUTPUT_TEXT,
            Capability::THINKING,
            Capability::INPUT_IMAGE,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnTextModelWithFunctionCallingReasoningAndVisionFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'claude-opus-4-6',
                        'model_spec' => [
                            'capabilities' => [
                                'supportsFunctionCalling' => true,
                                'supportsReasoning' => true,
                                'supportsVision' => true,
                                'supportsAudioInput' => false,
                                'supportsVideoInput' => false,
                            ],
                        ],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'text',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('claude-opus-4-6');

        $this->assertSame('claude-opus-4-6', $model->getName());
        $this->assertSame([
            Capability::INPUT_TEXT,
            Capability::INPUT_MESSAGES,
            Capability::OUTPUT_TEXT,
            Capability::TOOL_CALLING,
            Capability::THINKING,
            Capability::INPUT_IMAGE,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnTextModelWithFunctionCallingReasoningVisionAndVideoFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'qwen3-5-35b-a3b',
                        'model_spec' => [
                            'capabilities' => [
                                'supportsFunctionCalling' => true,
                                'supportsReasoning' => true,
                                'supportsVision' => true,
                                'supportsAudioInput' => false,
                                'supportsVideoInput' => true,
                            ],
                        ],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'text',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('qwen3-5-35b-a3b');

        $this->assertSame('qwen3-5-35b-a3b', $model->getName());
        $this->assertSame([
            Capability::INPUT_TEXT,
            Capability::INPUT_MESSAGES,
            Capability::OUTPUT_TEXT,
            Capability::TOOL_CALLING,
            Capability::THINKING,
            Capability::INPUT_IMAGE,
            Capability::INPUT_VIDEO,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnTextModelWithAllCapabilitiesFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'gemini-3-1-pro-preview',
                        'model_spec' => [
                            'capabilities' => [
                                'supportsFunctionCalling' => true,
                                'supportsReasoning' => true,
                                'supportsVision' => true,
                                'supportsAudioInput' => true,
                                'supportsVideoInput' => true,
                            ],
                        ],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'text',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('gemini-3-1-pro-preview');

        $this->assertSame('gemini-3-1-pro-preview', $model->getName());
        $this->assertSame([
            Capability::INPUT_TEXT,
            Capability::INPUT_MESSAGES,
            Capability::OUTPUT_TEXT,
            Capability::TOOL_CALLING,
            Capability::THINKING,
            Capability::INPUT_IMAGE,
            Capability::INPUT_AUDIO,
            Capability::INPUT_VIDEO,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnTtsModelFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'tts-kokoro-v1',
                        'model_spec' => [
                            'pricing' => [
                                'per_audio_second' => [
                                    'usd' => 0.0001,
                                    'diem' => 0.0001,
                                ],
                            ],
                        ],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'tts',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('tts-kokoro-v1');

        $this->assertSame('tts-kokoro-v1', $model->getName());
        $this->assertSame([
            Capability::TEXT_TO_SPEECH,
            Capability::INPUT_TEXT,
            Capability::OUTPUT_AUDIO,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnUpscaleModelFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'upscaler',
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'upscale',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $catalog = new ModelCatalog($httpClient);
        $model = $catalog->getModel('upscaler');

        $this->assertSame('upscaler', $model->getName());
        $this->assertSame([
            Capability::IMAGE_TO_IMAGE,
            Capability::INPUT_IMAGE,
            Capability::INPUT_TEXT,
            Capability::OUTPUT_IMAGE,
        ], $model->getCapabilities());
    }

    public function testModelCatalogCanReturnImageEditModelFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'firered-image-edit',
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'inpaint',
                        'model_spec' => [
                            'constraints' => ['promptCharacterLimit' => 1500],
                        ],
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $catalog = new ModelCatalog($httpClient);
        $model = $catalog->getModel('firered-image-edit');

        $this->assertContains(Capability::IMAGE_TO_IMAGE, $model->getCapabilities());
        $this->assertContains(Capability::INPUT_IMAGE, $model->getCapabilities());
        $this->assertContains(Capability::OUTPUT_IMAGE, $model->getCapabilities());
    }

    public function testResolveTraitReturnsModelId()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    'default' => 'venice-uncensored',
                    'most_intelligent' => 'claude-opus-4-7',
                    'default_reasoning' => 'qwen3-235b-a22b-thinking-2507',
                ],
            ]),
        ]);

        $catalog = new ModelCatalog($httpClient);

        $this->assertSame('venice-uncensored', $catalog->resolveTrait('default'));
    }

    public function testResolveTraitReturnsNullForUnknownTrait()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse(['data' => ['default' => 'venice-uncensored']]),
        ]);

        $catalog = new ModelCatalog($httpClient);

        $this->assertNull($catalog->resolveTrait('non_existent_trait'));
    }

    public function testModelCatalogCanReturnVideoModelFromApi()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'createdAt' => (new \DateTimeImmutable())->getTimestamp(),
                        'id' => 'wan-2-1-fast',
                        'model_spec' => [
                            'constraints' => [
                                'model_type' => 'image-to-video',
                            ],
                            'pricing' => [
                                'per_video' => [
                                    'usd' => 0.1,
                                    'diem' => 0.1,
                                ],
                            ],
                        ],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'video',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('wan-2-1-fast');

        $this->assertSame('wan-2-1-fast', $model->getName());
        $this->assertSame([
            Capability::IMAGE_TO_VIDEO,
            Capability::INPUT_IMAGE,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    /**
     * @param list<Capability> $expectedCapabilities
     */
    #[DataProvider('provideVideoModelTypes')]
    public function testModelCatalogDerivesVideoCapabilitiesFromTheModelType(string $modelType, array $expectedCapabilities)
    {
        $modelCatalog = new ModelCatalog(new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'wan-2-1-fast',
                        'model_spec' => ['constraints' => ['model_type' => $modelType]],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'video',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]));

        $this->assertSame($expectedCapabilities, $modelCatalog->getModel('wan-2-1-fast')->getCapabilities());
    }

    /**
     * @return iterable<string, array{string, list<Capability>}>
     */
    public static function provideVideoModelTypes(): iterable
    {
        yield 'text-to-video' => ['text-to-video', [Capability::TEXT_TO_VIDEO, Capability::INPUT_TEXT]];
        yield 'image-to-video' => ['image-to-video', [Capability::IMAGE_TO_VIDEO, Capability::INPUT_IMAGE]];
        yield 'video-to-video' => ['video', [Capability::VIDEO_TO_VIDEO, Capability::INPUT_VIDEO]];
        yield 'unknown' => ['audio-to-video', []];
    }

    public function testModelCatalogFetchesTheRemoteListOnlyOnce()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'venice-uncensored',
                        'model_spec' => ['capabilities' => []],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'text',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]);

        $modelCatalog = new ModelCatalog($httpClient);

        $modelCatalog->getModels();
        $modelCatalog->getModel('venice-uncensored');
        $modelCatalog->getModel('venice-uncensored');

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogParsesOptionsFromTheModelName()
    {
        $modelCatalog = new ModelCatalog(new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'venice-uncensored',
                        'model_spec' => ['capabilities' => []],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => 'text',
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]));

        $model = $modelCatalog->getModel('venice-uncensored?temperature=0.5&max_completion_tokens=100');

        $this->assertSame('venice-uncensored', $model->getName());
        $this->assertSame(['temperature' => 0.5, PlatformOptions::PROVIDER_OPTIONS => ['max_completion_tokens' => 100]], $model->getOptions());
    }

    public function testModelCatalogFailsWhenTheApiIsUnreachable()
    {
        $modelCatalog = new ModelCatalog(new MockHttpClient(new MockResponse('', ['http_code' => 503])));

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('Cannot retrieve models from the Venice API: HTTP 503 returned for');

        $modelCatalog->getModels();
    }

    public function testMalformedResponseThrowsRuntimeException()
    {
        $catalog = new ModelCatalog(new MockHttpClient(new MockResponse('<html>'), 'https://example.com'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The Venice API returned a malformed response.');

        $catalog->getModels();
    }

    public function testMalformedTraitsThrowRuntimeException()
    {
        $catalog = new ModelCatalog(new MockHttpClient(new MockResponse('<html>'), 'https://example.com'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The Venice API returned a malformed response.');

        $catalog->resolveTrait('default');
    }

    public function testTraitsErrorStatusThrowsRuntimeException()
    {
        $catalog = new ModelCatalog(new MockHttpClient(new MockResponse('', ['http_code' => 503]), 'https://example.com'));

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('Cannot retrieve models from the Venice API: HTTP 503 returned for');

        $catalog->resolveTrait('default');
    }

    public function testModelCatalogThrowsTransportExceptionOnTransportError()
    {
        $modelCatalog = new ModelCatalog(new MockHttpClient(new MockResponse('', ['error' => 'Connection refused'])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Cannot connect to the Venice API:');

        $modelCatalog->getModels();
    }

    /**
     * @param list<Capability> $expectedCapabilities
     */
    #[DataProvider('provideModelTypes')]
    public function testModelCatalogDerivesCapabilitiesFromTheModelType(string $type, array $expectedCapabilities)
    {
        $modelCatalog = new ModelCatalog(new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    [
                        'id' => 'some-model',
                        'model_spec' => [],
                        'object' => 'model',
                        'owned_by' => 'venice.ai',
                        'type' => $type,
                    ],
                ],
                'object' => 'list',
                'type' => 'all',
            ]),
        ]));

        $this->assertSame($expectedCapabilities, $modelCatalog->getModel('some-model')->getCapabilities());
    }

    /**
     * @return iterable<string, array{string, list<Capability>}>
     */
    public static function provideModelTypes(): iterable
    {
        yield 'inpaint' => ['inpaint', [Capability::IMAGE_TO_IMAGE, Capability::INPUT_IMAGE, Capability::INPUT_TEXT, Capability::OUTPUT_IMAGE]];
        yield 'upscale' => ['upscale', [Capability::IMAGE_TO_IMAGE, Capability::INPUT_IMAGE, Capability::INPUT_TEXT, Capability::OUTPUT_IMAGE]];
        yield 'image' => ['image', [Capability::TEXT_TO_IMAGE, Capability::INPUT_TEXT, Capability::OUTPUT_IMAGE]];
        yield 'music' => ['music', [Capability::MUSIC, Capability::INPUT_TEXT, Capability::OUTPUT_AUDIO]];
        yield 'decision' => ['decision', []];
    }

    public function testInvalidRequestThrowsInvalidArgumentException()
    {
        $catalog = new ModelCatalog(new MockHttpClient([], null));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot send the request to the Venice API: "Invalid URL');

        $catalog->getModels();
    }

    public function testInvalidTraitsRequestThrowsInvalidArgumentException()
    {
        $catalog = new ModelCatalog(new MockHttpClient([], null));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot send the request to the Venice API: "Invalid URL');

        $catalog->resolveTrait('default');
    }
}
