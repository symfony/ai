<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Tests\Invocation;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Exception\HandlerNotWiredException;
use Symfony\AI\Mate\Invocation\HandlerInvoker;
use Symfony\Component\DependencyInjection\Container;

/**
 * @author Saiful Islam Feroz <saif012@gmail.com>
 */
final class HandlerInvokerTest extends TestCase
{
    public function testUnregisteredHandlerErrorDoesNotAssumeWhereTheBinaryLives()
    {
        $invoker = new HandlerInvoker(new Container());

        $this->expectException(HandlerNotWiredException::class);
        $this->expectExceptionMessage('Run "mate discover" and "composer dump-autoload"');

        $invoker->call(\ArrayObject::class, 'count', []);
    }
}
