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

class CurrentTimeResourceTemplate
{
    /**
     * @return array{uri: string, mimeType: string, text: string}
     */
    #[McpResourceTemplate(uriTemplate: 'time://{timezone}', name: 'time-by-timezone')]
    public function getTimeByTimezone(string $timezone): array
    {
        try {
            $time = (new \DateTime('now', new \DateTimeZone($timezone)))->format('Y-m-d H:i:s T');
        } catch (\Exception $e) {
            $time = 'Invalid timezone: '.$timezone;
        }

        return [
            'uri' => "time://$timezone",
            'mimeType' => 'text/plain',
            'text' => $time,
        ];
    }
}
