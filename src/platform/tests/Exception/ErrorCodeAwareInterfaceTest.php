<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Exception;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Exception\ContentFilterException;
use Symfony\AI\Platform\Exception\ErrorCodeAwareInterface;
use Symfony\AI\Platform\Exception\ExceedContextSizeException;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\InvalidRequestException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\MissingModelSupportException;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\AI\Platform\Model;

final class ErrorCodeAwareInterfaceTest extends TestCase
{
    #[DataProvider('provideExceptions')]
    public function testExceptionReportsItsCode(ErrorCodeAwareInterface $exception, string $code)
    {
        $this->assertSame($code, $exception->getErrorCode());
    }

    /**
     * @return iterable<string, array{ErrorCodeAwareInterface, string}>
     */
    public static function provideExceptions(): iterable
    {
        yield 'rate limit' => [new RateLimitExceededException(30), 'rate_limit_exceeded'];
        yield 'server error' => [new ServerException(503), 'provider_error'];
        yield 'authentication' => [new AuthenticationException('Unauthorized'), 'authentication_failed'];
        yield 'bad request' => [new BadRequestException('Bad Request'), 'bad_request'];
        yield 'invalid request' => [new InvalidRequestException('Invalid Request'), 'bad_request'];
        yield 'model not found' => [new ModelNotFoundException('Not Found'), 'model_not_found'];
        yield 'missing model support' => [MissingModelSupportException::forToolCalling(new Model('some-model')), 'unsupported_capability'];
        yield 'content filter' => [new ContentFilterException('Filtered'), 'content_filtered'];
        yield 'context size' => [new ExceedContextSizeException('Too long'), 'context_length_exceeded'];
        yield 'transport' => [new TransportException('Timeout'), 'transport_error'];
        yield 'incomplete stream' => [new IncompleteStreamException('Truncated'), 'incomplete_stream'];
        yield 'max output tokens' => [new MaxOutputTokensException('Truncated'), 'max_output_tokens_exceeded'];
    }
}
