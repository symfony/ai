<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\VertexAi\Gemini;

use Symfony\AI\Platform\Bridge\VertexAi\RegionAwareTrait;
use Symfony\AI\Platform\Bridge\VertexAi\SchemaNormalizer;
use Symfony\AI\Platform\JsonBodyEncodingTrait;
use Symfony\AI\Platform\Model as BaseModel;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Junaid Farooq <ulislam.junaid125@gmail.com>
 */
final class ModelClient implements ModelClientInterface
{
    use JsonBodyEncodingTrait;
    use RegionAwareTrait;

    private readonly EventSourceHttpClient $httpClient;

    public function __construct(
        HttpClientInterface $httpClient,
        private readonly ?string $location = null,
        private readonly ?string $projectId = null,
        #[\SensitiveParameter] private readonly ?string $apiKey = null,
    ) {
        $this->httpClient = $httpClient instanceof EventSourceHttpClient ? $httpClient : new EventSourceHttpClient($httpClient);
    }

    public function supports(BaseModel $model): bool
    {
        return $model instanceof Model;
    }

    /**
     * @throws TransportExceptionInterface
     */
    public function request(BaseModel $model, array|string $payload, array $options = []): RawHttpResult
    {
        /** @var array<string, mixed> $httpOptions */
        $httpOptions = $options[PlatformOptions::HTTP_OPTIONS] ?? [];
        unset($options[PlatformOptions::HTTP_OPTIONS]);

        $options = PlatformOptions::toProviderOptions($options, [
            PlatformOptions::STREAM => 'stream',
            PlatformOptions::TOOLS => 'tools',
            PlatformOptions::RESPONSE_FORMAT => 'response_format',
            PlatformOptions::MAX_OUTPUT_TOKENS => 'generationConfig.maxOutputTokens',
            PlatformOptions::TEMPERATURE => 'generationConfig.temperature',
        ]);

        $isStream = $options['stream'] ?? false;
        $method = $isStream ? 'streamGenerateContent' : 'generateContent';

        $url = self::getEndpoint($this->location, $this->projectId, $model->getName(), $method);

        $headers = ['Content-Type' => 'application/json'];
        if (null !== $this->apiKey) {
            $headers['x-goog-api-key'] = $this->apiKey;
        }

        $query = [];
        if ($isStream) {
            $query['alt'] = 'sse';
        }

        $responseSchema = $options[PlatformSubscriber::RESPONSE_FORMAT]['json_schema']['schema'] ?? null;
        if (\is_array($responseSchema)) {
            $options['generationConfig']['responseMimeType'] = 'application/json';
            $options['generationConfig']['responseSchema'] = SchemaNormalizer::normalize($responseSchema);

            unset($options[PlatformSubscriber::RESPONSE_FORMAT]);
        }

        if (isset($options['generationConfig'])) {
            $options['generationConfig'] = (object) $options['generationConfig'];
        }

        if (isset($options['stream'])) {
            $options['generation_config'] = (object) ($options['generationConfig'] ?? []);

            unset($options['generationConfig'], $options['stream']);
        }

        if (isset($options['tools'])) {
            $tools = $options['tools'];

            unset($options['tools']);

            $options['tools'][] = ['functionDeclarations' => $tools];
        }

        if (isset($options['server_tools'])) {
            foreach ($options['server_tools'] as $tool => $params) {
                if (!$params) {
                    continue;
                }

                $options['tools'][] = [$tool => true === $params ? new \ArrayObject() : $params];
            }
            unset($options['server_tools']);
        }

        if (\is_string($payload)) {
            $payload = [
                'contents' => [
                    [
                        'role' => 'user',
                        'parts' => [
                            ['text' => $payload],
                        ],
                    ],
                ],
            ];
        }

        return new RawHttpResult(
            $this->httpClient->request(
                'POST',
                $url,
                [
                    'headers' => $headers,
                    'body' => $this->encodeJsonBody(array_merge($options, $payload)),
                    'query' => $query,
                ] + $httpOptions
            )
        );
    }
}
