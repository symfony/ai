<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// Stands in for cursor-agent: records what it receives and replays a fixture.
$arguments = array_slice($_SERVER['argv'], 1);
$directory = getenv('FAKE_CURSOR_DIRECTORY');

file_put_contents($directory.'/arguments', implode("\n", $arguments));
file_put_contents($directory.'/stdin', stream_get_contents(\STDIN));

if ('unknown' === $arguments[array_search('--model', $arguments, true) + 1]) {
    fwrite(\STDERR, 'Cannot use this model: unknown.');
    exit(1);
}

readfile(__DIR__.'/tool_use.jsonl');
