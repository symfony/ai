<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Gradium\Tests;

use Symfony\AI\Platform\Bridge\Gradium\Gradium;
use Symfony\AI\Platform\Bridge\Gradium\ModelCatalog;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\Test\ModelCatalogTestCase;

final class ModelCatalogTest extends ModelCatalogTestCase
{
    public static function modelsProvider(): iterable
    {
        yield 'default' => ['default', Gradium::class, [
            Capability::INPUT_TEXT,
            Capability::INPUT_AUDIO,
            Capability::TEXT_TO_SPEECH,
            Capability::SPEECH_TO_TEXT,
            Capability::OUTPUT_AUDIO,
            Capability::OUTPUT_TEXT,
            Capability::OUTPUT_STREAMING,
        ]];
    }

    protected function createModelCatalog(): ModelCatalogInterface
    {
        return new ModelCatalog();
    }
}
