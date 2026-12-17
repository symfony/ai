<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Command;

/**
 * Keep in sync with src/ai-bundle/src/Command/ConsoleText.php.
 *
 * @author Grégoire Pineau <lyrixx@lyrixx.info>
 *
 * @internal
 */
final class ConsoleText
{
    public static function toPlainText(string $value): string
    {
        // "<" opens every tag; not OutputFormatter::escape() nor "\>", which differ across the supported symfony/console versions
        return addcslashes(self::stripControlCharacters($value), '<');
    }

    /**
     * For text that the console escapes itself, like the messages of SymfonyStyle::error().
     */
    public static function stripControlCharacters(string $value): string
    {
        // scrub first, so that control characters are stripped as whole code points
        return preg_replace('/[\x00-\x08\x0B-\x1F\x7F-\x{9F}]/u', '', mb_scrub($value, 'UTF-8'));
    }
}
