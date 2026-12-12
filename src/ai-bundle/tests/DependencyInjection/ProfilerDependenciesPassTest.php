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
use Symfony\AI\AiBundle\DependencyInjection\ProfilerDependenciesPass;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class ProfilerDependenciesPassTest extends TestCase
{
    public function testDescribesThePlatformsToolsAndStoresOfEachAgent()
    {
        $container = $this->createContainer();

        (new ProfilerDependenciesPass())->process($container);

        $tools = ['search' => null, 'conference' => 'ai.agent.decorated', 'clock' => null];
        $this->assertEquals([
            'agents' => [
                'ai.agent.main' => [
                    'platforms' => ['ai.platform.openai'],
                    'tools' => $tools,
                    'stores' => ['ai.store.main'],
                ],
                'ai.agent.decorated' => [
                    'platforms' => ['ai.platform.openai'],
                    'tools' => [],
                    'stores' => [],
                ],
            ],
            'toolboxes' => ['ai.toolbox.main' => $tools],
            'unassigned_tools' => [],
        ], $container->getDefinition('ai.data_collector')->getArgument(6));
    }

    public function testListsTheToolsOfNoToolbox()
    {
        $container = $this->createContainer();
        $container->getDefinition('ai.toolbox.main')->replaceArgument(2, [new Reference('App\ClockTool')]);
        $container->register('App\WeatherTool', \stdClass::class)->addTag('ai.tool', ['name' => 'weather']);

        (new ProfilerDependenciesPass())->process($container);

        $dependencies = $container->getDefinition('ai.data_collector')->getArgument(6);
        $this->assertSame(['weather'], $dependencies['unassigned_tools']);
        $this->assertSame(['search', 'conference', 'clock'], array_keys($dependencies['toolboxes']['ai.toolbox.main']));
    }

    public function testDoesNothingWithoutTheDataCollector()
    {
        $container = $this->createContainer();
        $container->removeDefinition('ai.data_collector');

        (new ProfilerDependenciesPass())->process($container);

        $this->assertFalse($container->hasDefinition('ai.data_collector'));
    }

    private function createContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register('ai.data_collector', \stdClass::class)->setArguments([[], [], [], [], [], []]);

        $container->register('ai.platform.openai', \stdClass::class)
            ->addTag('ai.traceable_platform', ['name' => 'ai.platform.openai']);
        $container->register('ai.platform.embeddings', \stdClass::class)
            ->addTag('ai.traceable_platform', ['name' => 'ai.platform.embeddings']);
        $container->register('ai.store.main', \stdClass::class)
            ->addTag('ai.traceable_store', ['name' => 'ai.store.main']);
        $container->register('ai.store.other', \stdClass::class)
            ->addTag('ai.traceable_store', ['name' => 'ai.store.other']);

        // Shared infrastructure is not followed, even when it reaches a component
        $container->register('event_dispatcher', \stdClass::class)->setArguments([new Reference('ai.store.other')]);
        $container->register('logger', \stdClass::class)->setArguments([new Reference('ai.store.other')]);

        // The store of a tool belongs to the agent, the platform of a tool does not, nor do the services of the services of a tool
        $container->register('App\SearchTool', \stdClass::class)
            ->addTag('ai.tool', ['name' => 'similarity_search'])
            ->setArguments([new Reference('ai.store.main'), new Reference('ai.platform.embeddings'), new Reference('App\Database')]);
        $container->register('App\Database', \stdClass::class)->setArguments([new Reference('ai.store.other')]);
        $container->register('App\ClockTool', \stdClass::class)->addTag('ai.tool', ['name' => 'clock']);
        $container->register('ai.toolbox.main.subagent.conference', \stdClass::class)
            ->setArguments([new Reference('ai.agent.decorated')]);

        $container->register('ai.toolbox.main.memory_factory', \stdClass::class)
            ->addMethodCall('addTool', [new Reference('App\SearchTool'), 'search', 'Searches the schedule.'])
            ->addMethodCall('addTool', [new Reference('ai.toolbox.main.subagent.conference'), 'conference', 'Answers about the conference.']);
        $container->register('ai.toolbox.main', \stdClass::class)
            ->addTag('ai.traceable_toolbox', ['name' => 'ai.toolbox.main'])
            ->setArguments([
                [new Reference('App\SearchTool'), new Reference('ai.toolbox.main.subagent.conference')],
                new Reference('ai.toolbox.main.memory_factory'),
                new TaggedIteratorArgument('ai.tool'),
                new Reference('logger'),
            ]);
        $container->setAlias('ai.toolbox.alias', 'ai.toolbox.main');

        $container->register('ai.agent.main', \stdClass::class)
            ->addTag('ai.traceable_agent', ['name' => 'ai.agent.main'])
            ->setArguments([new Reference('ai.platform.openai'), new Reference('ai.toolbox.alias'), new Reference('event_dispatcher')]);

        // A decorated agent is known by the id of the service it decorates
        $container->setAlias('ai.agent.decorated', 'ai.traceable_agent.decorated');
        $container->register('ai.traceable_agent.decorated', \stdClass::class)
            ->addTag('ai.traceable_agent', ['name' => 'ai.agent.decorated'])
            ->setArguments([new Reference('ai.traceable_agent.decorated.inner'), new Reference('debug.stopwatch')]);
        $container->register('ai.traceable_agent.decorated.inner', \stdClass::class)
            ->setArguments([new Reference('ai.platform.openai')]);
        $container->register('debug.stopwatch', \stdClass::class)->setArguments([new Reference('ai.store.other')]);

        return $container;
    }
}
