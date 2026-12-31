<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Azure\Tests\OpenAi;

use Symfony\AI\Platform\Bridge\Azure\OpenAi\WhisperModelClient;
use Symfony\AI\Platform\Bridge\OpenAi\Whisper;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Test\SpeechModelClientOptionsTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class WhisperModelClientOptionsTest extends SpeechModelClientOptionsTestCase
{
    public static function wireFields(): array
    {
        return [
            PlatformOptions::LANGUAGE => 'language',
            PlatformOptions::TEMPERATURE => 'temperature',
        ];
    }

    protected function sendRequest(array $options): array
    {
        $sent = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $httpOptions) use (&$sent): JsonMockResponse {
            $sent = self::readMultipartFields($httpOptions);

            return new JsonMockResponse(['text' => 'Hallo']);
        });

        (new WhisperModelClient($httpClient, 'test.azure.com', 'whspr', '2023-12', 'test-key'))->request(new Whisper('whisper-1'), ['file' => 'audio-data'], $options);

        return $sent;
    }

    /**
     * @param array<string, mixed> $httpOptions
     *
     * @return array<string, float|string>
     */
    private static function readMultipartFields(array $httpOptions): array
    {
        $body = '';
        while ('' !== $chunk = $httpOptions['body'](8192)) {
            $body .= $chunk;
        }

        preg_match_all('/name="([^"]+)"[^\r\n]*\r\n(?:[^\r\n]+\r\n)*\r\n(.*?)\r\n--/s', $body, $matches, \PREG_SET_ORDER);

        $fields = [];
        foreach ($matches as [, $name, $value]) {
            $fields[$name] = is_numeric($value) ? (float) $value : $value;
        }

        return $fields;
    }
}
