<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor;

use Symfony\AI\Platform\Exception\RuntimeException;

/**
 * An empty workspace whose permission rules deny every tool that touches the machine.
 *
 * This matters because the "ask" mode of the CLI is not enough on its own: it still runs
 * shell commands and reads files outside of the workspace.
 *
 * @author Gumbraise
 */
final class Sandbox
{
    public function __construct(
        private readonly ?string $directory = null,
    ) {
    }

    /**
     * Creates the workspace, or restores its rules, and returns its path.
     */
    public function prepare(): string
    {
        $directory = $this->directory ?? $this->getDefaultDirectory();
        $configDirectory = $directory.'/.cursor';

        if (!is_dir($configDirectory) && !@mkdir($configDirectory, 0700, true) && !is_dir($configDirectory)) {
            throw new RuntimeException(\sprintf('Unable to create the Cursor sandbox "%s".', $directory));
        }

        // The default location is in a shared temporary directory on some systems.
        if (is_link($directory) || is_link($configDirectory) || (\function_exists('posix_geteuid') && fileowner($directory) !== posix_geteuid())) {
            throw new RuntimeException(\sprintf('The Cursor sandbox "%s" does not belong to the current user.', $directory));
        }

        $file = $configDirectory.'/cli.json';
        $rules = json_encode(['permissions' => ['allow' => [], 'deny' => $this->getDenyRules()]], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);

        if (!is_file($file) || file_get_contents($file) !== $rules) {
            // Written aside then renamed: a concurrent run must never read a partial file.
            $temporary = $file.'.'.bin2hex(random_bytes(6));

            if (false === file_put_contents($temporary, $rules) || !rename($temporary, $file)) {
                throw new RuntimeException(\sprintf('Unable to write the permission rules of the Cursor sandbox "%s".', $directory));
            }
        }

        return $directory;
    }

    private function getDefaultDirectory(): string
    {
        return sys_get_temp_dir().'/symfony-ai-cursor-'.(\function_exists('posix_geteuid') ? posix_geteuid() : 'sandbox');
    }

    /**
     * @return list<string>
     */
    private function getDenyRules(): array
    {
        $rules = ['Shell(*)', 'WebFetch(*)', 'Mcp(*:*)'];

        // Windows paths start with a drive letter, other systems with a slash.
        $roots = ['', '/', ...array_map(static fn (string $drive): string => $drive.':/', range('A', 'Z'))];

        foreach ($roots as $root) {
            $rules[] = 'Read('.$root.'**)';
            $rules[] = 'Write('.$root.'**)';
        }

        return $rules;
    }
}
