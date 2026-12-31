<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Codex\Contract;

use Symfony\AI\Platform\Bridge\Codex\Codex;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\Contract\Normalizer\ModelContractNormalizer;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\MissingModelSupportException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\ImageUrl;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Model;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;

/**
 * Normalizes a MessageBag for the Codex CLI by extracting the system
 * prompt into a dedicated field and the text and images of the user messages
 * after the last assistant message.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class MessageBagNormalizer extends ModelContractNormalizer implements NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    /**
     * @param MessageBag $data
     *
     * @return array{
     *     prompt: string,
     *     images?: list<array{path: string}|array{data: string, format: string}>,
     *     system_prompt?: string,
     * }
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        $activeMessages = [];
        $lastUserMessage = null;
        foreach ($data->withoutSystemMessage()->getMessages() as $message) {
            if ($message instanceof AssistantMessage) {
                $activeMessages = [];
                continue;
            }

            if (!$message instanceof UserMessage) {
                continue;
            }

            $lastUserMessage = $message;
            $activeMessages[] = $message;
        }

        // Without a user message after the last assistant message, fall back to the last user message
        if ([] === $activeMessages && null !== $lastUserMessage) {
            $activeMessages = [$lastUserMessage];
        }

        $model = $context[Contract::CONTEXT_MODEL];
        \assert($model instanceof Model);

        $texts = [];
        $images = [];
        foreach ($activeMessages as $message) {
            foreach ($message->getContent() as $content) {
                if ($content instanceof Text) {
                    $texts[] = $content->getText();
                    continue;
                }

                if ($content instanceof Image) {
                    if ([] !== $model->getCapabilities() && !$model->supports(Capability::INPUT_IMAGE)) {
                        throw MissingModelSupportException::forImageInput($model);
                    }

                    $path = $content->asPath();
                    $realPath = null !== $path ? realpath($path) : false;
                    if (false !== $realPath && is_file($realPath) && is_readable($realPath) && !str_contains($realPath, ',')) {
                        $images[] = ['path' => $realPath];
                    } else {
                        $images[] = [
                            'data' => $content->asBase64(),
                            'format' => $content->getFormat(),
                        ];
                    }
                    continue;
                }

                if ($content instanceof ImageUrl) {
                    if ([] !== $model->getCapabilities() && !$model->supports(Capability::INPUT_IMAGE)) {
                        throw MissingModelSupportException::forImageInput($model);
                    }

                    throw new InvalidArgumentException('Codex CLI does not support image URLs; pass a local or binary Image instead.');
                }

                if ($content instanceof Audio) {
                    throw MissingModelSupportException::forAudioInput($model);
                }

                if ($this->normalizer->supportsNormalization($content, $format, $context)) {
                    $normalized = $this->normalizer->normalize($content, $format, $context);
                    if (\is_array($normalized)) {
                        $type = $normalized['type'] ?? null;
                        if ('text' === $type && \is_string($normalized['text'] ?? null)) {
                            $texts[] = $normalized['text'];
                            continue;
                        }

                        if ('input_audio' === $type) {
                            throw MissingModelSupportException::forAudioInput($model);
                        }
                    }
                }

                throw new InvalidArgumentException(\sprintf('Content of type "%s" is not supported by Codex user messages.', $content::class));
            }
        }

        $array = ['prompt' => implode("\n\n", $texts)];

        if ([] !== $images) {
            $array['images'] = $images;
        }

        if (null !== $system = $data->getSystemMessage()) {
            $array['system_prompt'] = (string) $system->getContent();
        }

        return $array;
    }

    protected function supportedDataClass(): string
    {
        return MessageBag::class;
    }

    protected function supportsModel(Model $model): bool
    {
        return $model instanceof Codex;
    }
}
