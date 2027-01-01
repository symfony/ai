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
use Symfony\AI\Platform\ModelCatalog\AbstractModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ApiExceptionConverter;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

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
            $models = $this->httpClient->request('GET', 'api/tags')->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw (new ApiExceptionConverter())->convert($e, 'Ollama');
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
                        'label' => $retrievedModel->getLabel(),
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

            if (404 === $response->getStatusCode()) {
                // Ollama reports an unknown model as JSON error, any other 404 is a wrong endpoint
                $errorMessage = json_decode($response->getContent(false), true)['error'] ?? null;

                if (\is_string($errorMessage)) {
                    throw new ModelNotFoundException(\sprintf('Model "%s" not found: "%s".', $modelName, $errorMessage));
                }
            }

            $payload = $response->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw (new ApiExceptionConverter())->convert($e, 'Ollama');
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
}
