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

use App\Conversation\Conversations;
use App\Structured\Recipe\Data\Recipe;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class Chat
{
    private const CHAT = 'recipe';

    public function __construct(
        private readonly Conversations $conversations,
        #[Autowire(service: 'ai.message_store.cache.shared_conversations')]
        private readonly MessageStoreInterface $messageStore,
        #[Autowire(service: 'ai.agent.recipe')]
        private readonly AgentInterface $agent,
    ) {
    }

    public function getRecipe(): ?Recipe
    {
        $recipe = array_last($this->loadMessages()->getMessages())?->getMetadata()->get('recipe');

        return $recipe instanceof Recipe ? $recipe : null;
    }

    public function submitMessage(string $message): void
    {
        $this->messageStore->save($this->loadMessages()->with(Message::ofUser($message)));
    }

    public function isAwaitingRecipe(): bool
    {
        return $this->loadMessages()->isLastMessageFrom(Role::User);
    }

    /**
     * Streams the recipe as it is generated, yielding a progressively populated Recipe
     * for each partial snapshot and storing the final recipe in the conversation.
     *
     * @return \Generator<int, Recipe, void, Recipe>
     */
    public function getRecipeStream(MessageBag $messages): \Generator
    {
        // A reconnecting or stale SSE connection finds the recipe generated already
        if (!$messages->isLastMessageFrom(Role::User)) {
            return new Recipe();
        }

        $execution = $this->agent->call($messages, [
            'stream' => true,
            'response_format' => Recipe::class,
        ]);

        $recipe = new Recipe();
        foreach ($execution->asStreamedObject() as $partial) {
            \assert($partial instanceof Recipe);
            $recipe = $partial;

            yield $recipe;
        }

        // the agent stored the recipe as JSON, replacing it under its ID keeps the conversation readable
        $messages = $execution->getMessages();
        $answerId = $messages->latestAs(Role::Assistant)->getId();
        $assistantMessage = Message::ofAssistant($recipe->toString())->withId($answerId);
        $assistantMessage->getMetadata()->add('recipe', $recipe);

        $this->messageStore->save($messages->replace($answerId, $assistantMessage));

        return $recipe;
    }

    public function fail(MessageBag $messages): void
    {
        $this->messageStore->save($this->messageStore->load($messages->getId())->with(Message::ofAssistant('Sorry, something went wrong. Please try again.')));
    }

    public function reset(): void
    {
        $this->conversations->reset(self::CHAT);
    }

    public function loadMessages(): MessageBag
    {
        return $this->conversations->load(self::CHAT);
    }
}
