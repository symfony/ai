<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle\Tests\Platform;

use PHPUnit\Framework\TestCase;
use Symfony\AI\AiBundle\Platform\ModelOptionsPlatform;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\TextResult;

final class ModelOptionsPlatformTest extends TestCase
{
    public function testOptionsOfTheModelKeepTheirTypes()
    {
        $result = $this->createResult();
        $inner = $this->createMock(PlatformInterface::class);
        $inner->expects($this->once())
            ->method('invoke')
            ->with('gpt-4o-mini', 'Hello', ['stream' => false, PlatformOptions::PROVIDER_OPTIONS => ['user' => '007', 'metadata' => ['order' => '42']]])
            ->willReturn($result);

        $platform = new ModelOptionsPlatform($inner, 'gpt-4o-mini', ['user' => '007', 'metadata' => ['order' => '42'], 'stream' => false]);

        $this->assertSame($result, $platform->invoke('gpt-4o-mini', 'Hello'));
    }

    public function testOptionsOfTheInvocationWin()
    {
        $inner = $this->createMock(PlatformInterface::class);
        $inner->expects($this->once())
            ->method('invoke')
            ->with('gpt-4o-mini', 'Hello', ['temperature' => 0.2, PlatformOptions::PROVIDER_OPTIONS => ['user' => '007', 'seed' => 2]])
            ->willReturn($this->createResult());

        $platform = new ModelOptionsPlatform($inner, 'gpt-4o-mini', ['temperature' => 0.7, 'user' => '007', 'seed' => 1]);
        $platform->invoke('gpt-4o-mini', 'Hello', ['temperature' => 0.2, PlatformOptions::PROVIDER_OPTIONS => ['seed' => 2]]);
    }

    public function testOptionsAreNotAddedToAnotherModel()
    {
        $model = new Model('gpt-5', [Capability::INPUT_MESSAGES]);
        $inner = $this->createMock(PlatformInterface::class);
        $inner->expects($this->exactly(2))
            ->method('invoke')
            ->willReturnCallback(function (string|Model $invokedModel, array|string|object $input, array $options) use ($model): DeferredResult {
                $this->assertContains($invokedModel, ['gpt-5', $model]);
                $this->assertSame([PlatformOptions::PROVIDER_OPTIONS => ['seed' => 1]], $options);

                return $this->createResult();
            });

        $platform = new ModelOptionsPlatform($inner, 'gpt-4o-mini', ['temperature' => 0.7]);
        $platform->invoke('gpt-5', 'Hello', [PlatformOptions::PROVIDER_OPTIONS => ['seed' => 1]]);
        $platform->invoke($model, 'Hello', [PlatformOptions::PROVIDER_OPTIONS => ['seed' => 1]]);
    }

    public function testModelCatalogOfThePlatformIsReturned()
    {
        $catalog = $this->createStub(ModelCatalogInterface::class);
        $inner = $this->createStub(PlatformInterface::class);
        $inner->method('getModelCatalog')->willReturn($catalog);

        $this->assertSame($catalog, (new ModelOptionsPlatform($inner, 'gpt-4o-mini', ['temperature' => 0.7]))->getModelCatalog());
    }

    private function createResult(): DeferredResult
    {
        return new DeferredResult(new PlainConverter(new TextResult('Hi')), new InMemoryRawResult([]));
    }
}
