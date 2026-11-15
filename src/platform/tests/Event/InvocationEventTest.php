<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Event;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\ProviderInterface;

final class InvocationEventTest extends TestCase
{
    public function testGettersReturnCorrectValues()
    {
        $model = new class('test-model', [Capability::INPUT_MESSAGES, Capability::OUTPUT_TEXT]) extends Model {
        };

        $input = 'Hello, world!';
        $options = ['temperature' => 0.7];
        $provider = $this->createStub(ProviderInterface::class);

        $event = new InvocationEvent($model, $input, $options, $provider);

        $this->assertSame($model, $event->getModel());
        $this->assertSame($input, $event->getInput());
        $this->assertSame($options, $event->getOptions());
        $this->assertSame($provider, $event->getProvider());
    }

    public function testProviderIsOptional()
    {
        $model = new class('test-model', [Capability::INPUT_MESSAGES, Capability::OUTPUT_TEXT]) extends Model {
        };

        $this->assertNull((new InvocationEvent($model, 'Hello, world!'))->getProvider());
    }

    public function testSetInputChangesInput()
    {
        $model = new class('test-model', [Capability::INPUT_MESSAGES, Capability::OUTPUT_TEXT]) extends Model {
        };

        $originalInput = 'Hello, world!';
        $newInput = new MessageBag(Message::ofUser('Hello, world!'));

        $event = new InvocationEvent($model, $originalInput);
        $event->setInput($newInput);

        $this->assertSame($newInput, $event->getInput());
    }

    public function testOptionsOfTheModelAreMergedUnderTheInvocationOptions()
    {
        $event = new InvocationEvent(new Model('gpt-4o', [], ['temperature' => 0.5, 'top_p' => 0.9]), 'Hello', ['temperature' => 1.0]);

        $this->assertSame(['temperature' => 1.0, 'top_p' => 0.9], $event->getOptions());
    }

    public function testSetModelReplacesTheOptionsOfThePreviousModel()
    {
        $event = new InvocationEvent(
            new Model('original', [], ['consumed' => true, 'changed' => 'original', 'reasoning' => 'high', 'top_p' => 0.9, 'temperature' => 0.5]),
            'Hello',
            ['temperature' => 0.5],
        );

        $options = $event->getOptions();
        unset($options['consumed']);
        $options['changed'] = 'by listener';
        $event->setOptions($options);

        $event->setModel(new Model('replacement', [], ['consumed' => true, 'changed' => 'replacement', 'top_p' => 0.1, 'seed' => 42, 'temperature' => 0.7]));

        $options = $event->getOptions();
        ksort($options);
        $this->assertSame(['changed' => 'by listener', 'seed' => 42, 'temperature' => 0.5, 'top_p' => 0.1], $options);
    }

    public function testSetModelWithTheSameModelKeepsTheOptions()
    {
        $model = new Model('gpt-4o', [], ['temperature' => 0.5]);
        $event = new InvocationEvent($model, 'Hello');
        $event->setOptions([]);

        $event->setModel($model);

        $this->assertSame([], $event->getOptions());
    }

    public function testProviderOptionsOfTheModelAndTheInvocationAreMerged()
    {
        $model = new Model('gpt-4o', [], [PlatformOptions::PROVIDER_OPTIONS => ['top_p' => 0.9, 'seed' => 1]]);
        $event = new InvocationEvent($model, 'Hello', [PlatformOptions::PROVIDER_OPTIONS => ['seed' => 2]]);

        $this->assertSame([PlatformOptions::PROVIDER_OPTIONS => ['top_p' => 0.9, 'seed' => 2]], $event->getOptions());
    }

    public function testSetModelReplacesTheProviderOptionsOfThePreviousModel()
    {
        $model = new Model('gpt-4o', [], [PlatformOptions::PROVIDER_OPTIONS => ['top_p' => 0.9, 'seed' => 1]]);
        $event = new InvocationEvent($model, 'Hello', [PlatformOptions::PROVIDER_OPTIONS => ['seed' => 2]]);

        $event->setModel(new Model('gpt-5', [], [PlatformOptions::PROVIDER_OPTIONS => ['seed' => 3, 'verbosity' => 'low']]));

        $this->assertSame([PlatformOptions::PROVIDER_OPTIONS => ['seed' => 2, 'verbosity' => 'low']], $event->getOptions());
    }

    public function testSetModelDropsTheProviderOptionsOfThePreviousModel()
    {
        $event = new InvocationEvent(new Model('gpt-4o', [], [PlatformOptions::PROVIDER_OPTIONS => ['top_p' => 0.9]]), 'Hello');

        $event->setModel(new Model('gpt-5'));

        $this->assertSame([], $event->getOptions());
    }

    public function testWorksWithDifferentInputTypes()
    {
        $model = new class('test-model', [Capability::INPUT_MESSAGES, Capability::OUTPUT_TEXT]) extends Model {
        };

        // Test with string
        $stringEvent = new InvocationEvent($model, 'string input');
        $this->assertIsString($stringEvent->getInput());

        // Test with array
        $arrayEvent = new InvocationEvent($model, ['key' => 'value']);
        $this->assertIsArray($arrayEvent->getInput());

        // Test with object
        $objectInput = new MessageBag();
        $objectEvent = new InvocationEvent($model, $objectInput);
        $this->assertSame($objectInput, $objectEvent->getInput());
    }
}
