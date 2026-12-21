<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Agents\Mcp\ResourceTemplates;

use Mcp\Server\Capability\Attribute\McpResourceTemplate;
use Mcp\Server\Exception\ResourceNotFoundException;

class CurrentTimeResourceTemplate
{
    /**
     * @return array{uri: string, mimeType: string, text: string}
     */
    #[McpResourceTemplate(
        uriTemplate: 'time://{timezone}',
        name: 'time-by-timezone',
        description: 'Current time in an IANA timezone, with the slash percent-encoded, e.g. time://UTC or time://Europe%2FBerlin',
        mimeType: 'text/plain',
    )]
    public function getTimeByTimezone(string $timezone): array
    {
        // the SDK passes template variables without percent-decoding them, see https://github.com/modelcontextprotocol/php-sdk/issues/827
        $name = rawurldecode($timezone);
        $uri = 'time://'.$timezone;

        try {
            $time = (new \DateTime('now', new \DateTimeZone($name)))->format('Y-m-d H:i:s T');
        } catch (\DateInvalidTimeZoneException) {
            throw new ResourceNotFoundException($uri);
        }

        return [
            'uri' => $uri,
            'mimeType' => 'text/plain',
            'text' => $time,
        ];
    }
}
