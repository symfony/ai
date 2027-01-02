<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Knowledge;

use App\Conversation\Conversations;
use App\Conversation\ConversationTrait;
use Symfony\AI\Platform\Message\Message;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('knowledge')]
final class TwigComponent
{
    use ConversationTrait;
    use DefaultActionTrait;

    private const CHAT = 'knowledge';

    #[LiveProp(writable: true)]
    public ?string $message = null;

    /**
     * @var list<string>
     */
    #[LiveProp]
    public array $sources = [];

    public function __construct(
        private readonly Conversations $conversations,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function mount(): void
    {
        // "?sources=blog,wikipedia" preselects sources, every source is on otherwise
        $selected = explode(',', $this->requestStack->getMainRequest()?->query->getString('sources') ?? '');
        $sources = array_values(array_filter(Source::cases(), static fn (Source $source): bool => \in_array($source->value, $selected, true)));

        $this->sources = \array_map(static fn (Source $source): string => $source->value, [] !== $sources ? $sources : Source::cases());
    }

    /**
     * @return list<Source>
     */
    public function getAvailableSources(): array
    {
        return Source::cases();
    }

    #[LiveAction]
    public function toggle(#[LiveArg] string $source): void
    {
        $toggled = Source::from($source);
        $selected = \array_map(Source::from(...), $this->sources);

        if (\in_array($toggled, $selected, true)) {
            $selected = array_filter($selected, static fn (Source $source): bool => $source !== $toggled);
        } else {
            $selected[] = $toggled;
        }

        // keeps the order of the toggles
        $this->sources = array_values(\array_map(
            static fn (Source $source): string => $source->value,
            array_filter(Source::cases(), static fn (Source $source): bool => \in_array($source, $selected, true)),
        ));
    }

    #[LiveAction]
    public function submit(): void
    {
        if (null === $this->message || '' === trim($this->message)) {
            return;
        }

        $tools = array_merge(['clock'], ...\array_map(static fn (string $source): array => Source::from($source)->getTools(), $this->sources));
        $this->conversations->ask(self::CHAT, Message::ofUser($this->message), ['tools' => $tools]);

        $this->message = null;
    }

    #[LiveAction]
    public function reset(): void
    {
        $this->conversations->reset(self::CHAT);
    }
}
