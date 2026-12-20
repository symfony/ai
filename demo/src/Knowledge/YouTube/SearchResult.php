<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Knowledge\YouTube;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class SearchResult implements \JsonSerializable
{
    public function __construct(
        public readonly string $videoId,
        public readonly string $title,
        public readonly ?string $channel = null,
        public readonly ?string $duration = null,
        public readonly ?string $published = null,
    ) {
    }

    public function getThumbnail(): string
    {
        return \sprintf('https://i.ytimg.com/vi/%s/mqdefault.jpg', $this->videoId);
    }

    /**
     * @return array{video_id: string, title: string, channel: string|null, duration: string|null, published: string|null}
     */
    public function jsonSerialize(): array
    {
        return [
            'video_id' => $this->videoId,
            'title' => $this->title,
            'channel' => $this->channel,
            'duration' => $this->duration,
            'published' => $this->published,
        ];
    }
}
