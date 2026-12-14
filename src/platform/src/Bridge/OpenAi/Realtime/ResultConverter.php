<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\OpenAi\Realtime;

use Symfony\AI\Platform\Bridge\OpenAi\Realtime;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\HttpStatusErrorHandlingTrait;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\RealtimeSessionResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;

/**
 * @author Saiful Islam Feroz <saiful.feroz@gmail.com>
 */
final class ResultConverter implements ResultConverterInterface
{
    use HttpStatusErrorHandlingTrait;

    public function supports(Model $model): bool
    {
        return $model instanceof Realtime;
    }

    public function convert(RawResultInterface|RawHttpResult $result, array $options = []): ResultInterface
    {
        $response = $result->getObject();

        $this->throwOnHttpError($response);

        if (200 !== $response->getStatusCode()) {
            throw new RuntimeException(\sprintf('The OpenAI Realtime API returned an error: "%s"', $response->getContent(false)));
        }

        $data = $response->toArray();

        $id = $data['session']['id'] ?? ($data['id'] ?? '');
        $clientSecret = $data['value'] ?? ($data['client_secret']['value'] ?? ($data['client_secret'] ?? ''));
        $expiresAt = (int) ($data['expires_at'] ?? ($data['client_secret']['expires_at'] ?? 0));
        $model = $data['session']['model'] ?? ($data['model'] ?? '');
        $voice = $data['session']['audio']['output']['voice'] ?? ($data['session']['voice'] ?? ($data['voice'] ?? null));
        $modalities = $data['session']['output_modalities'] ?? ($data['session']['modalities'] ?? ($data['output_modalities'] ?? ($data['modalities'] ?? ['text', 'audio'])));

        return new RealtimeSessionResult(
            $id,
            $clientSecret,
            $expiresAt,
            $model,
            $voice,
            $modalities,
            $data,
        );
    }

    public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
    {
        return null;
    }
}
