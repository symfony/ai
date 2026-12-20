<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\StructuredOutput;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\StructuredOutput\Serializer;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\ContextDateDto;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\SerializedNameOrder;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\SerializedPathDto;

final class SerializerTest extends TestCase
{
    public function testDeserializeNestedSerializedNames()
    {
        $order = (new Serializer())->deserialize('{"main_item": {"serving_size": 3}, "items": [{"serving_size": 4}]}', SerializedNameOrder::class, 'json');

        $this->assertSame(3, $order->mainItem->servingSize);
        $this->assertSame(4, $order->items[0]->servingSize);
    }

    public function testDeserializeSerializedPath()
    {
        $dto = (new Serializer())->deserialize('{"meta": {"author": "Jane"}, "title": "Recipes"}', SerializedPathDto::class, 'json');

        $this->assertSame('Jane', $dto->author);
        $this->assertSame('Recipes', $dto->title);
    }

    public function testDeserializeHonorsContextDateFormat()
    {
        $dto = (new Serializer())->deserialize('{"date": "20.12.2026"}', ContextDateDto::class, 'json');

        $this->assertSame('2026-12-20', $dto->date->format('Y-m-d'));
    }
}
