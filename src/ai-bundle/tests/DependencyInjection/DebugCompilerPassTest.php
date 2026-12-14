<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\MessageStore\TraceableMessageStore;
use Symfony\AI\Agent\Toolbox\ChainToolbox;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\FaultTolerantToolbox;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\TraceableToolbox;
use Symfony\AI\Agent\TraceableAgent;
use Symfony\AI\AiBundle\DependencyInjection\DebugCompilerPass;
use Symfony\AI\Platform\CallerStack;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\TraceablePlatform;
use Symfony\AI\Store\TraceableStore;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;

final class DebugCompilerPassTest extends TestCase
{
    public function testProcessAddsTraceableDefinitionsInDebug()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $container->register('ai.platform.azure.eu', \stdClass::class)->addTag('ai.platform');
        $container->register('ai.message_store.memory.main', \stdClass::class)->addTag('ai.message_store');
        $container->register('ai.toolbox.my_agent', \stdClass::class)->addTag('ai.toolbox');
        $container->register('ai.agent.my_agent', \stdClass::class)->addTag('ai.agent');
        $container->register('ai.store.store', \stdClass::class)->addTag('ai.store');

        (new DebugCompilerPass())->process($container);

        $callerStack = $container->getDefinition('ai.traceable.caller_stack');
        $this->assertSame(CallerStack::class, $callerStack->getClass());
        $this->assertSame([['method' => 'reset']], $callerStack->getTag('kernel.reset'));

        $traceablePlatform = $container->getDefinition('ai.traceable_platform.azure.eu');
        $this->assertSame(TraceablePlatform::class, $traceablePlatform->getClass());
        $this->assertSame(['ai.platform.azure.eu', null, -1024], $traceablePlatform->getDecoratedService());
        $this->assertEquals([new Reference('.inner'), new Reference('debug.stopwatch', ContainerInterface::NULL_ON_INVALID_REFERENCE), new Reference('ai.traceable.caller_stack')], $traceablePlatform->getArguments());
        $this->assertTrue($traceablePlatform->hasTag('ai.traceable_platform'));
        $this->assertSame([['method' => 'reset']], $traceablePlatform->getTag('kernel.reset'));

        $traceableMessageStore = $container->getDefinition('ai.traceable_message_store.memory.main');
        $this->assertSame(TraceableMessageStore::class, $traceableMessageStore->getClass());
        $this->assertSame(['ai.message_store.memory.main', null, -1024], $traceableMessageStore->getDecoratedService());
        $this->assertEquals([new Reference('.inner'), new Reference(ClockInterface::class)], $traceableMessageStore->getArguments());
        $this->assertTrue($traceableMessageStore->hasTag('ai.traceable_message_store'));
        $this->assertSame([['method' => 'reset']], $traceableMessageStore->getTag('kernel.reset'));

        $traceableToolbox = $container->getDefinition('ai.traceable_toolbox.my_agent');
        $this->assertSame(TraceableToolbox::class, $traceableToolbox->getClass());
        $this->assertSame(['ai.toolbox.my_agent', null, -1024], $traceableToolbox->getDecoratedService());
        $this->assertEquals([new Reference('.inner'), new Reference('debug.stopwatch', ContainerInterface::NULL_ON_INVALID_REFERENCE), new Reference('ai.traceable.caller_stack')], $traceableToolbox->getArguments());
        $this->assertTrue($traceableToolbox->hasTag('ai.traceable_toolbox'));
        $this->assertSame([['method' => 'reset']], $traceableToolbox->getTag('kernel.reset'));

        $traceableAgent = $container->getDefinition('ai.traceable_agent.my_agent');
        $this->assertSame(TraceableAgent::class, $traceableAgent->getClass());
        $this->assertSame(['ai.agent.my_agent', null, -1024], $traceableAgent->getDecoratedService());
        $this->assertEquals([new Reference('.inner'), new Reference(ClockInterface::class), new Reference('debug.stopwatch', ContainerInterface::NULL_ON_INVALID_REFERENCE), new Reference('ai.traceable.caller_stack')], $traceableAgent->getArguments());
        $this->assertTrue($traceableAgent->hasTag('ai.traceable_agent'));
        $this->assertSame([['method' => 'reset']], $traceableAgent->getTag('kernel.reset'));

        $traceableStore = $container->getDefinition('ai.traceable_store.store');
        $this->assertSame(TraceableStore::class, $traceableStore->getClass());
        $this->assertSame(['ai.store.store', null, -1024], $traceableStore->getDecoratedService());
        $this->assertEquals([new Reference('.inner')], $traceableStore->getArguments());
        $this->assertTrue($traceableStore->hasTag('ai.traceable_store'));
        $this->assertSame([['method' => 'reset']], $traceableStore->getTag('kernel.reset'));
    }

    public function testTraceableDefinitionsCarryTheDecoratedServiceIdAsTagName()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $container->register('ai.platform.azure.eu', \stdClass::class)->addTag('ai.platform');
        $container->register('ai.message_store.memory.main', \stdClass::class)->addTag('ai.message_store');
        $container->register('ai.toolbox.my_agent', \stdClass::class)->addTag('ai.toolbox');
        $container->register('ai.agent.my_agent', \stdClass::class)->addTag('ai.agent');
        $container->register('ai.store.store', \stdClass::class)->addTag('ai.store');

        (new DebugCompilerPass())->process($container);

        $this->assertSame([['name' => 'ai.platform.azure.eu']], $container->getDefinition('ai.traceable_platform.azure.eu')->getTag('ai.traceable_platform'));
        $this->assertSame([['name' => 'ai.message_store.memory.main']], $container->getDefinition('ai.traceable_message_store.memory.main')->getTag('ai.traceable_message_store'));
        $this->assertSame([['name' => 'ai.toolbox.my_agent']], $container->getDefinition('ai.traceable_toolbox.my_agent')->getTag('ai.traceable_toolbox'));
        $this->assertSame([['name' => 'ai.agent.my_agent']], $container->getDefinition('ai.traceable_agent.my_agent')->getTag('ai.traceable_agent'));
        $this->assertSame([['name' => 'ai.store.store']], $container->getDefinition('ai.traceable_store.store')->getTag('ai.traceable_store'));
    }

    public function testTracesToolsBelowTheFaultTolerantToolbox()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);
        $container->register('ai.toolbox.main', Toolbox::class)->setArguments([[]])->addTag('ai.toolbox');
        $container->register('ai.fault_tolerant_toolbox.main', FaultTolerantToolbox::class)
            ->setArguments([new Reference('.inner')])
            ->setDecoratedService('ai.toolbox.main', priority: -1024);
        $container->register('app.toolbox', ChainToolbox::class)
            ->setArguments([[new Reference('.inner')]])
            ->setDecoratedService('ai.toolbox.main');
        $container->register('collector', \IteratorIterator::class)
            ->setArguments([new TaggedIteratorArgument('ai.traceable_toolbox', 'name')])
            ->setPublic(true);
        $container->setAlias('toolbox', 'ai.toolbox.main')->setPublic(true);

        $container->addCompilerPass(new DebugCompilerPass());
        $container->compile();

        $toolbox = $container->get('toolbox');
        $this->assertInstanceOf(FaultTolerantToolbox::class, $toolbox);
        $this->assertStringContainsString('"unknown" was not found', $toolbox->execute(new ToolCall('1', 'unknown'))->getResult());

        $traced = iterator_to_array($container->get('collector')->getInnerIterator());
        $this->assertSame(['ai.toolbox.main'], array_keys($traced));
        $this->assertInstanceOf(TraceableToolbox::class, $traced['ai.toolbox.main']);
        $this->assertSame([ToolNotFoundException::class], array_column($traced['ai.toolbox.main']->getFailures(), 'class'));
    }

    public function testProcessSkipsWhenDebugDisabled()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);

        $container->register('ai.platform.anthropic', \stdClass::class)->addTag('ai.platform');
        $container->register('ai.message_store.memory.main', \stdClass::class)->addTag('ai.message_store');
        $container->register('ai.toolbox.my_agent', \stdClass::class)->addTag('ai.toolbox');
        $container->register('ai.agent.my_agent', \stdClass::class)->addTag('ai.agent');
        $container->register('ai.store.store', \stdClass::class)->addTag('ai.store');

        (new DebugCompilerPass())->process($container);

        $this->assertFalse($container->hasDefinition('ai.traceable.caller_stack'));
        $this->assertFalse($container->hasDefinition('ai.traceable_platform.anthropic'));
        $this->assertFalse($container->hasDefinition('ai.traceable_message_store.memory.main'));
        $this->assertFalse($container->hasDefinition('ai.traceable_toolbox.my_agent'));
        $this->assertFalse($container->hasDefinition('ai.traceable_agent.my_agent'));
        $this->assertFalse($container->hasDefinition('ai.traceable_store.store'));
    }

    public function testTracesServicesWithTheSameLastIdSegment()
    {
        $services = [
            'ai.agent' => ['ai.agent.support', 'app.support'],
            'ai.message_store' => ['ai.message_store.cache.main', 'ai.message_store.session.main'],
            'ai.store' => ['ai.store.postgres.blog', 'ai.store.redis.blog'],
            'ai.toolbox' => ['ai.toolbox.support', 'app.toolbox.support'],
        ];

        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);
        foreach ($services as $tag => $ids) {
            foreach ($ids as $id) {
                $container->register($id, \stdClass::class)->addTag($tag);
            }
        }

        (new DebugCompilerPass())->process($container);

        foreach ($services as $tag => $ids) {
            $traced = array_merge(...array_values($container->findTaggedServiceIds(str_replace('ai.', 'ai.traceable_', $tag))));
            $this->assertSame($ids, array_column($traced, 'name'));
        }
    }
}
