<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Structured\Recipe;

use App\Structured\Recipe\Data\Recipe;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ServerEvent;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('recipe')]
final class TwigComponent extends AbstractController
{
    use DefaultActionTrait;

    #[LiveProp(writable: true)]
    public ?string $message = null;

    public function __construct(
        private readonly Chat $chat,
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.debug%')]
        private readonly bool $debug,
    ) {
    }

    public function getRecipe(): ?Recipe
    {
        return $this->chat->getRecipe();
    }

    public function isAwaitingRecipe(): bool
    {
        return $this->chat->isAwaitingRecipe();
    }

    #[LiveAction]
    public function submit(): void
    {
        if (null === $this->message || '' === trim($this->message)) {
            return;
        }

        $this->chat->submitMessage($this->message);

        $this->message = null;
    }

    public function streamContent(Request $request): EventStreamResponse
    {
        // The conversation ID is kept in the session, so load the messages while the real
        // session is still available.
        $messages = $this->chat->loadMessages();

        $actualSession = $request->getSession();

        // Overriding the session prevents the framework from calling save() on the actual
        // session, which fixes the "Failed to start the session because headers have already
        // been sent" error once the streamed body has started sending output.
        $request->setSession(new Session(new MockArraySessionStorage()));

        return new EventStreamResponse(function () use ($request, $actualSession, $messages) {
            $request->setSession($actualSession);

            try {
                foreach ($this->chat->getRecipeStream($messages) as $recipe) {
                    yield new ServerEvent(explode("\n", $this->renderBlockView('components/_recipe_stream.html.twig', 'update', ['recipe' => $recipe])));
                }
            } catch (\Throwable $exception) {
                $this->logger->error('Generating the recipe failed: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);
                // answers the question, so the browser does not reconnect and generate the recipe again
                $this->chat->fail($messages);

                yield new ServerEvent(explode("\n", $this->renderBlockView('components/_recipe_stream.html.twig', 'failed', ['error' => $this->debug ? $exception->getMessage() : null])));
            }

            yield new ServerEvent(explode("\n", $this->renderBlockView('components/_recipe_stream.html.twig', 'end')));
        });
    }

    #[LiveAction]
    public function reset(): void
    {
        $this->chat->reset();
    }
}
