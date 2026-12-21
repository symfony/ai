<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Agents\Mcp\Resources;

use Mcp\Server\Capability\Attribute\McpResource;

class CurrentTimeResource
{
    /**
     * @return array{uri: string, mimeType: string, text: string}
     */
    #[McpResource(uri: 'time://current', name: 'current-time-resource', mimeType: 'text/plain')]
    public function getCurrentTimeResource(): array
    {
        return [
            'uri' => 'time://current',
            'mimeType' => 'text/plain',
            'text' => (new \DateTime('now'))->format('Y-m-d H:i:s T'),
        ];
    }
}
