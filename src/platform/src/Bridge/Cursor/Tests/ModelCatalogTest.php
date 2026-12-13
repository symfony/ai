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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Cursor\Cursor;
use Symfony\AI\Platform\Bridge\Cursor\ModelCatalog;
use Symfony\AI\Platform\Capability;

final class ModelCatalogTest extends TestCase
{
    #[TestWith(['auto'])]
    #[TestWith(['gpt-5.3-codex-low'])]
    public function testAcceptsListedAndUnlistedModels(string $name)
    {
        $model = (new ModelCatalog())->getModel($name);

        $this->assertInstanceOf(Cursor::class, $model);
        $this->assertSame($name, $model->getName());
        $this->assertTrue($model->supports(Capability::OUTPUT_STREAMING));
    }
}
