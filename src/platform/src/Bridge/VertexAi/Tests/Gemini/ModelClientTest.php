<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\VertexAi\Tests\Gemini;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\VertexAi\Gemini\Model;
use Symfony\AI\Platform\Bridge\VertexAi\Gemini\ModelClient;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class ModelClientTest extends TestCase
{
    public function testItInvokesTheTextModelsSuccessfully()
    {
        $payload = [
            'content' => [
                ['parts' => ['text' => 'Hello, world!']],
            ],
        ];
        $expectedResponse = [
            'candidates' => [$payload],
        ];
        $httpClient = new MockHttpClient(
            new JsonMockResponse($expectedResponse),
        );

        $client = new ModelClient($httpClient, 'global', 'test');

        $result = $client->request(new Model('gemini-2.0-flash'), $payload);
        $data = $result->getData();
        $info = $result->getObject()->getInfo();

        $this->assertNotEmpty($data);
        $this->assertNotEmpty($info);
        $this->assertSame('POST', $info['http_method']);
        $this->assertSame(
            'https://aiplatform.googleapis.com/v1/projects/test/locations/global/publishers/google/models/gemini-2.0-flash:generateContent',
            $info['url'],
        );
        $this->assertSame($expectedResponse, $data);
    }

    public function testItUsesTheRegionalEndpointForARegionalLocation()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) {
            $this->assertSame(
                'https://europe-west1-aiplatform.googleapis.com/v1/projects/test/locations/europe-west1/publishers/google/models/gemini-2.0-flash:generateContent',
                $url,
            );

            return new JsonMockResponse(['candidates' => []]);
        });

        $client = new ModelClient($httpClient, 'europe-west1', 'test');
        $client->request(new Model('gemini-2.0-flash'), ['contents' => []]);
    }

    public function testItUsesTheResidencyEndpointForAJurisdictionalLocation()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) {
            $this->assertSame(
                'https://aiplatform.eu.rep.googleapis.com/v1/projects/test/locations/eu/publishers/google/models/gemini-2.0-flash:generateContent',
                $url,
            );

            return new JsonMockResponse(['candidates' => []]);
        });

        $client = new ModelClient($httpClient, 'eu', 'test');
        $client->request(new Model('gemini-2.0-flash'), ['contents' => []]);
    }

    public function testItUsesTheGlobalHostWhenNoLocationIsProvided()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) {
            $this->assertStringStartsWith(
                'https://aiplatform.googleapis.com/v1/publishers/google/models/gemini-2.0-flash:generateContent',
                $url,
            );

            return new JsonMockResponse(['candidates' => []]);
        });

        $client = new ModelClient($httpClient, null, null, 'test-key');
        $client->request(new Model('gemini-2.0-flash'), ['contents' => []]);
    }

    public function testItSendsTheApiKeyAsHeaderInsteadOfInTheUrl()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $this->assertStringNotContainsString('test-key', $url);
            $this->assertContains('x-goog-api-key: test-key', $options['headers']);

            return new JsonMockResponse(['candidates' => []]);
        });

        $client = new ModelClient($httpClient, 'eu', 'test', 'test-key');
        $client->request(new Model('gemini-2.0-flash'), ['contents' => []]);
    }

    public function testItKeepsTheStreamParameterInTheUrlWithAnApiKey()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $this->assertSame(
                'https://aiplatform.googleapis.com/v1/publishers/google/models/gemini-2.0-flash:streamGenerateContent?alt=sse',
                $url,
            );
            $this->assertContains('x-goog-api-key: test-key', $options['headers']);

            return new JsonMockResponse(['candidates' => []]);
        });

        $client = new ModelClient($httpClient, null, null, 'test-key');
        $client->request(new Model('gemini-2.0-flash'), ['contents' => []], ['stream' => true]);
    }

    public function testItUsesTheGlobalEndpointWhenTheProjectIdIsMissing()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) {
            $this->assertSame(
                'https://aiplatform.googleapis.com/v1/publishers/google/models/gemini-2.0-flash:generateContent',
                $url,
            );

            return new JsonMockResponse(['candidates' => []]);
        });

        $client = new ModelClient($httpClient, 'europe-west1');
        $client->request(new Model('gemini-2.0-flash'), ['contents' => []]);
    }

    public function testItLowercasesTheLocation()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) {
            $this->assertSame(
                'https://aiplatform.eu.rep.googleapis.com/v1/projects/test/locations/eu/publishers/google/models/gemini-2.0-flash:generateContent',
                $url,
            );

            return new JsonMockResponse(['candidates' => []]);
        });

        $client = new ModelClient($httpClient, 'EU', 'test');
        $client->request(new Model('gemini-2.0-flash'), ['contents' => []]);
    }

    public function testItThrowsOnAnInvalidLocation()
    {
        $client = new ModelClient(new MockHttpClient(), 'evil.com/europe-west1', 'test');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid location "evil.com/europe-west1". Valid options are "global", "eu", "us", or a region like "europe-west1".');

        $client->request(new Model('gemini-2.0-flash'), ['contents' => []]);
    }

    public function testRequestWithStreamAsksForSseFormat()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) {
            $this->assertStringContainsString(':streamGenerateContent', $url);
            $this->assertStringContainsString('alt=sse', $url);

            return new JsonMockResponse(['candidates' => []]);
        });

        $client = new ModelClient($httpClient, 'global', 'test');
        $client->request(new Model('gemini-2.0-flash'), ['contents' => []], ['stream' => true]);
    }

    public function testItPassesServerToolsFromOptions()
    {
        $payload = [
            'content' => [
                ['parts' => ['text' => 'Server tool test']],
            ],
        ];
        $httpClient = new MockHttpClient(
            function ($method, $url, $options) {
                $this->assertJsonStringEqualsJsonString(
                    <<<'JSON'
                        {
                          "tools": [
                            {"google_search": {}}
                          ],
                          "content": [
                            {"parts":{"text":"Server tool test"}}
                          ]
                        }
                        JSON,
                    $options['body'],
                );

                return new JsonMockResponse('{}');
            }
        );

        $client = new ModelClient($httpClient, 'global', 'test');
        $client->request(new Model('gemini-2.0-flash'), $payload, ['server_tools' => ['google_search' => true]]);
    }

    public function testItNormalizesNullableFieldsInStructuredOutputResponseSchema()
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'name' => [
                    'type' => ['string', 'null'],
                    'description' => 'A nullable name',
                ],
                'tags' => [
                    'type' => 'array',
                    'items' => [
                        'type' => ['string', 'null'],
                    ],
                ],
            ],
            'additionalProperties' => false,
        ];

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $body = json_decode($options['body'], true);
            $responseSchema = $body['generationConfig']['responseSchema'];

            $this->assertSame('application/json', $body['generationConfig']['responseMimeType']);
            $this->assertSame('string', $responseSchema['properties']['name']['type']);
            $this->assertTrue($responseSchema['properties']['name']['nullable']);
            $this->assertSame('string', $responseSchema['properties']['tags']['items']['type']);
            $this->assertTrue($responseSchema['properties']['tags']['items']['nullable']);
            $this->assertArrayNotHasKey('additionalProperties', $responseSchema);

            return new JsonMockResponse(['candidates' => []]);
        });

        $client = new ModelClient($httpClient, 'global', 'test');
        $client->request(new Model('gemini-2.0-flash'), ['contents' => []], [
            'response_format' => ['json_schema' => ['schema' => $schema]],
        ]);
    }

    public function testCanonicalMaxOutputTokensIsNestedUnderGenerationConfigAsCamelCase()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $body = json_decode($options['body'], true);

            $this->assertSame(500, $body['generationConfig']['maxOutputTokens']);
            $this->assertArrayNotHasKey('max_output_tokens', $body);

            return new JsonMockResponse(['candidates' => []]);
        });

        $client = new ModelClient($httpClient, 'global', 'test');
        $client->request(new Model('gemini-2.0-flash'), ['contents' => []], ['max_output_tokens' => 500]);
    }

    public function testHttpOptionsAreSentWithTheRequest()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $this->assertSame(30.0, $options['max_duration']);
            $this->assertSame(['contents' => []], json_decode($options['body'], true));

            return new JsonMockResponse(['candidates' => []]);
        });

        $client = new ModelClient($httpClient, 'global', 'test');
        $client->request(new Model('gemini-2.0-flash'), ['contents' => []], ['http_options' => ['max_duration' => 30, 'body' => 'overridden']]);
    }

    public function testCanonicalMaxOutputTokensIsMergedIntoAnExistingGenerationConfig()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $body = json_decode($options['body'], true);

            $this->assertSame(500, $body['generationConfig']['maxOutputTokens']);
            $this->assertSame(0.7, $body['generationConfig']['temperature']);

            return new JsonMockResponse(['candidates' => []]);
        });

        $client = new ModelClient($httpClient, 'global', 'test');
        $client->request(new Model('gemini-2.0-flash'), ['contents' => []], [
            'generationConfig' => ['temperature' => 0.7],
            'max_output_tokens' => 500,
        ]);
    }

    public function testExplicitMaxOutputTokensInGenerationConfigWinsOverCanonicalOption()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $body = json_decode($options['body'], true);

            $this->assertSame(2000, $body['generationConfig']['maxOutputTokens']);
            $this->assertArrayNotHasKey('max_output_tokens', $body);

            return new JsonMockResponse(['candidates' => []]);
        });

        $client = new ModelClient($httpClient, 'global', 'test');
        $client->request(new Model('gemini-2.0-flash'), ['contents' => []], [
            'generationConfig' => ['maxOutputTokens' => 2000],
            'max_output_tokens' => 500,
        ]);
    }

    public function testMalformedUtf8InPayloadDoesNotAbortTheRequest()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $this->assertSame('Content-Type: application/json', $options['normalized_headers']['content-type'][0]);
            $this->assertJson($options['body']);
            $this->assertStringContainsString('tool output \ufffd here', $options['body']);

            return new JsonMockResponse(['candidates' => []]);
        });

        $client = new ModelClient($httpClient, 'global', 'test');
        $client->request(new Model('gemini-2.0-flash'), ['contents' => [['parts' => [['text' => "tool output \xB1 here"]]]]]);
    }
}
