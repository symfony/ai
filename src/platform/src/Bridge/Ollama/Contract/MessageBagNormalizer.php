<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Ollama\Contract;

use Symfony\AI\Platform\Bridge\Ollama\Ollama;
use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\Contract\Normalizer\ModelContractNormalizer;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;

/**
 * The bridge sends no tool call ids, so Ollama links the answers to their calls by order, but a resumed round stores the later answers last.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class MessageBagNormalizer extends ModelContractNormalizer implements NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    /**
     * @param MessageBag $data
     *
     * @return array{messages: array<string, mixed>, model: string}
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        $messages = [];
        $toolCalls = [];
        $answers = [];
        foreach ([...$data->getMessages(), null] as $message) {
            if ($message instanceof ToolCallMessage && [] !== $toolCalls) {
                $answers[] = $message;

                continue;
            }

            array_push($messages, ...self::inCallOrder($toolCalls, $answers));
            $toolCalls = $message instanceof AssistantMessage ? array_values($message->getToolCalls()) : [];
            $answers = [];

            if (null !== $message) {
                $messages[] = $message;
            }
        }

        return [
            'messages' => $this->normalizer->normalize($messages, $format, $context),
            'model' => $context[Contract::CONTEXT_MODEL]->getName(),
        ];
    }

    protected function supportedDataClass(): string
    {
        return MessageBag::class;
    }

    protected function supportsModel(Model $model): bool
    {
        return $model instanceof Ollama;
    }

    /**
     * @param list<ToolCall>        $toolCalls
     * @param list<ToolCallMessage> $answers
     *
     * @return list<ToolCallMessage>
     */
    private static function inCallOrder(array $toolCalls, array $answers): array
    {
        $positions = [];
        $answered = [];
        foreach ($answers as $i => $answer) {
            $positions[$i] = \count($toolCalls) + $i;
            foreach ($toolCalls as $position => $toolCall) {
                if (!isset($answered[$position]) && $toolCall->getId() === $answer->getToolCall()->getId()) {
                    $answered[$position] = true;
                    $positions[$i] = $position;

                    break;
                }
            }
        }

        asort($positions);

        return array_map(static fn (int $i): MessageInterface => $answers[$i], array_keys($positions));
    }
}
