<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Tests\Encoding;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Encoding\SecretRedactor;

/**
 * @author Grégoire Pineau <lyrixx@lyrixx.info>
 */
final class SecretRedactorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideTextWithSecrets(): iterable
    {
        yield 'sensitive query parameter' => [
            'Request: "GET https://api.example.com/v1/users?api_key=key-secret"',
            'key-secret',
            'Request: "GET https://api.example.com/v1/users?api_key=***REDACTED***',
        ];
        yield 'authorization header with any scheme' => [
            'Authorization: Token header-secret',
            'header-secret',
            'Authorization: ***REDACTED***',
        ];
        yield 'bearer token' => [
            'retrying with Bearer bearer.secret-value',
            'bearer.secret-value',
            'retrying with Bearer ***REDACTED***',
        ];
        yield 'DSN password' => [
            'Connection to redis://:dsn-secret@localhost:6379 refused',
            'dsn-secret',
            'Connection to redis://:***REDACTED***@localhost:6379 refused',
        ];
        yield 'key from the shared list' => [
            'Stored session_id=session-secret for jane',
            'session-secret',
            'Stored session_id=***REDACTED*** for jane',
        ];
        yield 'JSON key from the shared list' => [
            '{"csrf_token":"csrf-secret","user":"jane"}',
            'csrf-secret',
            '{"csrf_token":***REDACTED***,"user":"jane"}',
        ];
        yield 'key without separator' => [
            'Signed with AWSAccessKeyId=access-key-secret',
            'access-key-secret',
            'Signed with AWSAccessKeyId=***REDACTED***',
        ];
        yield 'hyphenated header name' => [
            'X-Api-Key: api-key-secret',
            'api-key-secret',
            'X-Api-Key: ***REDACTED***',
        ];
        yield 'key after an escaped line break' => [
            'Body: "user=jane\npassword=escaped-secret"',
            'escaped-secret',
            'Body: "user=jane\npassword=***REDACTED***',
        ];
    }

    #[DataProvider('provideTextWithSecrets')]
    public function testRedactTextMasksSecrets(string $text, string $secret, string $expected)
    {
        $redacted = SecretRedactor::redactText($text);

        $this->assertStringNotContainsString($secret, $redacted);
        $this->assertStringStartsWith($expected, $redacted);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTextWithoutSecrets(): iterable
    {
        yield 'event listener' => ['Notified event "kernel.request" to listener "Symfony\Component\HttpKernel\EventListener\SessionListener::onKernelRequest".'];
        yield 'uncaught exception of a namespaced class' => ['Uncaught PHP Exception Symfony\Component\Security\Core\Exception\BadCredentialsException: "Bad credentials." at UserAuthenticator.php line 42'];
        yield 'URL without sensitive parameter' => ['Request: "GET https://api.example.com/v1/users?page=2&sort=name"'];
        yield 'matched route' => ['Matched route "app_login".'];
        yield 'scope resolution' => ['Access denied by Security\TokenStorage::getToken()'];
        yield 'file and line' => ['[object] (RuntimeException(code: 0): Boom at /app/src/Security/TokenAuthenticator.php:42)'];
        yield 'host and port' => ['Connection to redis://session-cache:6379 refused'];
        yield 'basic in prose' => ['Falling back to basic authentication'];
        yield 'digest in prose' => ['Sending digest to 42 users'];
    }

    #[DataProvider('provideTextWithoutSecrets')]
    public function testRedactTextKeepsOrdinaryText(string $text)
    {
        $this->assertSame($text, SecretRedactor::redactText($text));
    }

    public function testRedactArrayMasksSensitiveKeysAndSecretsInStrings()
    {
        $data = SecretRedactor::redactArray([
            'user_id' => 42,
            'author' => 'jane',
            'password' => 'hunter2',
            'url' => 'https://api.example.com/v1/users?access_token=query-secret',
            'nested' => ['jwt' => 'jwt-secret', 'headers' => ['Authorization: Bearer bearer-secret'], 'note' => 'visible'],
        ]);

        $this->assertSame(42, $data['user_id']);
        $this->assertSame('jane', $data['author']);
        $this->assertSame('***REDACTED***', $data['password']);
        $this->assertSame('https://api.example.com/v1/users?access_token=***REDACTED***', $data['url']);
        $this->assertSame('***REDACTED***', $data['nested']['jwt']);
        $this->assertSame(['Authorization: ***REDACTED***'], $data['nested']['headers']);
        $this->assertSame('visible', $data['nested']['note']);
    }

    public function testRedactUrlDropsUserinfoAndFragmentAndMasksTheQueryString()
    {
        $this->assertSame(
            'https://example.com/reset-password?***REDACTED***',
            SecretRedactor::redactUrl('https://jane:pw@example.com/reset-password?token=reset-secret&email=jane#top'),
        );
        $this->assertSame('/login/check?***REDACTED***', SecretRedactor::redactUrl('/login/check?user=jane&hash=link-secret'));
        $this->assertSame('http://localhost/api/users', SecretRedactor::redactUrl('http://localhost/api/users'));
    }
}
