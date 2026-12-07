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

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\BadRequestException;

final class BadRequestExceptionTest extends TestCase
{
    public function testItKeepsTheArgumentsOfTheBaseException()
    {
        $previous = new \RuntimeException('previous');

        $exception = new BadRequestException('bad request', 400, $previous);

        $this->assertSame('bad request', $exception->getMessage());
        $this->assertSame(400, $exception->getCode());
        $this->assertSame($previous, $exception->getPrevious());
        $this->assertNull($exception->getProviderCode());
        $this->assertNull($exception->getErrorType());
    }

    public function testItCarriesTheProviderCodeAndType()
    {
        $exception = new BadRequestException('bad request', providerCode: 'tool_use_failed', errorType: 'invalid_request_error');

        $this->assertSame(0, $exception->getCode());
        $this->assertSame('tool_use_failed', $exception->getProviderCode());
        $this->assertSame('invalid_request_error', $exception->getErrorType());
    }
}
