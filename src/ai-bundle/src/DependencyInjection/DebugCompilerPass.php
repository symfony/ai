<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle\DependencyInjection;

use Symfony\AI\Agent\MessageStore\TraceableMessageStore;
use Symfony\AI\Agent\Toolbox\TraceableToolbox;
use Symfony\AI\Agent\TraceableAgent;
use Symfony\AI\Platform\CallerStack;
use Symfony\AI\Platform\TraceablePlatform;
use Symfony\AI\Store\TraceableStore;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function Symfony\Component\String\u;

final class DebugCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->getParameter('kernel.debug')) {
            return;
        }

        $container->setDefinition('ai.traceable.caller_stack', new Definition(CallerStack::class))
            ->addTag('kernel.reset', ['method' => 'reset']);
        $callerStack = new Reference('ai.traceable.caller_stack');

        foreach (array_keys($container->findTaggedServiceIds('ai.platform')) as $platform) {
            $traceablePlatformDefinition = (new Definition(TraceablePlatform::class))
                ->setDecoratedService($platform, priority: -1024)
                ->setArguments([
                    new Reference('.inner'),
                    new Reference('debug.stopwatch', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $callerStack,
                ])
                ->addTag('ai.traceable_platform', ['name' => $platform])
                ->addTag('kernel.reset', ['method' => 'reset']);
            $suffix = u($platform)->after('ai.platform.')->toString();
            $container->setDefinition('ai.traceable_platform.'.$suffix, $traceablePlatformDefinition);
        }

        foreach (array_keys($container->findTaggedServiceIds('ai.message_store')) as $messageStore) {
            $traceableMessageStoreDefinition = (new Definition(TraceableMessageStore::class))
                ->setDecoratedService($messageStore, priority: -1024)
                ->setArguments([
                    new Reference('.inner'),
                    new Reference(ClockInterface::class),
                ])
                ->addTag('ai.traceable_message_store', ['name' => $messageStore])
                ->addTag('kernel.reset', ['method' => 'reset']);
            $suffix = u($messageStore)->after('ai.message_store.')->toString();
            $container->setDefinition('ai.traceable_message_store.'.$suffix, $traceableMessageStoreDefinition);
        }

        foreach (array_keys($container->findTaggedServiceIds('ai.toolbox')) as $toolbox) {
            $suffix = u($toolbox)->after('ai.toolbox.')->toString();
            $faultTolerantToolbox = 'ai.fault_tolerant_toolbox.'.$suffix;
            // Below the fault tolerant toolbox, which turns the exceptions of tools into results
            $decorated = $container->hasDefinition($faultTolerantToolbox) ? $faultTolerantToolbox.'.inner' : $toolbox;
            $traceableToolboxDefinition = (new Definition(TraceableToolbox::class))
                ->setDecoratedService($decorated, priority: -1024)
                ->setArguments([
                    new Reference('.inner'),
                    new Reference('debug.stopwatch', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $callerStack,
                ])
                ->addTag('ai.traceable_toolbox', ['name' => $toolbox])
                ->addTag('kernel.reset', ['method' => 'reset']);
            $container->setDefinition('ai.traceable_toolbox.'.$suffix, $traceableToolboxDefinition);
        }

        foreach (array_keys($container->findTaggedServiceIds('ai.agent')) as $agent) {
            $traceableAgentDefinition = (new Definition(TraceableAgent::class))
                ->setDecoratedService($agent, priority: -1024)
                ->setArguments([
                    new Reference('.inner'),
                    new Reference(ClockInterface::class),
                    new Reference('debug.stopwatch', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $callerStack,
                ])
                ->addTag('ai.traceable_agent', ['name' => $agent])
                ->addTag('kernel.reset', ['method' => 'reset']);
            $suffix = u($agent)->after('ai.agent.')->toString();
            $container->setDefinition('ai.traceable_agent.'.$suffix, $traceableAgentDefinition);
        }

        foreach (array_keys($container->findTaggedServiceIds('ai.store')) as $store) {
            $traceableStoreDefinition = (new Definition(TraceableStore::class))
                ->setDecoratedService($store, priority: -1024)
                ->setArguments([new Reference('.inner')])
                ->addTag('ai.traceable_store', ['name' => $store])
                ->addTag('kernel.reset', ['method' => 'reset']);
            $suffix = u($store)->after('ai.store.')->toString();
            $container->setDefinition('ai.traceable_store.'.$suffix, $traceableStoreDefinition);
        }
    }
}
