<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\Mapbox\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\AI\Agent\Bridge\Mapbox\Mapbox;
use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Agent\Toolbox\ToolFactory\ReflectionToolFactory;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MapboxTest extends TestCase
{
    public function testGeocodeWithSingleResult()
    {
        $result = JsonMockResponse::fromFile(__DIR__.'/Fixtures/geocode-single.json');
        $httpClient = new MockHttpClient($result);

        $mapbox = new Mapbox($httpClient, 'test_token');

        $actual = $mapbox->geocode('Brandenburg Gate, Berlin');
        $expected = [
            'results' => [
                [
                    'address' => 'Brandenburg Gate, Pariser Platz, 10117 Berlin, Germany',
                    'coordinates' => [
                        'longitude' => 13.377704,
                        'latitude' => 52.516275,
                    ],
                    'relevance' => 1.0,
                    'place_type' => ['poi'],
                ],
            ],
            'count' => 1,
        ];

        $this->assertEquals($expected, $actual);
    }

    public function testGeocodeWithMultipleResults()
    {
        $result = JsonMockResponse::fromFile(__DIR__.'/Fixtures/geocode-multiple.json');
        $httpClient = new MockHttpClient($result);

        $mapbox = new Mapbox($httpClient, 'test_token');

        $actual = $mapbox->geocode('Paris', 2);
        $expected = [
            'results' => [
                [
                    'address' => 'Paris, France',
                    'coordinates' => [
                        'longitude' => 2.3522,
                        'latitude' => 48.8566,
                    ],
                    'relevance' => 1.0,
                    'place_type' => ['place'],
                ],
                [
                    'address' => 'Paris, Texas, United States',
                    'coordinates' => [
                        'longitude' => -95.5555,
                        'latitude' => 33.6609,
                    ],
                    'relevance' => 0.8,
                    'place_type' => ['place'],
                ],
            ],
            'count' => 2,
        ];

        $this->assertEquals($expected, $actual);
    }

    public function testGeocodeWithNoResults()
    {
        $result = JsonMockResponse::fromFile(__DIR__.'/Fixtures/geocode-empty.json');
        $httpClient = new MockHttpClient($result);

        $mapbox = new Mapbox($httpClient, 'test_token');

        $actual = $mapbox->geocode('nonexistent location xyz123');
        $expected = [
            'results' => [],
            'count' => 0,
        ];

        $this->assertEquals($expected, $actual);
    }

    public function testReverseGeocodeWithValidCoordinates()
    {
        $result = JsonMockResponse::fromFile(__DIR__.'/Fixtures/reverse-geocode.json');
        $httpClient = new MockHttpClient($result);

        $mapbox = new Mapbox($httpClient, 'test_token');

        $actual = $mapbox->reverseGeocode(-73.985131, 40.758895);
        $expected = [
            'results' => [
                [
                    'address' => 'Times Square, New York, NY 10036, United States',
                    'coordinates' => [
                        'longitude' => -73.985131,
                        'latitude' => 40.758895,
                    ],
                    'place_type' => ['address'],
                    'context' => [
                        [
                            'id' => 'place.12345',
                            'text' => 'New York',
                            'type' => 'place',
                        ],
                        [
                            'id' => 'region.6789',
                            'text' => 'New York',
                            'type' => 'region',
                        ],
                        [
                            'id' => 'country.54321',
                            'text' => 'United States',
                            'type' => 'country',
                        ],
                    ],
                ],
            ],
            'count' => 1,
        ];

        $this->assertEquals($expected, $actual);
        $this->assertSame('https://api.mapbox.com/search/geocode/v6/reverse?longitude=-73.985131&latitude=40.758895&access_token=test_token&limit=1', $result->getRequestUrl());
    }

    public function testReverseGeocodeWithNoResults()
    {
        $result = JsonMockResponse::fromFile(__DIR__.'/Fixtures/reverse-geocode-empty.json');
        $httpClient = new MockHttpClient($result);

        $mapbox = new Mapbox($httpClient, 'test_token');

        $actual = $mapbox->reverseGeocode(0.0, 0.0);
        $expected = [
            'results' => [],
            'count' => 0,
        ];

        $this->assertEquals($expected, $actual);
    }

    public function testReverseGeocodeWithTypeAndLimit()
    {
        $result = JsonMockResponse::fromFile(__DIR__.'/Fixtures/reverse-geocode.json');
        $httpClient = new MockHttpClient($result);

        $mapbox = new Mapbox($httpClient, 'test_token');

        $mapbox->reverseGeocode(-73.985131, 40.758895, 3, 'address');

        $this->assertSame('https://api.mapbox.com/search/geocode/v6/reverse?longitude=-73.985131&latitude=40.758895&access_token=test_token&limit=3&types=address', $result->getRequestUrl());
    }

    public function testReverseGeocodeWithLimitWithoutTypeThrows()
    {
        $httpClient = new MockHttpClient();

        $mapbox = new Mapbox($httpClient, 'test_token');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A "limit" greater than 1 requires a "type"');

        $mapbox->reverseGeocode(-73.985131, 40.758895, 3);
    }

    #[DataProvider('provideFailingToolCalls')]
    public function testFailedRequestDoesNotExposeTheAccessToken(ToolCall $toolCall, MockResponse|\Closure $response)
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{message: string, context: array<string, mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['message' => (string) $message, 'context' => $context];
            }
        };
        $toolbox = new Toolbox([new Mapbox(new MockHttpClient($response), 'test_token')], new ReflectionToolFactory(), new ToolCallArgumentResolver(), $logger);

        try {
            $toolbox->execute($toolCall);
            $this->fail('The tool call should have failed.');
        } catch (ToolExecutionException $e) {
            $this->assertExceptionChainDoesNotContain('test_token', $e);
        }

        $loggedExceptions = array_column(array_column($logger->records, 'context'), 'exception');
        $this->assertCount(1, $loggedExceptions);
        $this->assertExceptionChainDoesNotContain('test_token', $loggedExceptions[0]);
        foreach ($logger->records as $record) {
            $this->assertStringNotContainsString('test_token', $record['message']);
        }
    }

    /**
     * @return iterable<string, array{ToolCall, MockResponse|\Closure}>
     */
    public static function provideFailingToolCalls(): iterable
    {
        $toolCalls = [
            'geocode' => new ToolCall('call_1', 'geocode', ['address' => 'Berlin']),
            'reverse_geocode' => new ToolCall('call_1', 'reverse_geocode', ['longitude' => 13.4, 'latitude' => 52.5]),
        ];

        foreach ($toolCalls as $name => $toolCall) {
            yield $name.' with an error status' => [$toolCall, new MockResponse('Unauthorized', ['http_code' => 401])];
            yield $name.' with invalid JSON' => [$toolCall, new MockResponse('<html></html>')];
            yield $name.' with a transport error' => [$toolCall, static fn (string $method, string $url) => throw new TransportException(\sprintf('Could not resolve host for "%s".', $url))];
        }
    }

    public function testEffects()
    {
        $effects = [];
        foreach ((new ReflectionToolFactory())->getTool(Mapbox::class) as $tool) {
            $effects[$tool->getName()] = $tool->getEffects();
        }

        $this->assertSame([
            'geocode' => [Effect::ReadOnly, Effect::OpenWorld],
            'reverse_geocode' => [Effect::ReadOnly, Effect::OpenWorld],
        ], $effects);
    }

    private function assertExceptionChainDoesNotContain(string $needle, ?\Throwable $exception): void
    {
        for (; null !== $exception; $exception = $exception->getPrevious()) {
            $this->assertStringNotContainsString($needle, $exception->getMessage());
        }
    }
}
