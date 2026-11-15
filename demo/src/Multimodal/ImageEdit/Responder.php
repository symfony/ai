<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Multimodal\ImageEdit;

use App\Conversation\ResponderInterface;
use App\Conversation\Turn;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Edits the latest picture of the conversation, in the worker since that takes up to a minute.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsTaggedItem('image_edit')]
final class Responder implements ResponderInterface
{
    private const MODEL = 'gpt-image-2';

    public function __construct(
        #[Autowire(service: 'ai.platform.openai')]
        private readonly PlatformInterface $platform,
    ) {
    }

    public function respond(Turn $turn): MessageBag
    {
        $picture = Pictures::latest($turn->messages);
        $instruction = $turn->messages->latestAs(Role::User)->asText();

        if (null === $picture || null === $instruction) {
            return $turn->messages->with(Message::ofAssistant('Please start with a picture and an instruction.'));
        }

        $result = $this->platform->invoke(self::MODEL, $instruction, [
            // Edits regularly take longer than the default idle timeout of 60 seconds
            PlatformOptions::HTTP_OPTIONS => ['timeout' => 300],
            PlatformOptions::PROVIDER_OPTIONS => [
                'image' => $picture,
                'output_format' => 'jpeg',
                'quality' => 'medium',
            ],
        ])->getResult();

        if (!$result instanceof BinaryResult) {
            throw new \UnexpectedValueException(\sprintf('Expected a picture, got "%s".', get_debug_type($result)));
        }

        $response = Message::ofAssistant('Here you go.');
        $response->getMetadata()->add('picture', $result->toDataUri());

        return $turn->messages->with($response);
    }
}
