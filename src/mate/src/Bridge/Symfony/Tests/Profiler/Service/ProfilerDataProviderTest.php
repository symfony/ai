<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Bridge\Symfony\Tests\Profiler\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Exception\InvalidCollectorException;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Exception\ProfileNotFoundException;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\CollectorRegistry;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\ProfilerDataProvider;
use Symfony\AI\Mate\Bridge\Symfony\Tests\Fixtures\TestCollector;
use Symfony\AI\Mate\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\DataCollector\HttpClientDataCollector;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollectorInterface;
use Symfony\Component\HttpKernel\Profiler\FileProfilerStorage;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class ProfilerDataProviderTest extends TestCase
{
    private ProfilerDataProvider $provider;
    private string $fixtureDir;

    protected function setUp(): void
    {
        $this->fixtureDir = __DIR__.'/../../Fixtures/profiler';
        $registry = new CollectorRegistry([]);

        $this->provider = new ProfilerDataProvider(
            $this->fixtureDir,
            $registry
        );
    }

    public function testReadIndexReturnsAllProfiles()
    {
        $profiles = $this->provider->readIndex();

        $this->assertCount(3, $profiles);
        $this->assertSame('ghi789', $profiles[0]->getToken());
        $this->assertSame('def456', $profiles[1]->getToken());
        $this->assertSame('abc123', $profiles[2]->getToken());
    }

    public function testReadIndexWithLimit()
    {
        $profiles = $this->provider->readIndex(2);

        $this->assertCount(2, $profiles);
        $this->assertSame('ghi789', $profiles[0]->getToken());
        $this->assertSame('def456', $profiles[1]->getToken());
    }

    public function testFindProfileReturnsProfileData()
    {
        $profileData = $this->provider->findProfile('abc123');

        $this->assertNotNull($profileData);
        $this->assertSame('abc123', $profileData->getProfile()->getToken());
        $this->assertInstanceOf(Profile::class, $profileData->getProfile());
        $this->assertIsArray($profileData->getProfile()->getCollectors());
    }

    public function testFindProfileReturnsNullForNonExistentToken()
    {
        $profile = $this->provider->findProfile('nonexistent');

        $this->assertNull($profile);
    }

    #[DataProvider('provideInvalidTokens')]
    public function testFindProfileRejectsInvalidToken(string $token)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The profiler token "%s" is invalid', $token));

        $this->provider->findProfile($token);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidTokens(): iterable
    {
        yield 'parent directory' => ['../../23/c1/abc123'];
        yield 'slash' => ['abc/123'];
        yield 'backslash' => ['abc\\123'];
        yield 'dot' => ['abc.123'];
        yield 'trailing newline' => ["abc123\n"];
        yield 'empty' => [''];
    }

    public function testGetCollectorDataRejectsInvalidToken()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The profiler token "../../23/c1/abc123" is invalid');

        $this->provider->getCollectorData('../../23/c1/abc123', 'request');
    }

    public function testListAvailableCollectorsRejectsInvalidToken()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The profiler token "../../23/c1/abc123" is invalid');

        $this->provider->listAvailableCollectors('../../23/c1/abc123');
    }

    public function testFindProfileUsesNestedDirectoryStructure()
    {
        // Token 'abc123': last 2 chars = '23', next-to-last 2 chars = 'c1'
        // Should find file at: profiler/23/c1/abc123
        $profileData = $this->provider->findProfile('abc123');

        $this->assertNotNull($profileData);
        $this->assertSame('abc123', $profileData->getProfile()->getToken());
    }

    public function testSearchProfilesWithoutCriteria()
    {
        $result = $this->provider->searchProfiles([]);

        $this->assertCount(3, $result['profiles']);
        $this->assertSame(3, $result['total']);
    }

    public function testSearchProfilesByMethod()
    {
        $result = $this->provider->searchProfiles(['method' => 'POST']);

        $this->assertCount(1, $result['profiles']);
        $this->assertSame('def456', $result['profiles'][0]->getToken());
        $this->assertSame(1, $result['total']);
    }

    public function testSearchProfilesByStatusCode()
    {
        $result = $this->provider->searchProfiles(['statusCode' => 404]);

        $this->assertCount(1, $result['profiles']);
        $this->assertSame('ghi789', $result['profiles'][0]->getToken());
    }

    public function testSearchProfilesByUrl()
    {
        $this->assertCount(2, $this->provider->searchProfiles(['url' => 'users'])['profiles']);
    }

    public function testSearchProfilesByIp()
    {
        $this->assertCount(2, $this->provider->searchProfiles(['ip' => '127.0.0.1'])['profiles']);
    }

    public function testSearchProfilesWithLimit()
    {
        $result = $this->provider->searchProfiles(['method' => 'GET'], 1);

        $this->assertCount(1, $result['profiles']);
        $this->assertSame(2, $result['total']);
    }

    public function testSearchProfilesWithZeroLimitUsesTheMaximum()
    {
        $result = $this->provider->searchProfiles([], 0);

        $this->assertCount(3, $result['profiles']);
        $this->assertSame(3, $result['total']);
    }

    public function testSearchProfilesTotalCountsEveryProfilerDirectory()
    {
        $dir = sys_get_temp_dir().'/mate_profiler_total_'.uniqid();
        mkdir($dir);

        try {
            $storage = new FileProfilerStorage('file:'.$dir);
            foreach (['aaa111', 'bbb222'] as $i => $token) {
                $profile = new Profile($token);
                $profile->setMethod('GET');
                $profile->setUrl('http://localhost/website/'.$i);
                $profile->setIp('127.0.0.1');
                $profile->setStatusCode(200);
                $profile->setTime(2000000000 + $i);
                $storage->write($profile);
            }

            $provider = new ProfilerDataProvider(['admin' => $this->fixtureDir, 'website' => $dir], new CollectorRegistry([]));

            $result = $provider->searchProfiles([], 2);
            $this->assertSame(5, $result['total']);
            $this->assertSame(['bbb222', 'aaa111'], \array_map(static fn ($p) => $p->getToken(), $result['profiles']));

            $website = $provider->searchProfiles(['context' => 'website'], 1);
            $this->assertSame(2, $website['total']);
            $this->assertCount(1, $website['profiles']);
        } finally {
            $this->removeDirectory($dir);
        }
    }

    public function testSearchProfilesNeverReturnsMoreThanTheMaximum()
    {
        $dir = sys_get_temp_dir().'/mate_profiler_max_'.uniqid();
        mkdir($dir);

        try {
            $storage = new FileProfilerStorage('file:'.$dir);
            for ($i = 0; $i < ProfilerDataProvider::MAX_LIMIT + 5; ++$i) {
                $profile = new Profile(\sprintf('tok%05d', $i));
                $profile->setMethod('GET');
                $profile->setUrl('http://localhost/'.$i);
                $profile->setIp('127.0.0.1');
                $profile->setStatusCode(200);
                $profile->setTime(2000000000 + $i);
                $storage->write($profile);
            }

            $provider = new ProfilerDataProvider($dir, new CollectorRegistry([]));

            foreach ([0, 10000] as $limit) {
                $result = $provider->searchProfiles([], $limit);
                $this->assertCount(ProfilerDataProvider::MAX_LIMIT, $result['profiles']);
                $this->assertSame(ProfilerDataProvider::MAX_LIMIT + 5, $result['total']);
            }
        } finally {
            $this->removeDirectory($dir);
        }
    }

    public function testGetCollectorDataThrowsExceptionForNonExistentProfile()
    {
        $this->expectException(ProfileNotFoundException::class);
        $this->expectExceptionMessage('Profile not found for token: "nonexistent"');

        $this->provider->getCollectorData('nonexistent', 'request');
    }

    public function testGetCollectorDataThrowsExceptionForInvalidCollector()
    {
        $this->expectException(InvalidCollectorException::class);

        $this->provider->getCollectorData('abc123', 'nonexistent');
    }

    public function testGetCollectorDataReturnsRawDataWithoutFormatter()
    {
        $data = $this->provider->getCollectorData('abc123', 'request');

        $this->assertIsArray($data);
        $this->assertArrayHasKey('name', $data);
        $this->assertArrayHasKey('data', $data);
        $this->assertArrayHasKey('summary', $data);
        $this->assertSame('request', $data['name']);
        $this->assertSame([], $data['summary']);
        $this->assertArrayHasKey('raw', $data['data']);
        $this->assertSame('GET', $data['data']['raw']['method']);
        $this->assertSame('/api/users', $data['data']['raw']['path']);
    }

    public function testGetCollectorDataRedactsSensitiveKeysInRawFallback()
    {
        $dir = sys_get_temp_dir().'/mate_raw_redaction_'.uniqid();
        mkdir($dir);

        try {
            $collector = new TestCollector('http_client', [
                'method' => 'GET',
                'api_key' => 'leaked-key',
                'x-api-key' => 'leaked-hyphen-key',
                'jwt' => 'leaked-jwt',
                'url' => 'https://api.example.com/v1/resource?access_token=URLTOKEN&id=5',
                'callback_url' => 'https://ghp_USERINFOTOKEN@github.com/owner/repo',
                'request' => [
                    'authorization' => 'Bearer leaked-token',
                    'note' => 'visible',
                ],
            ]);

            $profile = new Profile('rawtoken');
            $profile->setMethod('GET');
            $profile->setUrl('http://localhost/test');
            $profile->setIp('127.0.0.1');
            $profile->setStatusCode(200);
            $profile->setCollectors([$collector]);

            $storage = new FileProfilerStorage('file:'.$dir);
            $storage->write($profile);

            $provider = new ProfilerDataProvider($dir, new CollectorRegistry([]));
            $data = $provider->getCollectorData('rawtoken', 'http_client');

            $raw = $data['data']['raw'];
            // Non-sensitive keys remain visible, nested or not.
            $this->assertSame('GET', $raw['method']);
            $this->assertSame('visible', $raw['request']['note']);
            // Sensitive keys are redacted, including nested and hyphenated ones.
            $this->assertSame('***REDACTED***', $raw['api_key']);
            $this->assertSame('***REDACTED***', $raw['x-api-key']);
            $this->assertSame('***REDACTED***', $raw['jwt']);
            $this->assertSame('***REDACTED***', $raw['request']['authorization']);
            // URL-shaped values under a non-sensitive key get their query and
            // userinfo (incl. a bare token-as-username) stripped.
            $this->assertSame('https://api.example.com/v1/resource?***REDACTED***', $raw['url']);
            $this->assertSame('https://github.com/owner/repo', $raw['callback_url']);

            $serialized = json_encode($data);
            $this->assertStringNotContainsString('leaked-key', $serialized);
            $this->assertStringNotContainsString('leaked-hyphen-key', $serialized);
            $this->assertStringNotContainsString('leaked-jwt', $serialized);
            $this->assertStringNotContainsString('leaked-token', $serialized);
            $this->assertStringNotContainsString('URLTOKEN', $serialized);
            $this->assertStringNotContainsString('USERINFOTOKEN', $serialized);
        } finally {
            $this->removeDirectory($dir);
        }
    }

    public function testGetCollectorDataRedactsCurlCommandInRawFallback()
    {
        $curlCommand = <<<'CURL'
            curl --compressed \
              --request GET \
              --url 'https://api.example.com/v1/models?access_token=CURLURLTOKEN&id=5' \
              --header 'Accept: application/json' \
              --header 'Authorization: Bearer CURLHEADERTOKEN' \
              --header 'X-Api-Key: CURLAPIKEY' \
              --header 'Cookie: PHPSESSID=CURLSESSION'
            CURL;

        $data = $this->collectRawHttpClientTrace('curltoken', [
            'method' => 'GET',
            'curlCommand' => $curlCommand,
        ]);

        $redactedCommand = $data['data']['raw']['clients']['default']['traces'][0]['curlCommand'];

        // The command keeps its shape, but loses every credential it inlines -
        // none of which the `curlCommand` key name reveals on its own.
        $this->assertStringContainsString('--request GET', $redactedCommand);
        $this->assertStringContainsString("--header 'Accept: application/json'", $redactedCommand);
        $this->assertStringContainsString("--url 'https://api.example.com/v1/models?***REDACTED***'", $redactedCommand);
        $this->assertStringContainsString("--header 'Authorization: ***REDACTED***'", $redactedCommand);
        $this->assertStringContainsString("--header 'X-Api-Key: ***REDACTED***'", $redactedCommand);
        $this->assertStringContainsString("--header 'Cookie: ***REDACTED***'", $redactedCommand);

        $serialized = json_encode($data);
        $this->assertStringNotContainsString('CURLURLTOKEN', $serialized);
        $this->assertStringNotContainsString('CURLHEADERTOKEN', $serialized);
        $this->assertStringNotContainsString('CURLAPIKEY', $serialized);
        $this->assertStringNotContainsString('CURLSESSION', $serialized);
    }

    public function testGetCollectorDataRedactsHttpClientAuthOptionsInRawFallback()
    {
        $data = $this->collectRawHttpClientTrace('authoptionstoken', [
            'options' => [
                'auth_bearer' => 'AUTHBEARERSECRET',
                'auth_basic' => 'user:AUTHBASICSECRET',
                'auth_ntlm' => 'user:AUTHNTLMSECRET',
                'max_redirects' => 20,
            ],
        ]);

        $options = $data['data']['raw']['clients']['default']['traces'][0]['options'];

        // HttpClient keys its credential options `auth_*`, which bare `AUTH` must
        // not match (it would swallow `author`/`authenticated`) - but the prefix does.
        $this->assertSame('***REDACTED***', $options['auth_bearer']);
        $this->assertSame('***REDACTED***', $options['auth_basic']);
        $this->assertSame('***REDACTED***', $options['auth_ntlm']);
        $this->assertSame(20, $options['max_redirects']);

        $serialized = json_encode($data);
        $this->assertStringNotContainsString('AUTHBEARERSECRET', $serialized);
        $this->assertStringNotContainsString('AUTHBASICSECRET', $serialized);
        $this->assertStringNotContainsString('AUTHNTLMSECRET', $serialized);
    }

    public function testGetCollectorDataRedactsSecretsGatheredByTheRealHttpClientCollector()
    {
        // Shaped like a curl transcript: CRLF line endings, the request line, the
        // request headers, then the response half. HttpClientDataCollector keeps
        // it verbatim under `info.debug` and derives `curlCommand` from it.
        $debug = implode("\r\n", [
            '*   Trying 127.0.0.1:443...',
            '> GET /v1/me?access_token=QUERYSECRET HTTP/1.1',
            'Host: api.example.com',
            'Authorization: Bearer HEADERSECRET',
            'X-Api-Key: APIKEYSECRET',
            'Accept: application/json',
            '',
            '< HTTP/1.1 302 Found',
            '< Location: https://api.example.com/v1/me?access_token=LOCATIONSECRET',
            '< Set-Cookie: PHPSESSID=COOKIESECRET; Path=/; HttpOnly',
            '',
        ]);

        $client = new TraceableHttpClient(new MockHttpClient(new MockResponse('{"ok":true}', [
            'http_code' => 200,
            'debug' => $debug,
        ])));
        $client->request('GET', 'https://api.example.com/v1/me?access_token=QUERYSECRET', [
            'auth_bearer' => 'BEARERSECRET',
            'headers' => ['X-Api-Key' => 'APIKEYSECRET'],
        ])->getContent();

        $collector = new HttpClientDataCollector();
        $collector->registerClient('default', $client);
        $collector->collect(new Request(), new Response());
        $collector->lateCollect();

        $data = $this->collectRaw('realhttpclient', $collector);
        $trace = $data['data']['raw']['clients']['default']['traces'][0];

        $transcript = $trace['info']['info']['debug'];
        // The request line names its credentials in a bare target that no scheme
        // introduces, while method, path and protocol version stay readable.
        $this->assertStringContainsString('> GET /v1/me?***REDACTED*** HTTP/1.1', $transcript);
        $this->assertStringContainsString('Host: api.example.com', $transcript);
        $this->assertStringContainsString('Accept: application/json', $transcript);
        $this->assertStringContainsString('Authorization: ***REDACTED***', $transcript);
        $this->assertStringContainsString('X-Api-Key: ***REDACTED***', $transcript);
        // The response half leaks just as readily as the request half.
        $this->assertStringContainsString('< HTTP/1.1 302 Found', $transcript);
        $this->assertStringContainsString('< Location: https://api.example.com/v1/me?***REDACTED***', $transcript);
        $this->assertStringContainsString('< Set-Cookie: ***REDACTED***', $transcript);

        $this->assertStringContainsString("--url 'https://api.example.com/v1/me?***REDACTED***'", $trace['curlCommand']);
        $this->assertStringContainsString("--header 'Authorization: ***REDACTED***'", $trace['curlCommand']);
        $this->assertSame('***REDACTED***', $trace['options']['auth_bearer']);

        $serialized = json_encode($data);
        foreach (['QUERYSECRET', 'HEADERSECRET', 'APIKEYSECRET', 'BEARERSECRET', 'LOCATIONSECRET', 'COOKIESECRET'] as $secret) {
            $this->assertStringNotContainsString($secret, $serialized);
        }
    }

    public function testListAvailableCollectorsThrowsExceptionForNonExistentProfile()
    {
        $this->expectException(ProfileNotFoundException::class);

        $this->provider->listAvailableCollectors('nonexistent');
    }

    public function testListAvailableCollectorsReturnsCollectorNames()
    {
        $collectors = $this->provider->listAvailableCollectors('abc123');

        $this->assertIsArray($collectors);
        $this->assertContains('request', $collectors);
    }

    public function testListAvailableCollectorsReturnsShortNamesNotClassNames()
    {
        $collectors = $this->provider->listAvailableCollectors('abc123');

        foreach ($collectors as $collectorName) {
            $this->assertIsString($collectorName);
            $this->assertStringNotContainsString('\\', $collectorName);
            $this->assertDoesNotMatchRegularExpression('/^[A-Z]/', $collectorName);
        }

        $this->assertContains('request', $collectors);
    }

    public function testGetCollectorDataWorksWithShortNames()
    {
        $data = $this->provider->getCollectorData('abc123', 'request');

        $this->assertIsArray($data);
        $this->assertSame('request', $data['name']);

        $this->assertArrayHasKey('name', $data);
        $this->assertStringNotContainsString('\\', $data['name']);
    }

    public function testGetLatestProfileReturnsFirstProfile()
    {
        $profile = $this->provider->getLatestProfile();

        $this->assertNotNull($profile);
        $this->assertSame('ghi789', $profile->getToken());
    }

    public function testGetLatestProfileReturnsNullWhenNoProfiles()
    {
        $registry = new CollectorRegistry([]);
        $emptyDir = sys_get_temp_dir().'/profiler_empty_'.uniqid();
        mkdir($emptyDir);

        try {
            $provider = new ProfilerDataProvider($emptyDir, $registry);

            $profile = $provider->getLatestProfile();

            $this->assertNull($profile);
        } finally {
            rmdir($emptyDir);
        }
    }

    public function testSupportsMultipleProfilerDirectories()
    {
        $registry = new CollectorRegistry([]);
        $provider = new ProfilerDataProvider(
            ['context1' => $this->fixtureDir],
            $registry
        );

        $profiles = $provider->readIndex();

        $this->assertCount(3, $profiles);
        $this->assertSame('context1', $profiles[0]->getContext());
    }

    /**
     * Store a single http_client-shaped trace in a throwaway profiler dir and read
     * it back through the formatter-less raw fallback.
     *
     * @param array<string, mixed> $trace
     *
     * @return array{name: string, data: array<string, mixed>, summary: array<string, mixed>}
     */
    private function collectRawHttpClientTrace(string $token, array $trace): array
    {
        return $this->collectRaw($token, new TestCollector('http_client', [
            'clients' => ['default' => ['traces' => [$trace]]],
        ]));
    }

    /**
     * Store a collector in a throwaway profiler dir and read it back through the
     * formatter-less raw fallback.
     *
     * @return array{name: string, data: array<string, mixed>, summary: array<string, mixed>}
     */
    private function collectRaw(string $token, DataCollectorInterface $collector): array
    {
        $dir = sys_get_temp_dir().'/mate_raw_redaction_'.uniqid();
        mkdir($dir);

        try {
            $profile = new Profile($token);
            $profile->setMethod('GET');
            $profile->setUrl('http://localhost/test');
            $profile->setIp('127.0.0.1');
            $profile->setStatusCode(200);
            $profile->setCollectors([$collector]);

            $storage = new FileProfilerStorage('file:'.$dir);
            $storage->write($profile);

            $provider = new ProfilerDataProvider($dir, new CollectorRegistry([]));

            return $provider->getCollectorData($token, $collector->getName());
        } finally {
            $this->removeDirectory($dir);
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($dir);
    }
}
