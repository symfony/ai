<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cache;

use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\ChoiceResult;
use Symfony\AI\Platform\Result\CommentaryResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class ResultNormalizer implements NormalizerInterface, DenormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    public const CACHE_ENTRY = 'ai_cache_entry';

    public function __construct(
        private readonly ObjectNormalizer $objectNormalizer,
    ) {
    }

    /**
     * @return array{
     *     class: string,
     *     payload: array<string, mixed>,
     * }
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        return [
            'class' => $data::class,
            'payload' => match ($data::class) {
                BinaryResult::class => [
                    'asBase64' => $data->toBase64(),
                    'mimeType' => $data->getMimeType(),
                ],
                ChoiceResult::class => \array_map(
                    fn (ResultInterface $result): array => $this->normalize($result, $format, $context),
                    $data->getContent(),
                ),
                MultiPartResult::class => \array_map(
                    fn (ResultInterface $result): array => $this->normalize($result, $format, $context),
                    $data->getContent(),
                ),
                ThinkingResult::class => [
                    'content' => $data->getContent(),
                    'signature' => $data->getSignature(),
                ],
                CommentaryResult::class => $data->getContent(),
                ObjectResult::class => $this->normalizeObjectResult($data, $format, $context),
                StreamResult::class => throw new InvalidArgumentException(\sprintf('"%s" cannot be normalized.', StreamResult::class)),
                TextResult::class => $this->normalizeTextResult($data),
                ToolCallResult::class => \array_map(
                    static fn (ToolCall $toolCall): array => [
                        'id' => $toolCall->getId(),
                        'type' => 'function',
                        'function' => [
                            'name' => $toolCall->getName(),
                            'arguments' => json_encode($toolCall->getArguments(), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION),
                        ],
                        'signature' => $toolCall->getSignature(),
                    ],
                    $data->getContent(),
                ),
                VectorResult::class => \array_map(
                    static fn (Vector $vector): array => [
                        'data' => $vector->getData(),
                        'dimensions' => $vector->getDimensions(),
                    ],
                    $data->getContent(),
                ),
                default => throw new InvalidArgumentException(\sprintf('Unsupported result type: "%s".', $data::class)),
            },
        ];
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof ResultInterface;
    }

    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): ResultInterface
    {
        return match ($data['class']) {
            BinaryResult::class => BinaryResult::fromBase64($data['payload']['asBase64'], $data['payload']['mimeType']),
            ChoiceResult::class => new ChoiceResult(\array_map(
                fn (array $choice): ResultInterface => $this->denormalize($choice, $type, $format, $context),
                $data['payload']
            )),
            MultiPartResult::class => new MultiPartResult(\array_map(
                fn (array $part): ResultInterface => $this->denormalize($part, $type, $format, $context),
                $data['payload']
            )),
            ThinkingResult::class => new ThinkingResult($data['payload']['content'], $data['payload']['signature']),
            CommentaryResult::class => new CommentaryResult($data['payload']),
            ObjectResult::class => new ObjectResult($this->denormalizeObjectResultContent($data['payload'], $format, $context), $data['payload']['text'] ?? null),
            TextResult::class => $this->denormalizeTextResult($data['payload']),
            ToolCallResult::class => new ToolCallResult(\array_map(
                static fn (array $toolCall): ToolCall => new ToolCall(
                    $toolCall['id'],
                    $toolCall['function']['name'],
                    json_decode($toolCall['function']['arguments'], true),
                    $toolCall['signature'] ?? null,
                ),
                $data['payload'],
            )),
            VectorResult::class => new VectorResult(\array_map(
                static fn (array $vector): Vector => new Vector($vector['data'], $vector['dimensions']),
                $data['payload'],
            )),
            default => throw new InvalidArgumentException(\sprintf('Unsupported result type: %s.', get_debug_type($data['class']))),
        };
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        // the payload names the classes to build, so only entries written by CachePlatform are restored
        return ResultInterface::class === $type && true === ($context[self::CACHE_ENTRY] ?? false);
    }

    public function getSupportedTypes(?string $format): array
    {
        return [
            ResultInterface::class => false,
        ];
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array{type: string, content: array<mixed>, text: ?string}
     */
    private function normalizeObjectResult(ObjectResult $result, ?string $format, array $context): array
    {
        $content = $result->getContent();

        if (\is_array($content)) {
            return ['type' => 'array', 'content' => $content, 'text' => $result->getText()];
        }

        $payload = [
            'type' => get_debug_type($content),
            'content' => $this->getObjectNormalizer()->normalize($content, $format, $context),
            'text' => $result->getText(),
        ];

        if (true === ($context[self::CACHE_ENTRY] ?? false) && !$this->isRestorable($content, $payload, $format, $context)) {
            throw new InvalidArgumentException(\sprintf('The object of type "%s" cannot be restored from its normalized form.', $payload['type']));
        }

        return $payload;
    }

    /**
     * @param array{type: string, content: array<mixed>, text: ?string} $payload
     * @param array<string, mixed>                                      $context
     */
    private function isRestorable(object $content, array $payload, ?string $format, array $context): bool
    {
        try {
            // private state and objects of unknown type get lost without an error
            return $content == $this->denormalizeObjectResultContent($payload, $format, $context);
        } catch (\Throwable) {
            return false;
        }
    }

    private function getObjectNormalizer(): ObjectNormalizer
    {
        if (isset($this->normalizer) && $this->normalizer->supportsNormalization(new \stdClass())) {
            return $this->objectNormalizer;
        }

        // nested data needs a serializer, set on a copy as the original can be shared
        $objectNormalizer = clone $this->objectNormalizer;
        $objectNormalizer->setSerializer(new Serializer([
            new DateTimeNormalizer([DateTimeNormalizer::FORMAT_KEY => 'Y-m-d\TH:i:s.uP']),
            new BackedEnumNormalizer(),
            new ArrayDenormalizer(),
            $objectNormalizer,
        ]));

        return $objectNormalizer;
    }

    /**
     * @param array{type: string, content: array<mixed>} $payload
     * @param array<string, mixed>                       $context
     *
     * @return object|array<mixed>
     */
    private function denormalizeObjectResultContent(array $payload, ?string $format, array $context): object|array
    {
        if ('array' === $payload['type']) {
            return $payload['content'];
        }

        if (\stdClass::class !== $payload['type'] && (!class_exists($payload['type']) || (new \ReflectionClass($payload['type']))->isInternal())) {
            throw new InvalidArgumentException(\sprintf('Unsupported object result type: "%s".', $payload['type']));
        }

        return $this->getObjectNormalizer()->denormalize($payload['content'], $payload['type'], $format, $context);
    }

    /**
     * @return string|array{content: string, signature: ?string, phase: ?string}
     */
    private function normalizeTextResult(TextResult $result): string|array
    {
        if (null === $result->getSignature() && null === $result->getPhase()) {
            return $result->getContent();
        }

        return [
            'content' => $result->getContent(),
            'signature' => $result->getSignature(),
            'phase' => $result->getPhase(),
        ];
    }

    /**
     * @param string|array{content: string, signature?: ?string, phase?: ?string} $payload
     */
    private function denormalizeTextResult(string|array $payload): TextResult
    {
        if (\is_string($payload)) {
            return new TextResult($payload);
        }

        return new TextResult($payload['content'], $payload['signature'] ?? null, $payload['phase'] ?? null);
    }
}
