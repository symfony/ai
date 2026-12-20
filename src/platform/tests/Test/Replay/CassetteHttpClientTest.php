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
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\Stream\SseStream;
use Symfony\AI\Platform\Test\Replay\CassetteHttpClient;
use Symfony\AI\Platform\Test\Replay\HttpCassette;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CassetteHttpClientTest extends TestCase
{
    private const CONTENT_TYPE_HEADER = 'content-type';
    private const GET_METHOD = 'GET';
    private const INPUT_KEY = 'input';
    private const INPUT_VALUE = 'Hello';
    private const JSON_CONTENT_TYPE = 'application/json';
    private const QUERY_MODEL_KEY = 'model';
    private const TEMPERATURE_KEY = 'temperature';
    private const RECORDED_MODEL = 'recorded-model';
    private const REPLAYED_MODEL = 'replayed-model';
    private const REPLAY_RESPONSE = '{"ok":true}';
    private const RECORDED_TEMPERATURE = 1.0;
    private const REPLAYED_TEMPERATURE = 1;
    private const REQUEST_URL = 'https://example.com/chat';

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

    public function testRecordsRealResponseAndReturnsBufferedCopy()
    {
        $realClient = new MockHttpClient(new JsonMockResponse(['foo' => 'bar']));
        $client = new CassetteHttpClient(new HttpCassette($this->path), $realClient, true);

        $response = $client->request('POST', 'https://api.mistral.ai/v1/chat/completions', [
            'auth_bearer' => 'sk-secret',
            'json' => ['model' => 'mistral-large-latest'],
        ]);

        $this->assertSame(['foo' => 'bar'], $response->toArray());

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame('{"foo":"bar"}', $data['interactions'][0]['response']['body']);
        $this->assertStringNotContainsString('sk-secret', (string) file_get_contents($this->path));
    }

    public function testRecordsAutomaticallyWhenCassetteMissing()
    {
        $realClient = new MockHttpClient(new JsonMockResponse(['foo' => 'bar']));
        $client = new CassetteHttpClient(new HttpCassette($this->path), $realClient);

        $this->assertSame(['foo' => 'bar'], $client->request('GET', 'https://example.com')->toArray());
        $this->assertFileExists($this->path);
    }

    public function testRecordsStreamedUploadAndReplaysIt()
    {
        $file = tempnam(sys_get_temp_dir(), 'ai-upload-');
        file_put_contents($file, 'audio bytes');

        try {
            $realClient = new MockHttpClient(new JsonMockResponse(['text' => 'hi']));
            $recorder = new CassetteHttpClient(new HttpCassette($this->path), $realClient, true);

            $handle = fopen($file, 'r');
            $response = $recorder->request('POST', 'https://example.com/v1/audio/transcriptions', ['body' => ['model' => 'whisper-1', 'file' => $handle]]);
            $this->assertSame(['text' => 'hi'], $response->toArray());
            fclose($handle);

            $replayer = new CassetteHttpClient(new HttpCassette($this->path), null, false);

            $handle = fopen($file, 'r');
            $response = $replayer->request('POST', 'https://example.com/v1/audio/transcriptions', ['body' => ['model' => 'whisper-1', 'file' => $handle]]);
            $this->assertSame(['text' => 'hi'], $response->toArray());
            fclose($handle);
        } finally {
            unlink($file);
        }
    }

    public function testRecordsIterableMultipartBodyAndReplaysItWithAnotherBoundary()
    {
        $sent = null;
        $realClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): JsonMockResponse {
            $sent = $options['body'];

            return new JsonMockResponse(['text' => 'hi']);
        });
        $recorder = new CassetteHttpClient(new HttpCassette($this->path), $realClient, true);

        $response = $recorder->request('POST', 'https://example.com/v1/speech-to-text', [
            'headers' => ['Content-Type: multipart/form-data; boundary=NGOU5v2R'],
            'body' => self::multipartBody('NGOU5v2R', "\x00\xffaudio"),
        ]);
        $this->assertSame(['text' => 'hi'], $response->toArray());
        $this->assertSame(implode('', iterator_to_array(self::multipartBody('NGOU5v2R', "\x00\xffaudio"), false)), $sent);

        $normalized = implode('', iterator_to_array(self::multipartBody('[boundary]', "\x00\xffaudio"), false));
        $request = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR)['interactions'][0]['request'];
        $this->assertSame(\sprintf('[multipart body, %d bytes, xxh128 %s]', \strlen($normalized), hash('xxh128', $normalized)), $request['body']);
        $this->assertSame(['multipart/form-data; boundary=[boundary]'], $request['headers']['content-type']);

        $replayer = new CassetteHttpClient(new HttpCassette($this->path), null, false);
        $response = $replayer->request('POST', 'https://example.com/v1/speech-to-text', [
            'headers' => ['Content-Type: multipart/form-data; boundary=zYfdabFE'],
            'body' => self::multipartBody('zYfdabFE', "\x00\xffaudio"),
        ]);
        $this->assertSame(['text' => 'hi'], $response->toArray());
    }

    public function testReplayThrowsWhenIterableBodyDiffers()
    {
        $realClient = new MockHttpClient(new JsonMockResponse(['text' => 'hi']));
        $recorder = new CassetteHttpClient(new HttpCassette($this->path), $realClient, true);
        $recorder->request('POST', 'https://example.com/v1/speech-to-text', [
            'headers' => ['Content-Type: multipart/form-data; boundary=NGOU5v2R'],
            'body' => self::multipartBody('NGOU5v2R', "\x00\xffaudio"),
        ]);

        $replayer = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('body differs');

        $replayer->request('POST', 'https://example.com/v1/speech-to-text', [
            'headers' => ['Content-Type: multipart/form-data; boundary=NGOU5v2R'],
            'body' => self::multipartBody('NGOU5v2R', "\x00\xffother"),
        ]);
    }

    public function testAwsCredentialRequestsBypassRecording()
    {
        $realClient = new MockHttpClient([
            new JsonMockResponse(['roleCredentials' => ['accessKeyId' => 'AKIDEXAMPLE', 'secretAccessKey' => 'secret']]),
            new JsonMockResponse(['answer' => 'recorded']),
        ]);
        $client = new CassetteHttpClient(new HttpCassette($this->path), $realClient, true);

        $credentials = $client->request('GET', 'https://portal.sso.eu-central-1.amazonaws.com/federation/credentials')->toArray();
        $response = $client->request('POST', 'https://bedrock-mantle.eu-central-1.api.aws/anthropic/v1/messages')->toArray();

        $this->assertSame('AKIDEXAMPLE', $credentials['roleCredentials']['accessKeyId']);
        $this->assertSame(['answer' => 'recorded'], $response);

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertCount(1, $data['interactions']);
        $this->assertSame('https://bedrock-mantle.eu-central-1.api.aws/anthropic/v1/messages', $data['interactions'][0]['request']['url']);
        $this->assertStringNotContainsString('AKIDEXAMPLE', (string) file_get_contents($this->path));
        $this->assertStringNotContainsString('secret', (string) file_get_contents($this->path));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideAwsCredentialHosts(): iterable
    {
        yield 'sts global' => ['https://sts.amazonaws.com/'];
        yield 'sts regional' => ['https://sts.eu-central-1.amazonaws.com/'];
        yield 'sso portal' => ['https://portal.sso.eu-central-1.amazonaws.com/federation/credentials'];
        yield 'sso oidc' => ['https://oidc.eu-central-1.amazonaws.com/token'];
        yield 'imds' => ['http://169.254.169.254/latest/meta-data/iam/security-credentials/'];
        yield 'ecs task role' => ['http://169.254.170.2/v2/credentials/abc'];
        yield 'eks pod identity' => ['http://169.254.170.23/v1/credentials'];
        yield 'china partition sts' => ['https://sts.cn-north-1.amazonaws.com.cn/'];
    }

    #[DataProvider('provideAwsCredentialHosts')]
    public function testAwsCredentialHostsBypassRecording(string $url)
    {
        $realClient = new MockHttpClient([
            new JsonMockResponse(['secretAccessKey' => 'super-secret']),
            new JsonMockResponse(['answer' => 'recorded']),
        ]);
        $client = new CassetteHttpClient(new HttpCassette($this->path), $realClient, true);

        $client->request('GET', $url)->toArray();
        $client->request('POST', 'https://bedrock-mantle.eu-central-1.api.aws/anthropic/v1/messages')->toArray();

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertCount(1, $data['interactions']);
        $this->assertStringNotContainsString('super-secret', (string) file_get_contents($this->path));
    }

    public function testNonCredentialAwsHostsAreStillRecorded()
    {
        $realClient = new MockHttpClient([new JsonMockResponse(['answer' => 'recorded'])]);
        $client = new CassetteHttpClient(new HttpCassette($this->path), $realClient, true);

        $client->request('POST', 'https://bedrock-runtime.us-east-1.amazonaws.com/openai/v1/chat/completions')->toArray();

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertCount(1, $data['interactions']);
    }

    public function testReplaysAutomaticallyWhenCassetteExists()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record('GET', 'https://example.com', [], 200, ['content-type' => ['application/json']], '{"n":1}');

        // no real client given: replay is auto-detected because the cassette exists
        $client = new CassetteHttpClient(new HttpCassette($this->path));

        $this->assertSame(['n' => 1], $client->request('GET', 'https://example.com')->toArray());
    }

    public function testReplaysRecordedResponsesInOrder()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record('POST', 'https://example.com', [], 200, ['content-type' => ['application/json']], '{"n":1}');
        $recorder->record('POST', 'https://example.com', [], 200, ['content-type' => ['application/json']], '{"n":2}');

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->assertSame(['n' => 1], $client->request('POST', 'https://example.com')->toArray());
        $this->assertSame(['n' => 2], $client->request('POST', 'https://example.com')->toArray());
    }

    public function testReplayThrowsWhenCassetteExhausted()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record('GET', 'https://example.com', [], 200, [], 'only');

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);
        $client->request('GET', 'https://example.com')->getContent();

        $this->expectException(RuntimeException::class);
        $client->request('GET', 'https://example.com')->getContent();
    }

    public function testReplayThrowsWhenRequestSignatureDiffers()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            'POST',
            self::REQUEST_URL,
            ['json' => ['model' => self::RECORDED_MODEL]],
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not match the recorded request signature');

        $client->request('POST', self::REQUEST_URL, ['json' => ['model' => self::REPLAYED_MODEL]])->getContent();
    }

    public function testReplayThrowsWhenQuerySignatureDiffers()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            self::GET_METHOD,
            self::REQUEST_URL,
            ['query' => [self::QUERY_MODEL_KEY => self::RECORDED_MODEL]],
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not match the recorded request signature');

        $client->request(self::GET_METHOD, self::REQUEST_URL, ['query' => [self::QUERY_MODEL_KEY => self::REPLAYED_MODEL]])->getContent();
    }

    /**
     * @param array<string, mixed> $recordedOptions
     * @param array<string, mixed> $replayedOptions
     */
    #[DataProvider('provideEquivalentEmptyQueries')]
    public function testReplayTreatsEmptyQueryLikeOmittedQuery(array $recordedOptions, array $replayedOptions)
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            self::GET_METHOD,
            self::REQUEST_URL,
            $recordedOptions,
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->assertSame(self::REPLAY_RESPONSE, $client->request(self::GET_METHOD, self::REQUEST_URL, $replayedOptions)->getContent());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function provideEquivalentEmptyQueries(): iterable
    {
        yield 'recorded empty, replayed omitted' => [['query' => []], []];
        yield 'recorded omitted, replayed empty' => [[], ['query' => []]];
    }

    public function testReplayThrowsWhenJsonFloatSignatureDiffersFromInteger()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            'POST',
            self::REQUEST_URL,
            ['json' => [self::TEMPERATURE_KEY => self::RECORDED_TEMPERATURE]],
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not match the recorded request signature');

        $client->request('POST', self::REQUEST_URL, ['json' => [self::TEMPERATURE_KEY => self::REPLAYED_TEMPERATURE]])->getContent();
    }

    public function testReplaysCassetteWithLegacyRequestSignature()
    {
        file_put_contents($this->path, json_encode([
            'interactions' => [
                [
                    'request' => [
                        'method' => self::GET_METHOD,
                        'url' => self::REQUEST_URL,
                        'signature' => hash('xxh128', self::GET_METHOD.'|'.self::REQUEST_URL.'|'.json_encode(null)),
                    ],
                    'response' => [
                        'status' => 200,
                        'headers' => [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
                        'body_format' => 'json',
                        'body' => self::REPLAY_RESPONSE,
                    ],
                ],
            ],
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)."\n");

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->assertSame(['ok' => true], $client->request(self::GET_METHOD, self::REQUEST_URL)->toArray());
    }

    public function testReplaysLegacyCassetteWhenJsonBodyOrderDiffers()
    {
        $recordedBody = json_encode([self::QUERY_MODEL_KEY => self::RECORDED_MODEL, self::INPUT_KEY => self::INPUT_VALUE], \JSON_THROW_ON_ERROR);
        file_put_contents($this->path, json_encode([
            'interactions' => [
                [
                    'request' => [
                        'method' => 'POST',
                        'url' => self::REQUEST_URL,
                        'signature' => hash('xxh128', 'POST|'.self::REQUEST_URL.'|'.json_encode($recordedBody)),
                        'body' => $recordedBody,
                    ],
                    'response' => [
                        'status' => 200,
                        'headers' => [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
                        'body_format' => 'json',
                        'body' => self::REPLAY_RESPONSE,
                    ],
                ],
            ],
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)."\n");

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->assertSame(
            ['ok' => true],
            $client->request('POST', self::REQUEST_URL, [
                'body' => json_encode([self::INPUT_KEY => self::INPUT_VALUE, self::QUERY_MODEL_KEY => self::RECORDED_MODEL], \JSON_THROW_ON_ERROR),
            ])->toArray(),
        );
    }

    public function testRecordRequiresRealClient()
    {
        $this->expectException(InvalidArgumentException::class);
        new CassetteHttpClient(new HttpCassette($this->path), null, true);
    }

    public function testReplaysServerSentEventStream()
    {
        $sse = "data: {\"delta\": \"Hel\"}\n\ndata: {\"delta\": \"lo\"}\n\n";
        $recorder = new HttpCassette($this->path);
        $recorder->record('POST', 'https://example.com', [], 200, ['content-type' => ['text/event-stream']], $sse);

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);
        $response = (new EventSourceHttpClient($client))->request('POST', 'https://example.com');

        $deltas = iterator_to_array((new RawHttpResult($response, new SseStream()))->getDataStream());

        $this->assertSame([['delta' => 'Hel'], ['delta' => 'lo']], $deltas);
    }

    public function testRecordsStreamAsServerSentEventsAndReplaysItWithoutContentType()
    {
        $sse = "data: {\"delta\": \"Hel\"}\n\ndata: {\"delta\": \"lo\"}\n\n";

        // A provider may omit the content type; the body shape still identifies the framing.
        $realClient = new MockHttpClient(new MockResponse($sse));
        $recording = new CassetteHttpClient(new HttpCassette($this->path), $realClient, true);
        $recording->request('POST', 'https://example.com')->getContent();

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame('sse', $data['interactions'][0]['response']['body_format']);

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);
        $response = (new EventSourceHttpClient($client))->request('POST', 'https://example.com');

        $deltas = iterator_to_array((new RawHttpResult($response, new SseStream()))->getDataStream());

        $this->assertSame([['delta' => 'Hel'], ['delta' => 'lo']], $deltas);
    }

    public function testRecordsBinaryResponseAsMetadataStubAndReplaysPlaceholder()
    {
        $bytes = "\x00\x01\xff\xfeRIFF-fake-audio-bytes";

        $realClient = new MockHttpClient(new MockResponse($bytes, ['response_headers' => ['content-type' => 'audio/mpeg']]));
        $recording = new CassetteHttpClient(new HttpCassette($this->path), $realClient, true);

        // During recording the caller still receives the real bytes.
        $this->assertSame($bytes, $recording->request('GET', 'https://example.com/speech')->getContent());

        // The cassette keeps only the metadata stub, never the binary body.
        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame('binary', $data['interactions'][0]['response']['body_format']);
        $this->assertNull($data['interactions'][0]['response']['body']);
        $this->assertSame(\strlen($bytes), $data['interactions'][0]['response']['body_size']);
        $this->assertSame(['audio/mpeg'], $data['interactions'][0]['response']['headers']['content-type']);

        // Replay serves a small, diffable placeholder body with the recorded metadata.
        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);
        $response = $client->request('GET', 'https://example.com/speech');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['audio/mpeg'], $response->getHeaders()['content-type']);
        $this->assertSame(\sprintf('[%d bytes of binary body elided by the cassette]', \strlen($bytes)), $response->getContent());
    }

    public function testDetectsBinaryBodyWithoutContentType()
    {
        $realClient = new MockHttpClient(new MockResponse("plain-prefix-then\x00binary"));
        $recording = new CassetteHttpClient(new HttpCassette($this->path), $realClient, true);
        $recording->request('GET', 'https://example.com')->getContent();

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame('binary', $data['interactions'][0]['response']['body_format']);
        $this->assertNull($data['interactions'][0]['response']['body']);
    }

    public function testReplayDropsRecordedTransferHeaders()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record('GET', 'https://example.com', [], 200, [
            'content-type' => ['application/json'],
            'content-length' => ['999'],
            'content-encoding' => ['gzip'],
        ], '{"ok":true}');

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);
        $response = $client->request('GET', 'https://example.com');

        $this->assertSame(['ok' => true], $response->toArray());
        $this->assertArrayNotHasKey('content-length', $response->getHeaders());
        $this->assertArrayNotHasKey('content-encoding', $response->getHeaders());
    }

    public function testWithOptionsReturnsWorkingClient()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record('GET', 'https://example.com', [], 200, ['content-type' => ['application/json']], '{"ok":true}');

        $client = (new CassetteHttpClient(new HttpCassette($this->path), null, false))->withOptions(['base_uri' => 'https://example.com']);

        $this->assertInstanceOf(CassetteHttpClient::class, $client);
        $this->assertSame(['ok' => true], $client->request('GET', 'https://example.com')->toArray());
    }

    public function testMismatchMessageNamesTheDivergentBody()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            'POST',
            self::REQUEST_URL,
            ['json' => ['model' => self::RECORDED_MODEL]],
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('body differs');

        $client->request('POST', self::REQUEST_URL, ['json' => ['model' => self::REPLAYED_MODEL]])->getContent();
    }

    public function testMismatchMessageNamesTheDivergentUrl()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            self::GET_METHOD,
            self::REQUEST_URL,
            [],
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('url differs');

        $client->request(self::GET_METHOD, 'https://example.com/other', [])->getContent();
    }

    public function testMismatchMessageNamesTheDivergentMethod()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            self::GET_METHOD,
            self::REQUEST_URL,
            [],
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('method differs');

        $client->request('POST', self::REQUEST_URL, [])->getContent();
    }

    public function testMismatchMessageNamesTheDivergentQuery()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            self::GET_METHOD,
            self::REQUEST_URL,
            ['query' => [self::QUERY_MODEL_KEY => self::RECORDED_MODEL]],
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('query differs');

        $client->request(self::GET_METHOD, self::REQUEST_URL, ['query' => [self::QUERY_MODEL_KEY => self::REPLAYED_MODEL]])->getContent();
    }

    public function testMismatchMessageBlamesTheBodyNotTheQueryWhenAFloatBecomesAnInteger()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            'POST',
            self::REQUEST_URL,
            ['json' => [self::TEMPERATURE_KEY => self::RECORDED_TEMPERATURE]],
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        try {
            $client->request('POST', self::REQUEST_URL, ['json' => [self::TEMPERATURE_KEY => self::REPLAYED_TEMPERATURE]])->getContent();
            $this->fail('Expected a signature mismatch.');
        } catch (RuntimeException $e) {
            // The request carries no query at all, so naming one would send a reader looking in
            // the wrong place: `save()` preserving the zero fraction is what keeps the recorded
            // body able to prove it is the part that changed.
            $this->assertStringContainsString('body differs', $e->getMessage());
            $this->assertStringNotContainsString('query', $e->getMessage());
        }
    }

    public function testRecordedZeroFractionSurvivesTheCassetteRoundTrip()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            'POST',
            self::REQUEST_URL,
            ['json' => [self::TEMPERATURE_KEY => self::RECORDED_TEMPERATURE]],
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        $this->assertStringContainsString('1.0', file_get_contents($this->path));

        // Replaying the very request that was recorded must match its own stored signature.
        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);
        $this->assertSame(self::REPLAY_RESPONSE, $client->request('POST', self::REQUEST_URL, ['json' => [self::TEMPERATURE_KEY => self::RECORDED_TEMPERATURE]])->getContent());
    }

    public function testMismatchMessageNamesTheBodyWhenTheRecordedRequestHadNone()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            self::GET_METHOD,
            self::REQUEST_URL,
            [],
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        // A cassette stores no `body` key when none was sent, so an added body is still a body
        // difference rather than an unknown one.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('body differs');

        $client->request(self::GET_METHOD, self::REQUEST_URL, ['json' => ['model' => self::REPLAYED_MODEL]])->getContent();
    }

    public function testMismatchMessageNamesTheBodyWhenTheRecordedBodyIsZero()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            'POST',
            self::REQUEST_URL,
            ['json' => 0],
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        // `json_encode(0)` is the falsy string "0"; treating that as an encoding failure would
        // clear the body and let the elimination branch blame a query this request never had.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('body differs');

        $client->request('POST', self::REQUEST_URL, ['json' => 1])->getContent();
    }

    public function testReplaysWhenTheLiveBodyCarriesDataTheCassetteRedacted()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            'POST',
            self::REQUEST_URL,
            ['json' => [self::INPUT_KEY => 'write to alice@example.com']],
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        // The cassette stores `[redacted-email]`, the live request still carries the real address,
        // so the raw hashes cannot agree. Without the redacted retry this throws on exactly the
        // requests redaction was added to protect.
        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->assertSame(
            self::REPLAY_RESPONSE,
            $client->request('POST', self::REQUEST_URL, ['json' => [self::INPUT_KEY => 'write to alice@example.com']])->getContent(),
        );
    }

    public function testStillThrowsWhenTheBodyChangedBeyondRedaction()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            'POST',
            self::REQUEST_URL,
            ['json' => [self::INPUT_KEY => 'write to alice@example.com']],
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        // The retry must not become a wildcard: the address is the same, the surrounding prompt is
        // not, and that is a genuine payload change.
        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('body differs');

        $client->request('POST', self::REQUEST_URL, ['json' => [self::INPUT_KEY => 'call alice@example.com']])->getContent();
    }

    public function testTwoBodiesThatRedactAlikeAreIndistinguishable()
    {
        $recorder = new HttpCassette($this->path);
        $recorder->record(
            'POST',
            self::REQUEST_URL,
            ['json' => [self::INPUT_KEY => 'write to alice@example.com']],
            200,
            [self::CONTENT_TYPE_HEADER => [self::JSON_CONTENT_TYPE]],
            self::REPLAY_RESPONSE,
        );

        // Documents a consequence rather than a desirable property. Verification is exact only on
        // the parts redaction leaves alone: the cassette no longer holds what would tell these two
        // requests apart, so the check cannot either. Asserted here so that changing it is a
        // deliberate decision and not an accident.
        $client = new CassetteHttpClient(new HttpCassette($this->path), null, false);

        $this->assertSame(
            self::REPLAY_RESPONSE,
            $client->request('POST', self::REQUEST_URL, ['json' => [self::INPUT_KEY => 'write to bob@example.com']])->getContent(),
        );
    }

    /**
     * @return \Generator<int, string>
     */
    private static function multipartBody(string $boundary, string $file): \Generator
    {
        yield "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"audio.mp3\"\r\nContent-Type: audio/mpeg\r\n\r\n";
        yield $file;
        yield "\r\n--$boundary--\r\n";
    }
}
