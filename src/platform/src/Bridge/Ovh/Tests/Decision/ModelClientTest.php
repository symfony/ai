<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Ovh\Tests\Decision;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Bridge\Ovh\Decision\ModelClient;
use Symfony\AI\Platform\Bridge\Ovh\DecisionModel;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Loïc Sapone <loic@sapone.fr>
 */
final class ModelClientTest extends TestCase
{
    private const QUESTIONS = ['is_bug' => ['type' => 'noul', 'instructions' => 'Is this a software defect?']];

    public function testItSupportsOnlyDecisionModels()
    {
        $client = new ModelClient(new MockHttpClient(), 'test-key');

        $this->assertTrue($client->supports(new DecisionModel('clef-flash')));
        $this->assertFalse($client->supports(new CompletionsModel('gpt-oss-120b')));
    }

    public function testItSendsTheDecisionToTheSystemOneEndpoint()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://oai.endpoints.kepler.ai.cloud.ovh.net/api/v1/systemone', $url);
            $this->assertContains('Authorization: Bearer test-key', $options['headers']);
            $this->assertSame('{"model":"clef-flash","state":"My invoice is wrong.","questions":{"is_bug":{"type":"noul","instructions":"Is this a software defect?"}}}', $options['body']);

            return new MockResponse();
        });

        (new ModelClient($httpClient, 'test-key'))->request(new DecisionModel('clef-flash'), ['state' => 'My invoice is wrong.'], ['questions' => self::QUESTIONS]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItHonorsCustomBaseUrl()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->assertSame('https://example.com/api/v1/systemone', $url);

            return new MockResponse();
        });

        (new ModelClient($httpClient, 'test-key', 'https://example.com/'))->request(new DecisionModel('clef-flash'), ['state' => 'My invoice is wrong.'], ['questions' => self::QUESTIONS]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testHttpOptionsAreSentWithTheRequest()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame(30.0, $options['max_duration']);
            $this->assertSame('clef-flash', json_decode($options['body'], true)['model']);

            return new MockResponse();
        });

        (new ModelClient($httpClient, 'test-key'))->request(new DecisionModel('clef-flash'), ['state' => 'My invoice is wrong.'], [
            'questions' => self::QUESTIONS,
            'http_options' => ['max_duration' => 30, 'json' => ['overridden']],
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItRejectsAnInvocationWithoutQuestions()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The decision model "clef-flash" requires the "questions" option.');

        (new ModelClient(new MockHttpClient(), 'test-key'))->request(new DecisionModel('clef-flash'), ['state' => 'My invoice is wrong.']);
    }

    public function testItRejectsAnUnnormalizedPayload()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The decision model "clef-flash" requires a string, an array, a "Text" or a "Collection" input.');

        (new ModelClient(new MockHttpClient(), 'test-key'))->request(new DecisionModel('clef-flash'), 'My invoice is wrong.', ['questions' => self::QUESTIONS]);
    }
}
