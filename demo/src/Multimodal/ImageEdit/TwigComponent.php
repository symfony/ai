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
use App\Conversation\ConversationTrait;
use App\Multimodal\Crop\Preset\PresetImage;
use App\Multimodal\Crop\Preset\PresetImageRegistry;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Message;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('image_edit')]
final class TwigComponent
{
    use ConversationTrait;
    use DefaultActionTrait;

    private const CHAT = 'image_edit';

    #[LiveProp(writable: true)]
    public ?string $message = null;

    /**
     * The sample picture to start with, before the first edit.
     */
    #[LiveProp]
    public ?string $presetId = null;

    public function __construct(
        private readonly Conversations $conversations,
        private readonly PresetImageRegistry $presets,
    ) {
    }

    /**
     * @return array<string, PresetImage>
     */
    public function getPresets(): array
    {
        return $this->presets->all();
    }

    public function canSubmit(): bool
    {
        return null !== $this->presetId || null !== Pictures::latest($this->conversations->load(self::CHAT));
    }

    #[LiveAction]
    public function selectPreset(#[LiveArg] string $id): void
    {
        $this->presets->get($id);
        $this->presetId = $id;
    }

    #[LiveAction]
    public function submit(): void
    {
        if (null === $this->message || '' === trim($this->message)) {
            return;
        }

        if (null !== $this->presetId) {
            $this->conversations->reset(self::CHAT);
            $this->conversations->ask(self::CHAT, Message::ofUser(trim($this->message), Image::fromDataUrl($this->presets->loadAsDataUrl($this->presetId))));
        } elseif ($this->canSubmit()) {
            $this->conversations->ask(self::CHAT, Message::ofUser(trim($this->message)));
        }

        $this->message = null;
        $this->presetId = null;
    }

    #[LiveAction]
    public function reset(): void
    {
        $this->conversations->reset(self::CHAT);
        $this->message = null;
        $this->presetId = null;
    }
}
