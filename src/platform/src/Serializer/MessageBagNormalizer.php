<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Serializer;

use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Message\BranchPoint;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\TimeBasedUidInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Lossless (de)normalization of a message bag, including its id and metadata.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @phpstan-import-type NormalizedMessage from MessageNormalizer
 */
final class MessageBagNormalizer implements NormalizerInterface, DenormalizerInterface, NormalizerAwareInterface, DenormalizerAwareInterface
{
    private readonly MetadataNormalizer $metadataNormalizer;

    public function __construct(
        private readonly MessageNormalizer $messageNormalizer = new MessageNormalizer(),
    ) {
        $this->metadataNormalizer = new MetadataNormalizer();
    }

    public function setNormalizer(NormalizerInterface $normalizer): void
    {
        $this->messageNormalizer->setNormalizer($normalizer);
        $this->metadataNormalizer->setNormalizer($normalizer);
    }

    public function setDenormalizer(DenormalizerInterface $denormalizer): void
    {
        $this->messageNormalizer->setDenormalizer($denormalizer);
        $this->metadataNormalizer->setDenormalizer($denormalizer);
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array{id: string, metadata: array<string, mixed>, messages: list<NormalizedMessage>, parent?: array{conversation: string, message: string|null}, continuation?: string}
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        if (!$data instanceof MessageBag) {
            throw new InvalidArgumentException(\sprintf('Expected an instance of "%s", "%s" given.', MessageBag::class, get_debug_type($data)));
        }

        $normalized = [
            'id' => $data->getId()->toRfc4122(),
            'metadata' => $this->metadataNormalizer->normalize($data->getMetadata()->all(), $format, $context),
            'messages' => \array_map(
                fn (MessageInterface $message): array => $this->messageNormalizer->normalize($message, $format, $context),
                $data->getMessages(),
            ),
        ];

        if (null !== $parent = $data->getParent()) {
            $normalized['parent'] = [
                'conversation' => $parent->getConversationId()->toRfc4122(),
                'message' => $parent->getMessageId()?->toRfc4122(),
            ];
        }

        if (null !== $continuation = $data->getContinuation()) {
            $normalized['continuation'] = $continuation->toRfc4122();
        }

        return $normalized;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof MessageBag;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): MessageBag
    {
        if (!\is_array($data) || !isset($data['id'], $data['messages'])) {
            throw new InvalidArgumentException('The normalized message bag must be an array with an "id" and a "messages" key.');
        }

        $messages = MessageBag::forId(self::uuid($data['id']), ...\array_map(
            fn (array $message): MessageInterface => $this->messageNormalizer->denormalize($message, MessageInterface::class, $format, $context),
            $data['messages'],
        ));

        if ([] !== ($data['metadata'] ?? [])) {
            $messages->getMetadata()->set($this->metadataNormalizer->denormalize($data['metadata'], $format, $context));
        }

        if (isset($data['parent']['conversation'])) {
            $messageId = isset($data['parent']['message']) ? self::uuid($data['parent']['message']) : null;
            $messages = $messages->withParent(new BranchPoint(self::uuid($data['parent']['conversation']), $messageId));
        }

        if (isset($data['continuation'])) {
            $messages = $messages->withContinuation(self::uuid($data['continuation']));
        }

        return $messages;
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return MessageBag::class === $type;
    }

    public function getSupportedTypes(?string $format): array
    {
        return [
            MessageBag::class => true,
        ];
    }

    private static function uuid(string $id): AbstractUid&TimeBasedUidInterface
    {
        /** @var AbstractUid&TimeBasedUidInterface&Uuid $uuid */
        $uuid = Uuid::fromString($id);

        return $uuid;
    }
}
