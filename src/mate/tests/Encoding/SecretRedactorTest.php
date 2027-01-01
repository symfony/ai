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
        yield 'URL query' => [
            'Request: "GET https://api.example.com/v1/users?api_key=key-secret"',
            'key-secret',
            'Request: "GET https://api.example.com/v1/users?***REDACTED***"',
        ];
        yield 'URL query without a sensitive name' => [
            'Matched route for "http://localhost/login/check?user=jane&hash=link-secret".',
            'link-secret',
            'Matched route for "http://localhost/login/check?***REDACTED***".',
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
            'Connection to redis://localhost:6379 refused',
        ];
        yield 'session identifier' => [
            'Stored session_id=session-secret for jane',
            'session-secret',
            'Stored session_id=***REDACTED*** for jane',
        ];
        yield 'JSON field' => [
            '{"csrf_token":"csrf-secret","user":"jane"}',
            'csrf-secret',
            '{"csrf_token":***REDACTED***,"user":"jane"}',
        ];
        yield 'key without separator' => [
            'Signed with AWSSecretAccessKey=access-key-secret',
            'access-key-secret',
            'Signed with AWSSecretAccessKey=***REDACTED***',
        ];
        yield 'value with a comma' => [
            'Login failed with password=ab,cd-secret',
            'cd-secret',
            'Login failed with password=***REDACTED***',
        ];
        yield 'JSON value with an escaped quote' => [
            '{"password":"ab\\"cd-secret","user":"jane"}',
            'cd-secret',
            '{"password":***REDACTED***,"user":"jane"}',
        ];
        yield 'PHP array' => [
            "['user' => 'jane', 'password' => 'array-secret']",
            'array-secret',
            "['user' => 'jane', 'password' => ***REDACTED***]",
        ];
        yield 'cookie header' => [
            'Cookie: PHPSESSID=session-secret; remember=remember-secret',
            'remember-secret',
            'Cookie: ***REDACTED***',
        ];
        yield 'set-cookie header' => [
            'Set-Cookie: sid=cookie-secret; Path=/; HttpOnly',
            'cookie-secret',
            'Set-Cookie: ***REDACTED***',
        ];
        yield 'cookie header of a curl command' => [
            "curl -H 'Cookie: a=b; c=cookie-secret' https://example.com",
            'cookie-secret',
            "curl -H 'Cookie: ***REDACTED***' https://example.com",
        ];
        yield 'query of a bare target' => [
            'Calling /callback?code=code-secret&page=2',
            'code-secret',
            'Calling /callback?***REDACTED***',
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
        yield 'path in prose ending in a question mark' => ['Did you mean /login?'];
        yield 'matched route' => ['Matched route "app_login".'];
        yield 'scope resolution' => ['Access denied by Security\TokenStorage::getToken()'];
        yield 'file and line' => ['[object] (RuntimeException(code: 0): Boom at /app/src/Security/TokenAuthenticator.php:42)'];
        yield 'host and port' => ['Connection to redis://session-cache:6379 refused'];
        yield 'basic in prose' => ['Falling back to basic authentication'];
        yield 'digest in prose' => ['Sending digest to 42 users'];
        yield 'token count' => ['Prompt used token_count=1234 and max_tokens=100'];
        yield 'tokenizer' => ['tokenizer: gpt2 loaded'];
        yield 'session state' => ['session: started'];
        yield 'access key identifier' => ['Signed with AWSAccessKeyId=AKIAIOSFODNN7EXAMPLE'];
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
        $this->assertSame('https://api.example.com/v1/users?***REDACTED***', $data['url']);
        $this->assertSame('***REDACTED***', $data['nested']['jwt']);
        $this->assertSame(['Authorization: ***REDACTED***'], $data['nested']['headers']);
        $this->assertSame('visible', $data['nested']['note']);
    }

    public function testRedactUrlDropsUserinfoAndFragmentAndMasksQueryAndTokens()
    {
        $this->assertSame(
            'https://example.com/reset-password?***REDACTED***',
            SecretRedactor::redactUrl('https://jane:pw@example.com/reset-password?token=reset-secret&email=jane#top'),
        );
        $this->assertSame('/login/check?***REDACTED***', SecretRedactor::redactUrl('/login/check?user=jane&hash=link-secret'));
        $this->assertSame(
            'https://example.com/reset/***REDACTED***/confirm?***REDACTED***',
            SecretRedactor::redactUrl('https://example.com/reset/0123456789abcdef0123456789abcdef/confirm?ref=ABCdef0123456789xyz&lang=en&5f2b8c0d9e1a4b3c2d1e'),
        );
        $this->assertSame('http://localhost/api/users', SecretRedactor::redactUrl('http://localhost/api/users'));
        $this->assertSame('***REDACTED***', SecretRedactor::redactUrl('http:///reset?token=reset-secret'));
    }
}
