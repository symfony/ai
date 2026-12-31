<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\ClaudeCode\Contract;

use Symfony\AI\Platform\Bridge\ClaudeCode\ClaudeCode;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\Contract\Normalizer\ModelContractNormalizer;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\MissingModelSupportException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\DocumentUrl;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\ImageUrl;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Model;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;

/**
 * Normalizes a MessageBag for the Claude Code CLI by extracting the system
 * prompt into a dedicated field and the text, images and PDFs of the user messages
 * after the last assistant message.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class MessageBagNormalizer extends ModelContractNormalizer implements NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    /**
     * @param MessageBag $data
     *
     * @return array{
     *     prompt: string,
     *     content?: list<array{type: 'text', text: string}|array{type: 'image'|'document', source: array{type: 'base64', media_type: string, data: string}|array{type: 'url', url: string}}>,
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
        $blocks = [];
        $hasMedia = false;
        foreach ($activeMessages as $message) {
            foreach ($message->getContent() as $content) {
                if ($content instanceof Text) {
                    $texts[] = $content->getText();
                    $blocks[] = ['type' => 'text', 'text' => $content->getText()];
                    continue;
                }

                if ($content instanceof Image) {
                    if ([] !== $model->getCapabilities() && !$model->supports(Capability::INPUT_IMAGE)) {
                        throw MissingModelSupportException::forImageInput($model);
                    }

                    $hasMedia = true;
                    $blocks[] = [
                        'type' => 'image',
                        'source' => [
                            'type' => 'base64',
                            'media_type' => str_replace('jpg', 'jpeg', $content->getFormat()),
                            'data' => $content->asBase64(),
                        ],
                    ];
                    continue;
                }

                if ($content instanceof ImageUrl) {
                    if ([] !== $model->getCapabilities() && !$model->supports(Capability::INPUT_IMAGE)) {
                        throw MissingModelSupportException::forImageInput($model);
                    }

                    $hasMedia = true;
                    $blocks[] = [
                        'type' => 'image',
                        'source' => [
                            'type' => 'url',
                            'url' => $content->getUrl(),
                        ],
                    ];
                    continue;
                }

                if ($content instanceof Document || $content instanceof DocumentUrl) {
                    if ($content instanceof Document && 'application/pdf' !== $content->getFormat()) {
                        throw new InvalidArgumentException(\sprintf('Claude Code only supports PDF documents, "%s" given.', $content->getFormat()));
                    }

                    if ([] !== $model->getCapabilities() && !$model->supports(Capability::INPUT_PDF)) {
                        throw MissingModelSupportException::forPdfInput($model);
                    }

                    $hasMedia = true;
                    $blocks[] = [
                        'type' => 'document',
                        'source' => $content instanceof DocumentUrl
                            ? ['type' => 'url', 'url' => $content->getUrl()]
                            : ['type' => 'base64', 'media_type' => $content->getFormat(), 'data' => $content->asBase64()],
                    ];
                    continue;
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
                            $blocks[] = ['type' => 'text', 'text' => $normalized['text']];
                            continue;
                        }

                        if ('input_audio' === $type) {
                            throw MissingModelSupportException::forAudioInput($model);
                        }
                    }
                }

                throw new InvalidArgumentException(\sprintf('Content of type "%s" is not supported by Claude Code user messages.', $content::class));
            }
        }

        $array = ['prompt' => implode("\n\n", $texts)];

        if ($hasMedia) {
            $array['content'] = $blocks;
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
        return $model instanceof ClaudeCode;
    }
}
