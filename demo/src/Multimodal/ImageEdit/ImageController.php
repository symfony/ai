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

use App\Conversation\Conversations;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves the pictures of the current conversation, which would bloat the live component and the Mercure updates as data URLs.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsController]
final class ImageController
{
    public function __construct(
        private readonly Conversations $conversations,
    ) {
    }

    public function __invoke(string $id): Response
    {
        foreach ($this->conversations->load('image_edit')->getMessages() as $message) {
            if ($message->getId()->toRfc4122() !== $id) {
                continue;
            }

            $picture = Pictures::of($message);
            if (null === $picture) {
                break;
            }

            return new Response($picture->asBinary(), 200, [
                'Content-Type' => $picture->getFormat(),
                'Cache-Control' => 'private, max-age=3600, immutable',
            ]);
        }

        throw new NotFoundHttpException(\sprintf('No picture "%s" in the current conversation.', $id));
    }
}
