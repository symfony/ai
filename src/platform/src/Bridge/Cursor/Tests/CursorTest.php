<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Cursor\Cursor;

final class CursorTest extends TestCase
{
    public function testItCreatesCursorWithDefaults()
    {
        $model = new Cursor('auto');

        $this->assertSame('auto', $model->getName());
        $this->assertSame([], $model->getCapabilities());
        $this->assertSame([], $model->getOptions());
    }
}
