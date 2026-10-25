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

use PHPUnit\Framework\TestCase;
use Symfony\AI\Store\HttpOptions;

final class HttpOptionsTest extends TestCase
{
    public function testRequestOptionsWin()
    {
        $options = HttpOptions::merge(['timeout' => 7.0, 'json' => ['a' => 1]], ['json' => ['b' => 2]]);

        $this->assertSame(['timeout' => 7.0, 'json' => ['b' => 2]], $options);
    }

    public function testHeadersAreMergedByNameIgnoringCase()
    {
        $options = HttpOptions::merge(
            ['headers' => ['X-Request-Id' => 'abc', 'content-type' => 'text/plain', 'ACCEPT: text/html', 'X-Trace: 1']],
            ['headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json']],
        );

        $this->assertSame([
            'X-Request-Id' => 'abc',
            0 => 'X-Trace: 1',
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], $options['headers']);
    }

    public function testHeadersAreKeptWhenTheRequestHasNone()
    {
        $options = HttpOptions::merge(['headers' => ['X-Request-Id' => 'abc']], ['json' => []]);

        $this->assertSame(['X-Request-Id' => 'abc'], $options['headers']);
    }
}
