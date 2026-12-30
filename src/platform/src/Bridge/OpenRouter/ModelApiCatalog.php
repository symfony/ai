<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\OpenRouter;

use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Bridge\Generic\EmbeddingsModel;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\AI\Platform\Model;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Tim Lochmüller <tim@fruit-lab.de>
 */
final class ModelApiCatalog extends AbstractOpenRouterModelCatalog
{
    protected bool $modelsAreLoaded = false;

    private readonly string $baseUrl;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        string $baseUrl = 'https://openrouter.ai/api',
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');

        parent::__construct();
    }

    public function getModel(string $modelName): Model
    {
        $this->preloadRemoteModels();

        return parent::getModel($modelName);
    }

    public function getModels(): array
    {
        $this->preloadRemoteModels();

        return parent::getModels();
    }

    protected function preloadRemoteModels(): void
    {
        if (!$this->modelsAreLoaded) {
            try {
                $this->models = [
                    ...$this->models,
                    ...$this->fetchRemoteModels(),
                    ...$this->fetchRemoteEmbeddings(),
                    ...$this->fetchRemoteDecisions(),
                ];
            } catch (TransportExceptionInterface $e) {
                throw new TransportException(\sprintf('Cannot connect to the OpenRouter API: "%s".', $e->getMessage()), previous: $e);
            } catch (HttpClientExceptionInterface $e) {
                throw new RuntimeException(\sprintf('Cannot retrieve models from the OpenRouter API: "%s".', $e->getMessage()), previous: $e);
            }

            ksort($this->models);
            $this->modelsAreLoaded = true;
        }
    }

    /**
     * @return iterable<string, array{class: class-string<Model>, capabilities: list<Capability::*>}>
     */
    protected function fetchRemoteModels(): iterable
    {
        $responseModels = $this->httpClient->request('GET', $this->baseUrl.'/v1/models');
        foreach ($responseModels->toArray()['data'] as $model) {
            $capabilities = [];

            foreach ($model['architecture']['input_modalities'] as $inputModality) {
                switch ($inputModality) {
                    case 'text':
                        $capabilities[] = Capability::INPUT_TEXT;
                        break;
                    case 'image':
                        $capabilities[] = Capability::INPUT_IMAGE;
                        break;
                    case 'audio':
                        $capabilities[] = Capability::INPUT_AUDIO;
                        break;
                    case 'file':
                        $capabilities[] = Capability::INPUT_PDF;
                        break;
                    case 'video':
                        $capabilities[] = Capability::INPUT_VIDEO;
                        break;
                    default:
                        throw new InvalidArgumentException('Unknown model '.$inputModality.' input modality.', 1763717587);
                }
            }

            foreach ($model['architecture']['output_modalities'] as $outputModality) {
                switch ($outputModality) {
                    case 'text':
                        $capabilities[] = Capability::OUTPUT_TEXT;
                        break;
                    case 'image':
                        $capabilities[] = Capability::OUTPUT_IMAGE;
                        break;
                    case 'audio':
                        $capabilities[] = Capability::OUTPUT_AUDIO;
                        break;
                    case 'video':
                        $capabilities[] = Capability::OUTPUT_VIDEO;
                        break;
                    default:
                        throw new InvalidArgumentException('Unknown model '.$outputModality.' output modality.', 1763717588);
                }
            }

            // Streaming is allowed for any model: https://openrouter.ai/docs/api/reference/streaming
            $capabilities[] = Capability::OUTPUT_STREAMING;

            if (\in_array('structured_outputs', $model['supported_parameters'] ?? [])) {
                $capabilities[] = Capability::OUTPUT_STRUCTURED;
            }

            if (\in_array('tool_choice', $model['supported_parameters'] ?? [])) {
                $capabilities[] = Capability::TOOL_CALLING;
            }

            yield $model['id'] => [
                'class' => CompletionsModel::class,
                'capabilities' => $capabilities,
            ];
        }
    }

    /**
     * @return iterable<string, array{class: class-string<EmbeddingsModel>, capabilities: list<Capability::*>}>
     */
    protected function fetchRemoteEmbeddings(): iterable
    {
        $responseEmbeddings = $this->httpClient->request('GET', $this->baseUrl.'/v1/embeddings/models');
        foreach ($responseEmbeddings->toArray()['data'] as $embedding) {
            yield $embedding['id'] => [
                'class' => EmbeddingsModel::class,
                'capabilities' => [Capability::INPUT_TEXT, Capability::EMBEDDINGS],
            ];
        }
    }

    /**
     * @return iterable<string, array{class: class-string<DecisionModel>, capabilities: list<Capability::*>}>
     */
    protected function fetchRemoteDecisions(): iterable
    {
        $responseDecisions = $this->httpClient->request('GET', $this->baseUrl.'/v1/models', [
            'query' => ['output_modalities' => 'decisions'],
        ]);
        foreach ($responseDecisions->toArray()['data'] as $decision) {
            yield $decision['id'] => [
                'class' => DecisionModel::class,
                'capabilities' => [Capability::DECISION, Capability::INPUT_TEXT],
            ];
        }
    }
}
