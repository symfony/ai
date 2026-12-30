<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Test\Replay;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Test\Replay\HttpCassette;

final class HttpCassetteTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/ai-cassette-'.bin2hex(random_bytes(6)).'.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testExistsReflectsTheFile()
    {
        $cassette = new HttpCassette($this->path);
        $this->assertFalse($cassette->exists());

        $cassette->record('POST', 'https://example.com', [], 200, [], '{}');
        $this->assertTrue($cassette->exists());
    }

    public function testRecordRedactsSensitiveHeadersAndKeepsBody()
    {
        $cassette = new HttpCassette($this->path);
        $cassette->record(
            'POST',
            'https://api.mistral.ai/v1/chat/completions',
            [
                'auth_bearer' => 'sk-secret',
                'headers' => [
                    'Authorization' => 'Bearer sk-secret',
                    'X-Subscription-Token' => 'sk-secret',
                    'X-Amz-Security-Token' => 'session-secret',
                    'X-Amz-Sso_Bearer_Token' => 'sso-secret',
                    'Anthropic-Workspace' => 'workspace-secret',
                    'Content-Type' => 'application/json',
                ],
                'json' => ['model' => 'mistral-large-latest'],
            ],
            200,
            ['content-type' => ['application/json']],
            '{"ok":true}',
        );

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
        $request = $data['interactions'][0]['request'];

        $this->assertSame('POST', $request['method']);
        $this->assertSame(['[redacted]'], $request['headers']['authorization']);
        $this->assertSame(['[redacted]'], $request['headers']['x-subscription-token']);
        $this->assertSame(['[redacted]'], $request['headers']['x-amz-security-token']);
        $this->assertSame(['[redacted]'], $request['headers']['x-amz-sso_bearer_token']);
        $this->assertSame(['[redacted]'], $request['headers']['anthropic-workspace']);
        $this->assertSame(['application/json'], $request['headers']['content-type']);
        $this->assertSame(['model' => 'mistral-large-latest'], $request['body']);
        $this->assertArrayHasKey('signature', $request);

        $serialized = (string) file_get_contents($this->path);
        $this->assertStringNotContainsString('sk-secret', $serialized);
        $this->assertStringNotContainsString('session-secret', $serialized);
        $this->assertStringNotContainsString('sso-secret', $serialized);
        $this->assertStringNotContainsString('workspace-secret', $serialized);
    }

    public function testRecordRedactsSecretsPassedAsHeaderLinesAndResponseHeaders()
    {
        $cassette = new HttpCassette($this->path);
        $cassette->record(
            'POST',
            'https://generativelanguage.googleapis.com/v1beta/models/gemini:generateContent',
            ['headers' => ['x-goog-api-key: super-secret', 'Content-Type: application/json']],
            200,
            ['content-type' => ['application/json'], 'set-cookie' => ['session=leaky']],
            '{"ok":true}',
        );

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
        $interaction = $data['interactions'][0];

        $this->assertSame(['[redacted]'], $interaction['request']['headers']['x-goog-api-key']);
        $this->assertSame(['[redacted]'], $interaction['response']['headers']['set-cookie']);

        $serialized = (string) file_get_contents($this->path);
        $this->assertStringNotContainsString('super-secret', $serialized);
        $this->assertStringNotContainsString('session=leaky', $serialized);
    }

    #[TestWith(['anthropic-organization-id'])]
    #[TestWith(['anthropic-workspace-id'])]
    #[TestWith(['dg-project-id'])]
    #[TestWith(['x-client-ip'])]
    #[TestWith(['x-mm-request-id'])]
    #[TestWith(['x-venice-balance-usd'])]
    public function testRecordRedactsAccountResponseHeaders(string $header)
    {
        $cassette = new HttpCassette($this->path);
        $cassette->record('GET', 'https://example.com', [], 200, [$header => ['account-value']], '{"ok":true}');

        $serialized = (string) file_get_contents($this->path);
        $data = json_decode($serialized, true, flags: \JSON_THROW_ON_ERROR);

        $this->assertSame(['[redacted]'], $data['interactions'][0]['response']['headers'][$header]);
        $this->assertStringNotContainsString('account-value', $serialized);
    }

    public function testRecordDropsTraceHeadersButKeepsRateLimitHeaders()
    {
        $cassette = new HttpCassette($this->path);
        $cassette->record(
            'POST',
            'https://api.mistral.ai/v1/chat/completions',
            [],
            429,
            [
                'content-type' => ['application/json'],
                'date' => ['Sat, 15 Aug 2026 19:03:05 GMT'],
                'cf-ray' => ['a2ba750efb21d8e2-VIE'],
                'mistral-correlation-id' => ['01a006ce-6575-7811-a112-202834b45bfc'],
                'x-envoy-upstream-service-time' => ['963'],
                'llm_provider-x-amzn-requestid' => ['0b1c2d3e'],
                'x-litellm-key-spend' => ['0.0367'],
                'retry-after' => ['12'],
                'x-ratelimit-remaining-req-minute' => ['0'],
            ],
            '{"message":"rate limited"}',
        );

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
        $headers = $data['interactions'][0]['response']['headers'];

        $this->assertArrayNotHasKey('date', $headers);
        $this->assertArrayNotHasKey('cf-ray', $headers);
        $this->assertArrayNotHasKey('mistral-correlation-id', $headers);
        $this->assertArrayNotHasKey('x-envoy-upstream-service-time', $headers);
        $this->assertArrayNotHasKey('llm_provider-x-amzn-requestid', $headers);
        $this->assertArrayNotHasKey('x-litellm-key-spend', $headers);

        // read by the converters, so they have to survive
        $this->assertSame(['12'], $headers['retry-after']);
        $this->assertSame(['0'], $headers['x-ratelimit-remaining-req-minute']);
        $this->assertSame(['application/json'], $headers['content-type']);
    }

    public function testRecordStoresBodyFormat()
    {
        $cassette = new HttpCassette($this->path);
        $cassette->record('POST', 'https://example.com', [], 200, [], "data: {}\n\n", 'sse');

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);

        $this->assertSame('sse', $data['interactions'][0]['response']['body_format']);
    }

    public function testRecordElidesBinaryBodyToMetadataStub()
    {
        $cassette = new HttpCassette($this->path);
        $cassette->record('GET', 'https://example.com/speech', [], 200, ['content-type' => ['audio/mpeg']], "\x00\x01binary", 'binary');

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);

        $this->assertSame('binary', $data['interactions'][0]['response']['body_format']);
        $this->assertNull($data['interactions'][0]['response']['body']);
        $this->assertSame(8, $data['interactions'][0]['response']['body_size']);
        $this->assertSame(['audio/mpeg'], $data['interactions'][0]['response']['headers']['content-type']);
    }

    public function testNextReturnsInteractionsInOrder()
    {
        $cassette = new HttpCassette($this->path);
        $cassette->record('GET', 'https://example.com/1', [], 200, [], 'first');
        $cassette->record('GET', 'https://example.com/2', [], 201, [], 'second');

        $replay = new HttpCassette($this->path);
        $this->assertSame('first', $replay->next()['body']);
        $this->assertSame('second', $replay->next()['body']);
    }

    public function testNextThrowsWhenExhausted()
    {
        $cassette = new HttpCassette($this->path);
        $cassette->record('GET', 'https://example.com', [], 200, [], 'only');

        $replay = new HttpCassette($this->path);
        $replay->next();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is exhausted after 1 interaction(s); delete it to re-record.');
        $replay->next();
    }

    public function testRecordStubsStreamedMultipartBodyAndReplaysIt()
    {
        $file = tempnam(sys_get_temp_dir(), 'ai-upload-');
        file_put_contents($file, 'twelve bytes');

        try {
            $handle = fopen($file, 'r');
            $cassette = new HttpCassette($this->path);
            $cassette->record('POST', 'https://example.com/v1/audio/transcriptions', ['body' => ['model' => 'whisper-1', 'file' => $handle]], 200, [], '{"text":"hi"}');
            fclose($handle);

            $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
            $this->assertSame(
                ['model' => 'whisper-1', 'file' => \sprintf('[resource %s, 12 bytes]', basename($file))],
                $data['interactions'][0]['request']['body'],
            );

            $handle = fopen($file, 'r');
            $replay = new HttpCassette($this->path);
            $response = $replay->nextFor('POST', 'https://example.com/v1/audio/transcriptions', ['body' => ['model' => 'whisper-1', 'file' => $handle]]);
            fclose($handle);

            $this->assertSame('{"text":"hi"}', $response['body']);
        } finally {
            unlink($file);
        }
    }

    public function testRecordStubsStreamedBody()
    {
        $file = tempnam(sys_get_temp_dir(), 'ai-upload-');
        file_put_contents($file, 'four');

        try {
            $handle = fopen($file, 'r');
            $cassette = new HttpCassette($this->path);
            $cassette->record('POST', 'https://example.com/v1/listen', ['body' => $handle], 200, [], '{}');
            fclose($handle);

            $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
            $this->assertSame(\sprintf('[resource %s, 4 bytes]', basename($file)), $data['interactions'][0]['request']['body']);
        } finally {
            unlink($file);
        }
    }

    public function testRecordStubsIterableMultipartBodyWithoutItsBoundaryAndReplaysIt()
    {
        $body = static function (string $boundary): \Generator {
            yield "--$boundary\r\nContent-Disposition: form-data; name=\"model_id\"\r\n\r\n";
            yield "scribe_v1\r\n--$boundary--\r\n";
        };

        $cassette = new HttpCassette($this->path);
        $cassette->record('POST', 'https://example.com/v1/speech-to-text', [
            'headers' => ['Content-Type' => 'multipart/form-data; boundary=NGOU5v2R'],
            'body' => $body('NGOU5v2R'),
        ], 200, [], '{"text":"hi"}');

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
        $normalized = implode('', iterator_to_array($body('[boundary]'), false));
        $this->assertSame(\sprintf('[multipart body, %d bytes, xxh128 %s]', \strlen($normalized), hash('xxh128', $normalized)), $data['interactions'][0]['request']['body']);

        $replay = new HttpCassette($this->path);
        $response = $replay->nextFor('POST', 'https://example.com/v1/speech-to-text', [
            'headers' => ['Content-Type' => 'multipart/form-data; boundary=zYfdabFE'],
            'body' => $body('zYfdabFE'),
        ]);

        $this->assertSame('{"text":"hi"}', $response['body']);
    }

    public function testRecordReplacesConfiguredValuesAndReplaysWithThePlaceholders()
    {
        $cassette = new HttpCassette($this->path, [
            'my-resource.openai.azure.com' => 'your-resource.openai.azure.com',
            'vs_real123456' => 'vs_test',
        ]);
        $cassette->record(
            'POST',
            'https://my-resource.openai.azure.com/openai/responses',
            ['json' => ['tools' => [['vector_store_ids' => ['vs_real123456']]]]],
            200,
            ['x-resource' => ['my-resource.openai.azure.com']],
            '{"vector_store_id":"vs_real123456"}',
        );

        $contents = (string) file_get_contents($this->path);
        $this->assertStringNotContainsString('my-resource', $contents);
        $this->assertStringNotContainsString('vs_real123456', $contents);

        $replay = new HttpCassette($this->path);
        $response = $replay->nextFor('POST', 'https://your-resource.openai.azure.com/openai/responses', [
            'json' => ['tools' => [['vector_store_ids' => ['vs_test']]]],
        ]);

        $this->assertSame('{"vector_store_id":"vs_test"}', $response['body']);
        $this->assertSame(['your-resource.openai.azure.com'], $response['headers']['x-resource']);
    }

    public function testRecordStubsBinaryStringBodyAndReplaysIt()
    {
        $binary = "\x89PNG\x00\xff";

        $cassette = new HttpCassette($this->path);
        $cassette->record('POST', 'https://example.com/models/vit', ['body' => $binary], 200, [], '[]');

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame(\sprintf('[binary body, 6 bytes, xxh128 %s]', hash('xxh128', $binary)), $data['interactions'][0]['request']['body']);

        $replay = new HttpCassette($this->path);
        $this->assertSame('[]', $replay->nextFor('POST', 'https://example.com/models/vit', ['body' => $binary])['body']);
    }

    public function testRecordRedactsCredentialParametersAndReplaysWithPlaceholder()
    {
        $cassette = new HttpCassette($this->path);
        $cassette->record('POST', 'https://api.tavily.com/search', [
            'headers' => ['xi-api-key' => 'sk-secret'],
            'query' => ['access_token' => 'sk-secret', 'q' => 'Berlin'],
            'json' => ['api_key' => 'sk-secret', 'query' => 'Berlin'],
        ], 200, [], '{}');

        $contents = (string) file_get_contents($this->path);
        $this->assertStringNotContainsString('sk-secret', $contents);

        $data = json_decode($contents, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame(['[redacted]'], $data['interactions'][0]['request']['headers']['xi-api-key']);
        $this->assertSame(['api_key' => '[redacted]', 'query' => 'Berlin'], $data['interactions'][0]['request']['body']);

        $replay = new HttpCassette($this->path);
        $response = $replay->nextFor('POST', 'https://api.tavily.com/search', [
            'query' => ['access_token' => 'sk-replay', 'q' => 'Berlin'],
            'json' => ['api_key' => 'sk-replay', 'query' => 'Berlin'],
        ]);

        $this->assertSame('{}', $response['body']);
    }

    public function testRecordKeepsTheCassetteWhenAnInteractionCannotBeEncoded()
    {
        $cassette = new HttpCassette($this->path);
        $cassette->record('POST', 'https://example.com', ['json' => ['kept' => true]], 200, [], '{}');
        $recorded = file_get_contents($this->path);

        try {
            // NAN cannot be encoded. Writing must fail loudly rather than truncate the file and
            // destroy what was already recorded.
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Cannot encode cassette');

            $cassette->record('POST', 'https://example.com', ['json' => ['value' => \NAN]], 200, [], '{}');
        } finally {
            $this->assertSame($recorded, file_get_contents($this->path));
        }
    }

    #[DataProvider('committedExampleCassettes')]
    public function testCommittedCassettesReproduceTheirOwnRequestSignature(string $cassettePath)
    {
        // A cassette that cannot reproduce its own signature no longer describes the bytes that
        // were sent: the body was rewritten after the signature was computed. The legacy path is
        // lenient enough to replay it anyway (it decodes and ksorts both sides), so this is the
        // only thing standing between a retyped payload and a green suite.
        $cassette = json_decode(file_get_contents($cassettePath), true);
        $this->assertIsArray($cassette, $cassettePath);

        // The committed body is already redacted, so recomputing it through the default rule set
        // has to be a no-op for the signature to reproduce. That is the property under test: a
        // redacted body signs to what the cassette stores.
        $writer = new HttpCassette($cassettePath);

        $redact = new \ReflectionMethod(HttpCassette::class, 'redactRequest');

        foreach ($cassette['interactions'] as $index => $interaction) {
            $request = $interaction['request'];
            $options = \array_key_exists('body', $request) ? ['body' => $request['body']] : [];

            $recomputed = $redact->invoke($writer, $request['method'], $request['url'], $options);

            $this->assertSame(
                $request['signature'],
                $recomputed['signature'],
                \sprintf('%s interaction #%d: the stored signature does not match its own body.', basename($cassettePath), $index),
            );
        }
    }

    public static function committedExampleCassettes(): iterable
    {
        yield 'agent/multi-turn-thinking-stream' => [\dirname(__DIR__, 3).'/../../examples/tests/fixtures/agent/multi-turn-thinking-stream.json'];
    }
}
