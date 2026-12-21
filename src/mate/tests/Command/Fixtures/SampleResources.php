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

use Symfony\AI\Mate\Attribute\MateResource;
use Symfony\AI\Mate\Attribute\MateResourceTemplate;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\AI\Mate\Exception\RuntimeException;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class SampleResources
{
    #[MateResource(
        uri: 'sample://greeting',
        name: 'sample-greeting',
        description: 'A static greeting resource for tests',
        mimeType: 'text/plain',
    )]
    public function getGreeting(): string
    {
        return 'Hello from the Mate test fixture!';
    }

    #[MateResource(
        uri: 'sample://payload',
        name: 'sample-payload',
        description: 'A resource whose body is an encoded structure',
        mimeType: 'application/json',
    )]
    public function getPayload(): string
    {
        return ResponseEncoder::encode(['answer' => 42, 'nested' => ['ok' => true]]);
    }

    #[MateResource(
        uri: 'sample://log',
        name: 'sample-log',
        description: 'A resource whose body holds text captured from an application',
        mimeType: 'text/plain',
    )]
    public function getLog(): string
    {
        return "Upload of <error>invoice</error>\e]52;c;aGVsbG8=\x07 failed\e[2J\r\nin C:\\<tmp>\tdone";
    }

    /**
     * @return array{uri: string, mimeType: string, text: string}
     */
    #[MateResource(
        uri: 'sample://described',
        name: "sample-<error>described</error>\e[2J",
        description: "Metadata of <error>an extension</error>\e[2J",
        mimeType: 'text/plain',
    )]
    public function getDescribed(): array
    {
        return [
            'uri' => "sample://described/<error>x</error>\e[2J",
            'mimeType' => "text/<error>x</error>\e[2J",
            'text' => 'described',
        ];
    }

    #[MateResource(
        uri: 'sample://broken',
        name: 'sample-broken',
        description: 'A resource whose handler always throws',
        mimeType: 'text/plain',
    )]
    public function getBroken(): string
    {
        throw new RuntimeException("Upload of <error>invoice</error>\e]52;c;aGVsbG8=\x07 failed\e[2J");
    }

    /**
     * @return array{uri: string, mimeType: string, text: string}
     */
    #[MateResourceTemplate(
        uriTemplate: 'sample://echo/{message}',
        name: 'sample-echo',
        description: 'Echoes the message back as a resource',
        mimeType: 'text/plain',
    )]
    public function getEcho(string $message): array
    {
        return [
            'uri' => "sample://echo/{$message}",
            'mimeType' => 'text/plain',
            'text' => "echo: {$message}",
        ];
    }
}
