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

/**
 * A source the knowledge agent can draw from, each switched on with the tools it brings.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
enum Source: string
{
    case Blog = 'blog';
    case Wikipedia = 'wikipedia';
    case YouTube = 'youtube';
    case Document = 'document';

    public function getLabel(): string
    {
        return match ($this) {
            self::Blog => 'Symfony Blog',
            self::Wikipedia => 'Wikipedia',
            self::YouTube => 'YouTube',
            self::Document => 'Document OCR',
        };
    }

    public function getIcon(): string
    {
        return match ($this) {
            self::Blog => 'symfony',
            self::Wikipedia => 'wikipedia',
            self::YouTube => 'youtube',
            self::Document => 'document',
        };
    }

    /**
     * @return list<string>
     */
    public function getTools(): array
    {
        return match ($this) {
            self::Blog => ['similarity_search'],
            self::Wikipedia => ['wikipedia_search', 'wikipedia_article'],
            self::YouTube => ['youtube_search', 'youtube_transcript'],
            self::Document => ['document_read'],
        };
    }

    public static function ofTool(string $tool): ?self
    {
        foreach (self::cases() as $source) {
            if (\in_array($tool, $source->getTools(), true)) {
                return $source;
            }
        }

        return null;
    }
}
