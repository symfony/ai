<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Result;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\AI\Platform\Result\HttpExceptionConverter;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException as HttpClientInvalidArgumentException;
use Symfony\Component\HttpClient\Exception\TransportException as HttpClientTransportException;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class HttpExceptionConverterTest extends TestCase
{
    #[DataProvider('invalidUrls')]
    public function testRemovesCredentialsOfInvalidUrl(string $message, string $expected)
    {
        $exception = new HttpClientInvalidArgumentException($message);
        $converted = (new HttpExceptionConverter())->convert($exception);

        $this->assertInstanceOf(InvalidArgumentException::class, $converted);
        $this->assertSame($expected, $converted->getMessage());
        $this->assertSame($exception, $converted->getPrevious());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidUrls(): iterable
    {
        yield 'missing scheme' => ['Invalid URL: scheme is missing in "cdn.example.com/v.mp4?signature=secret". Did you forget to add "http(s)://"?', 'Invalid URL: scheme is missing in "cdn.example.com/v.mp4". Did you forget to add "http(s)://"?'];
        yield 'missing scheme and path' => ['Invalid URL: scheme is missing in "cdn.example.com?signature=secret". Did you forget to add "http(s)://"?', 'Invalid URL: scheme is missing in "cdn.example.com". Did you forget to add "http(s)://"?'];
        yield 'only a query' => ['Invalid URL: scheme is missing in "?key=secret". Did you forget to add "http(s)://"?', 'Invalid URL: scheme is missing in "". Did you forget to add "http(s)://"?'];
        yield 'unsupported scheme' => ['Unsupported scheme in "ftp://user:secret@example.com/v.mp4?key=secret": "http" or "https" expected.', 'Unsupported scheme in "ftp://example.com/v.mp4": "http" or "https" expected.'];
    }

    #[DataProvider('transportMessages')]
    public function testRemovesCredentialsOfTransportError(string $message, string $expected)
    {
        $exception = new HttpClientTransportException($message);
        $converted = (new HttpExceptionConverter())->convert($exception);

        $this->assertInstanceOf(TransportException::class, $converted);
        $this->assertSame($expected, $converted->getMessage());
        $this->assertSame($exception, $converted->getPrevious());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function transportMessages(): iterable
    {
        yield 'timeout' => ['Idle timeout reached for "https://example.com/v.mp4?signature=secret".', 'Idle timeout reached for "https://example.com/v.mp4".'];
        yield 'curl' => ['Failed to connect to example.com port 443: Could not connect to server for "https://example.com:443/v.mp4?key=secret".', 'Failed to connect to example.com port 443: Could not connect to server for "https://example.com:443/v.mp4".'];
        yield 'fopen' => ['fopen(https://user:secret@example.com/v.mp4?key=secret): Failed to open stream: HTTP request failed!', 'fopen(https://example.com/v.mp4): Failed to open stream: HTTP request failed!'];
        yield 'at sign in path' => ['Idle timeout reached for "https://example.com/models/claude@20250101:predict?key=secret".', 'Idle timeout reached for "https://example.com/models/claude@20250101:predict".'];
        yield 'no URL' => ['Is the "proxy" up? Host "example.com" said "really?" for "user@example.com" #1.', 'Is the "proxy" up? Host "example.com" said "really?" for "user@example.com" #1.'];
    }

    public function testRemovesCredentialsWhenErrorResponseCannotBeRead()
    {
        $url = 'https://example.com/v1?key=secret';
        $transportException = new HttpClientTransportException('Idle timeout reached for "'.$url.'".');

        $unreadable = $this->createStub(ResponseInterface::class);
        $unreadable->method('getStatusCode')->willReturn(400);
        $unreadable->method('getContent')->willThrowException($transportException);
        $unreadable->method('toArray')->willThrowException($transportException);
        $unreadable->method('getInfo')->willReturnMap([['http_code', 400], ['url', $url], ['response_headers', []]]);

        $converted = (new HttpExceptionConverter())->convert(new ClientException($unreadable));

        $this->assertInstanceOf(TransportException::class, $converted);
        $this->assertSame('Idle timeout reached for "https://example.com/v1".', $converted->getMessage());
        $this->assertSame($transportException, $converted->getPrevious());
    }
}
