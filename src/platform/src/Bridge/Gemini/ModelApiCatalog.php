<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Gemini;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\AbstractModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ApiExceptionConverter;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Lists the models the Gemini API serves for the given API key, limited to those this bridge can call.
 *
 * The API does not state modalities, so known models use the definition of the bundled ModelCatalog.
 *
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ModelApiCatalog extends AbstractModelCatalog
{
    private const PAGE_SIZE = 1000;

    /**
     * The API lists these with "generateContent", but refuses it as they only support the Interactions API.
     */
    private const INTERACTIONS_ONLY = ['antigravity-', 'deep-research-', 'gemini-omni-'];

    private readonly string $baseUrl;
    private bool $modelsAreLoaded = false;

    /**
     * @param string $baseUrl Base URL of a Gemini-compatible endpoint, with or without a trailing slash
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[\SensitiveParameter] private readonly string $apiKey,
        string $baseUrl = 'https://generativelanguage.googleapis.com',
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->models = [];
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

    /**
     * @internal
     */
    public static function isInteractionsOnly(string $name): bool
    {
        foreach (self::INTERACTIONS_ONLY as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function preloadRemoteModels(): void
    {
        if ($this->modelsAreLoaded) {
            return;
        }

        try {
            $this->models = $this->fetchRemoteModels();
        } catch (HttpClientExceptionInterface $e) {
            throw (new ApiExceptionConverter())->convert($e, 'Gemini');
        }

        $this->modelsAreLoaded = true;
    }

    /**
     * @return array<string, array{class: class-string, capabilities: list<Capability>, label?: non-empty-string}>
     */
    private function fetchRemoteModels(): array
    {
        $bundledModels = (new ModelCatalog())->getModels();
        $models = [];
        $query = ['pageSize' => self::PAGE_SIZE];
        $seenTokens = [];

        do {
            $data = $this->httpClient->request('GET', $this->baseUrl.'/v1beta/models', [
                'headers' => ['x-goog-api-key' => $this->apiKey],
                'query' => $query,
            ])->toArray();

            // JSON of Google leaves out empty lists, which is only expected after the first page
            $page = $data['models'] ?? (isset($query['pageToken']) ? [] : null);

            if (!\is_array($page)) {
                throw new RuntimeException('The Gemini API returned a malformed response, the list of models is missing.');
            }

            foreach ($page as $model) {
                $methods = $model['supportedGenerationMethods'] ?? null;

                if (!\is_string($model['name'] ?? null) || !\is_array($methods)) {
                    continue;
                }

                $name = str_starts_with($model['name'], 'models/') ? substr($model['name'], \strlen('models/')) : $model['name'];
                $definition = $this->buildDefinition($name, $methods, true === ($model['thinking'] ?? null));

                if (null === $definition) {
                    continue;
                }

                $models[$name] = $bundledModels[$name] ?? $definition;

                if (\in_array(Capability::THINKING, $definition['capabilities'], true) && !\in_array(Capability::THINKING, $models[$name]['capabilities'], true)) {
                    $models[$name]['capabilities'][] = Capability::THINKING;
                }
            }

            $token = $data['nextPageToken'] ?? '';

            if (\in_array($token, $seenTokens, true)) {
                throw new RuntimeException('The Gemini API returned a malformed response, the list of models does not end.');
            }

            $seenTokens[] = $query['pageToken'] = $token;
        } while ('' !== $token);

        ksort($models);

        return $models;
    }

    /**
     * @param list<string> $methods
     *
     * @return array{class: class-string<Model>, capabilities: list<Capability>}|null null if the bridge has no client for the model
     */
    private function buildDefinition(string $name, array $methods, bool $thinking): ?array
    {
        if (\in_array('embedContent', $methods, true)) {
            return ['class' => Embeddings::class, 'capabilities' => [Capability::INPUT_TEXT, Capability::EMBEDDINGS]];
        }

        if (\in_array('createDecision', $methods, true)) {
            return ['class' => Decision::class, 'capabilities' => [Capability::DECISION, Capability::INPUT_TEXT, Capability::INPUT_IMAGE]];
        }

        if (!\in_array('generateContent', $methods, true)) {
            return null;
        }

        if (self::isInteractionsOnly($name)) {
            return null;
        }

        $capabilities = $this->guessCapabilities($name);

        if ($thinking) {
            $capabilities[] = Capability::THINKING;
        }

        return ['class' => Gemini::class, 'capabilities' => $capabilities];
    }

    /**
     * @return list<Capability>
     */
    private function guessCapabilities(string $name): array
    {
        if (str_contains($name, '-tts')) {
            return [Capability::INPUT_MESSAGES, Capability::OUTPUT_AUDIO, Capability::TEXT_TO_SPEECH];
        }

        if (str_contains($name, '-image') || str_contains($name, 'nano-banana')) {
            return [Capability::INPUT_MESSAGES, Capability::INPUT_IMAGE, Capability::OUTPUT_TEXT, Capability::OUTPUT_STREAMING, Capability::OUTPUT_IMAGE];
        }

        if (str_starts_with($name, 'lyria-')) {
            return [Capability::INPUT_MESSAGES, Capability::INPUT_IMAGE, Capability::OUTPUT_TEXT, Capability::OUTPUT_STREAMING, Capability::OUTPUT_AUDIO];
        }

        if (str_contains($name, '-transcribe')) {
            return [Capability::INPUT_MESSAGES, Capability::INPUT_AUDIO, Capability::OUTPUT_TEXT, Capability::OUTPUT_STREAMING];
        }

        if (str_contains($name, '-computer-use')) {
            return [Capability::INPUT_MESSAGES, Capability::INPUT_IMAGE, Capability::OUTPUT_TEXT, Capability::OUTPUT_STREAMING, Capability::TOOL_CALLING];
        }

        if (str_starts_with($name, 'gemma-')) {
            return [Capability::INPUT_MESSAGES, Capability::INPUT_IMAGE, Capability::OUTPUT_TEXT, Capability::OUTPUT_STREAMING, Capability::OUTPUT_STRUCTURED, Capability::TOOL_CALLING];
        }

        return [
            Capability::INPUT_MESSAGES,
            Capability::INPUT_IMAGE,
            Capability::INPUT_AUDIO,
            Capability::INPUT_VIDEO,
            Capability::INPUT_PDF,
            Capability::OUTPUT_TEXT,
            Capability::OUTPUT_STREAMING,
            Capability::OUTPUT_STRUCTURED,
            Capability::TOOL_CALLING,
        ];
    }
}
