<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Conversation;

use App\Conversation\Turn;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Model;
use Symfony\Component\Uid\UuidV7;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * A turn that renders what a responder publishes with stand-ins for the Turbo Streams, to compare them as plain text.
 */
trait TurnTrait
{
    /**
     * @var list<string>
     */
    private array $published = [];

    private static function conversation(MessageInterface ...$messages): MessageBag
    {
        return MessageBag::forId(UuidV7::fromString('019a1b2c-3d4e-7f00-8a00-000000000001'), ...$messages);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function turn(MessageBag $messages, string $template, array $options = []): Turn
    {
        $twig = new Environment(new ArrayLoader(['reply' => $template]), ['autoescape' => false]);

        return new Turn($messages, $options, function (string $block, array $context) use ($twig): void {
            $this->published[] = $twig->load('reply')->renderBlock($block, $context);
        });
    }

    /**
     * @param list<Progress|Result>|\Closure(): \Generator            $updates
     * @param (\Closure(MessageBag, array<string, mixed>): void)|null $onCall
     */
    private static function agent(array|\Closure $updates, ?\Closure $onCall = null): AgentInterface
    {
        $factory = \is_array($updates) ? static fn (): \Generator => yield from $updates : $updates;

        return new class($factory, $onCall) implements AgentInterface {
            public function __construct(
                private readonly \Closure $factory,
                private readonly ?\Closure $onCall,
            ) {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                \assert($input instanceof MessageBag);
                if (null !== $this->onCall) {
                    ($this->onCall)($input, $options);
                }

                return new Execution($this->factory, $options['stream'] ?? false);
            }

            public function getModel(): string|Model|null
            {
                return null;
            }

            public function getName(): string
            {
                return 'test';
            }
        };
    }
}
