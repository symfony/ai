<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Ollama;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\AI\Platform\ModelCatalog\AbstractModelCatalog;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException as HttpClientInvalidArgumentException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class ModelCatalog extends AbstractModelCatalog
{
    private const CAPABILITIES = [
        'embedding' => Capability::EMBEDDINGS,
        'completion' => Capability::INPUT_MESSAGES,
        'tools' => Capability::TOOL_CALLING,
        'thinking' => Capability::THINKING,
        'vision' => Capability::INPUT_IMAGE,
        'audio' => Capability::INPUT_AUDIO,
        'insert' => Capability::FILL_IN_THE_MIDDLE,
    ];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
        $this->models = [];
    }

    public function getModel(string $modelName): Ollama
    {
        // options like "qwen3:8b?think=false" are not part of the name that Ollama knows
        ['name' => $modelName, 'options' => $options] = $this->parseModelName($modelName);

        $capabilities = $this->fetchCapabilities($modelName);
        $model = $this->createModel($modelName, $options, $capabilities);

        if (null === $model) {
            throw new InvalidArgumentException(\sprintf('The "%s" capability is not supported', current($this->getUnsupportedCapabilities($capabilities))));
        }

        return $model;
    }

    public function getModels(): array
    {
        try {
            $response = $this->httpClient->request('GET', 'api/tags');
            $statusCode = $response->getStatusCode();
        } catch (HttpClientInvalidArgumentException $e) {
            throw new InvalidArgumentException(\sprintf('Cannot send the request to the Ollama API: "%s".', $e->getMessage()), previous: $e);
        } catch (TransportExceptionInterface $e) {
            throw new TransportException(\sprintf('Cannot connect to the Ollama API: "%s".', $e->getMessage()), previous: $e);
        }

        if (200 !== $statusCode) {
            $errorMessage = $this->extractErrorMessage($response);

            throw new RuntimeException(null !== $errorMessage ? \sprintf('Cannot retrieve models from the Ollama API (Status code: %d): "%s".', $statusCode, $errorMessage) : \sprintf('Cannot retrieve models from the Ollama API (Status code: %d).', $statusCode));
        }

        try {
            $models = $response->toArray();
        } catch (TransportExceptionInterface $e) {
            throw new TransportException(\sprintf('Cannot connect to the Ollama API: "%s".', $e->getMessage()), previous: $e);
        } catch (HttpClientExceptionInterface $e) {
            throw new RuntimeException('The Ollama API returned a malformed model list.', previous: $e);
        }

        if ([] === $models['models']) {
            return [];
        }

        return array_merge(...array_map(
            function (array $model): array {
                ['name' => $modelName, 'options' => $options] = $this->parseModelName($model['name']);
                $retrievedModel = $this->createModel($modelName, $options, $this->fetchCapabilities($modelName));

                // Listing is discovery, so it skips the models the bridge cannot use, like the image generation ones; getModel() does not.
                if (null === $retrievedModel) {
                    return [];
                }

                return [
                    $retrievedModel->getName() => [
                        'class' => $retrievedModel::class,
                        'capabilities' => $retrievedModel->getCapabilities(),
                    ],
                ];
            },
            $models['models'],
        ));
    }

    /**
     * @return list<string>
     */
    private function fetchCapabilities(string $modelName): array
    {
        try {
            $response = $this->httpClient->request('POST', 'api/show', [
                'json' => [
                    'model' => $modelName,
                ],
            ]);
            $statusCode = $response->getStatusCode();
        } catch (HttpClientInvalidArgumentException $e) {
            throw new InvalidArgumentException(\sprintf('Cannot send the request to the Ollama API: "%s".', $e->getMessage()), previous: $e);
        } catch (TransportExceptionInterface $e) {
            throw new TransportException(\sprintf('Cannot connect to the Ollama API: "%s".', $e->getMessage()), previous: $e);
        }

        if (200 !== $statusCode) {
            $errorMessage = $this->extractErrorMessage($response);

            if (404 === $statusCode) {
                throw new ModelNotFoundException(null !== $errorMessage ? \sprintf('Model "%s" not found: "%s".', $modelName, $errorMessage) : \sprintf('Model "%s" not found.', $modelName));
            }

            throw new RuntimeException(null !== $errorMessage ? \sprintf('Cannot load model information from the Ollama API (Status code: %d): "%s".', $statusCode, $errorMessage) : \sprintf('Cannot load model information from the Ollama API (Status code: %d).', $statusCode));
        }

        try {
            $payload = $response->toArray();
        } catch (TransportExceptionInterface $e) {
            throw new TransportException(\sprintf('Cannot connect to the Ollama API: "%s".', $e->getMessage()), previous: $e);
        } catch (HttpClientExceptionInterface $e) {
            throw new RuntimeException('The Ollama API returned a malformed model description.', previous: $e);
        }

        if ([] === $payload['capabilities']) {
            throw new InvalidArgumentException('The model information could not be retrieved from the Ollama API. Your Ollama server might be too old. Try upgrade it.');
        }

        return $payload['capabilities'];
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string>         $capabilities
     *
     * @return Ollama|null Null when the bridge does not support one of the capabilities
     */
    private function createModel(string $modelName, array $options, array $capabilities): ?Ollama
    {
        // Decision models use /v1/systemone: retain vision, but not chat capabilities (e.g. "completion").
        if (\in_array('decision', $capabilities, true)) {
            return new Decision($modelName, \in_array('vision', $capabilities, true) ? [Capability::DECISION, Capability::INPUT_IMAGE] : [Capability::DECISION], $options);
        }

        // Speech models only generate speech: chat, completion and embedding requests are rejected by Ollama.
        if (\in_array('speech', $capabilities, true)) {
            return new TextToSpeech($modelName, [
                Capability::INPUT_TEXT,
                Capability::OUTPUT_AUDIO,
                Capability::TEXT_TO_SPEECH,
            ], $options);
        }

        if ([] !== $this->getUnsupportedCapabilities($capabilities)) {
            return null;
        }

        $mappedCapabilities = array_map(
            static fn (string $capability): Capability => self::CAPABILITIES[$capability],
            $capabilities,
        );

        if (!\in_array(Capability::EMBEDDINGS, $mappedCapabilities, true)) {
            $mappedCapabilities[] = Capability::OUTPUT_STRUCTURED;
        }

        return new Ollama($modelName, $mappedCapabilities, $options);
    }

    /**
     * @param list<string> $capabilities
     *
     * @return array<int, string>
     */
    private function getUnsupportedCapabilities(array $capabilities): array
    {
        return array_diff($capabilities, array_keys(self::CAPABILITIES));
    }

    private function extractErrorMessage(ResponseInterface $response): ?string
    {
        try {
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface) {
            return null;
        }

        if ('' === $content) {
            return null;
        }

        try {
            $decoded = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

            if (\is_array($decoded) && isset($decoded['error'])) {
                return $decoded['error'];
            }
        } catch (\JsonException) {
            // not JSON, fall through to return raw content
        }

        return $content;
    }
}
