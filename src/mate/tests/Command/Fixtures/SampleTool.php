<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Tests\Command\Fixtures;

use Symfony\AI\Mate\Attribute\MateTool;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\AI\Mate\Exception\RuntimeException;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class SampleTool
{
    /**
     * @param int  $a      First addend
     * @param int  $b      Second addend
     * @param bool $negate Negate the result
     */
    #[MateTool(name: 'sample-add', title: 'Sample Add', description: 'Add two integers')]
    public function add(int $a, int $b = 0, bool $negate = false): string
    {
        $sum = $a + $b;
        if ($negate) {
            $sum = -$sum;
        }

        return ResponseEncoder::encode(['sum' => $sum]);
    }

    /**
     * @param string $text Text returned verbatim
     */
    #[MateTool(name: 'sample-echo', title: 'Sample Echo', description: 'Return plain text')]
    public function echoText(string $text): string
    {
        return $text;
    }

    /**
     * @param string $sku     Article number
     * @param string ...$tags Extra tags
     */
    #[MateTool(name: 'sample-tags', title: 'Sample Tags', description: 'Collect variadic tags')]
    public function tags(string $sku, string ...$tags): string
    {
        return ResponseEncoder::encode(['sku' => $sku, 'tags' => $tags]);
    }

    /**
     * @param int $size Length of the generated payload string
     */
    #[MateTool(name: 'sample-blob', title: 'Sample Blob', description: 'Return a nested payload of a given size')]
    public function blob(int $size): string
    {
        return ResponseEncoder::encode(['blob' => str_repeat('x', $size)]);
    }

    #[MateTool(name: 'sample-fail', title: 'Sample Fail', description: 'Always throws')]
    public function fail(): string
    {
        throw new RuntimeException('Sample tool failure');
    }

    /**
     * @param string $message Message of the exception
     */
    #[MateTool(name: 'sample-throw', title: 'Sample Throw', description: "Throws <error>the given message</error>\e[2J")]
    public function throwMessage(string $message): string
    {
        throw new RuntimeException($message);
    }
}
