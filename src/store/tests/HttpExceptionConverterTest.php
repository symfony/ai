<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Store\Exception\ExceptionInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\AI\Store\HttpExceptionConverter;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class HttpExceptionConverterTest extends TestCase
{
    #[DataProvider('provideResponses')]
    public function testAnErrorStatusNamesTheStatusAndTheReasonOfTheServer(int $status, string $body, string $expected)
    {
        $exception = $this->failWith(new MockResponse($body, ['http_code' => $status]));

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame($expected, $exception->getMessage());
        $this->assertSame($status, $exception->getCode());
        $this->assertInstanceOf(HttpExceptionInterface::class, $exception->getPrevious());
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function provideResponses(): iterable
    {
        yield 'JSON' => [404, '{"error":"no such index"}', 'HTTP 404 returned for "https://store.test/search": {"error":"no such index"}'];
        yield 'text' => [503, "Overloaded\n", 'HTTP 503 returned for "https://store.test/search": Overloaded'];
        yield 'redirect' => [304, '', 'HTTP 304 returned for "https://store.test/search".'];
        yield 'long text' => [500, str_repeat('ä', 501), 'HTTP 500 returned for "https://store.test/search": '.str_repeat('ä', 500).'...'];
        yield 'long text that is not UTF-8' => [502, str_repeat("\xFC", 501), 'HTTP 502 returned for "https://store.test/search": '.str_repeat('?', 500).'...'];
    }

    public function testAnErrorStatusWithAnUnreadableBodyIsReportedWithoutReason()
    {
        $exception = $this->failWith(new MockResponse((static function () {
            yield 'partial';
            throw new \RuntimeException('Connection lost.');
        })(), ['http_code' => 500]));

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame('HTTP 500 returned for "https://store.test/search".', $exception->getMessage());
    }

    public function testATransportErrorHasNoCredentialsInItsMessage()
    {
        $exception = $this->failWith(new MockResponse('', ['error' => 'Could not resolve host for "https://user:p%40ss@store.test:8080/search?key=secret&q=a b".']));

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame('Could not resolve host for "https://store.test:8080/search".', $exception->getMessage());
        $this->assertInstanceOf(TransportExceptionInterface::class, $exception->getPrevious());
    }

    public function testInvalidJsonHasNoCredentialsInItsMessage()
    {
        $exception = $this->failWith(new MockResponse('{oops', ['response_headers' => ['content-type' => 'application/json']]));

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertStringStartsWith('Invalid JSON: ', $exception->getMessage());
        $this->assertStringContainsString('https://store.test/search', $exception->getMessage());
        $this->assertStringNotContainsString('secret', $exception->getMessage());
        $this->assertInstanceOf(DecodingExceptionInterface::class, $exception->getPrevious());
    }

    public function testExceptionsOfTheJsonFunctionsAreConverted()
    {
        $previous = new \JsonException('Syntax error');

        $exception = HttpExceptionConverter::convert($previous);

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame('Invalid JSON: Syntax error', $exception->getMessage());
        $this->assertSame($previous, $exception->getPrevious());
    }

    public function testAnInvalidUrlIsAnInvalidArgument()
    {
        $exception = $this->convertFailure(HttpClient::create(), 'search?key=secret');

        $this->assertInstanceOf(InvalidArgumentException::class, $exception);
        $this->assertSame('Invalid URL: scheme is missing in "search". Did you forget to add "http(s)://"?', $exception->getMessage());
        $this->assertInstanceOf(TransportExceptionInterface::class, $exception->getPrevious());
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('provideInvalidRequests')]
    public function testAnInvalidRequestHasNoCredentialsInItsMessage(string $url, array $options = [])
    {
        $exception = $this->convertFailure(HttpClient::create(), $url, $options);

        $this->assertInstanceOf(InvalidArgumentException::class, $exception);
        $this->assertNotSame('', $exception->getMessage());
        $this->assertStringNotContainsString('secret', $exception->getMessage());
    }

    /**
     * @return iterable<string, array{0: string, 1?: array<string, mixed>}>
     */
    public static function provideInvalidRequests(): iterable
    {
        yield 'slash in password' => ['http://user:secret/1@localhost:1/x'];
        yield 'question mark in password' => ['http://user:secret?1@localhost:1/x'];
        yield 'missing scheme' => ['user:secret@localhost:1'];
        yield 'line break in header' => ['http://localhost:1', ['headers' => ['api-key' => "secret\n"]]];
        yield 'line break in token' => ['http://localhost:1', ['auth_bearer' => "secret\n"]];
        yield 'query of a malformed URL' => ['http://localhost:99999/a?key=secret'];
    }

    private function failWith(MockResponse $response): ExceptionInterface
    {
        return $this->convertFailure(new MockHttpClient($response), 'https://store.test/search?key=secret');
    }

    /**
     * @param array<string, mixed> $options
     */
    private function convertFailure(HttpClientInterface $httpClient, string $url, array $options = []): ExceptionInterface
    {
        try {
            $httpClient->request('GET', $url, $options)->toArray();
        } catch (HttpClientExceptionInterface $exception) {
            return HttpExceptionConverter::convert($exception);
        }

        $this->fail('An exception should have been thrown.');
    }
}
