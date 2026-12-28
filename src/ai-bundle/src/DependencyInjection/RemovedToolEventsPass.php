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

use Symfony\AI\Agent\Toolbox\Event\ToolArgumentsResolved;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRoundExecuted;
use Symfony\AI\Agent\Toolbox\Event\ToolExecutionFailed;
use Symfony\AI\Agent\Toolbox\Event\ToolExecutionSucceeded;
use Symfony\AI\Agent\Toolbox\Event\ToolResultConverted;
use Symfony\AI\AiBundle\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Rejects listeners of tool events that don't exist, since the event dispatcher would silently never call them.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class RemovedToolEventsPass implements CompilerPassInterface
{
    private const REPLACEMENTS = [
        'Symfony\AI\Agent\Toolbox\Event\ToolCallArgumentsResolved' => ToolArgumentsResolved::class,
        'Symfony\AI\Agent\Toolbox\Event\ToolCallFailed' => ToolExecutionFailed::class,
        'Symfony\AI\Agent\Toolbox\Event\ToolCallSucceeded' => ToolExecutionSucceeded::class,
        'Symfony\AI\Agent\Toolbox\Event\ToolCallsExecuted' => ToolCallRoundExecuted::class,
        'Symfony\AI\Agent\Toolbox\Event\ToolCallsRequested' => ToolCallRequested::class,
        'Symfony\AI\Agent\Toolbox\Event\ToolResultsConverted' => ToolResultConverted::class,
    ];

    public function process(ContainerBuilder $container): void
    {
        foreach ($container->findTaggedServiceIds('kernel.event_listener', true) as $id => $tags) {
            foreach ($tags as $tag) {
                $eventNames = isset($tag['event']) ? [$tag['event']] : $this->getEventNamesFromTypeDeclaration($container, $id, $tag['method'] ?? '__invoke');
                $this->validate($id, $eventNames);
            }
        }

        foreach ($container->findTaggedServiceIds('kernel.event_subscriber', true) as $id => $tags) {
            $class = $this->getReflectionClass($container, $id);
            if (null === $class || !$class->isSubclassOf(EventSubscriberInterface::class)) {
                continue;
            }

            $this->validate($id, array_keys($class->getMethod('getSubscribedEvents')->invoke(null)));
        }
    }

    /**
     * @param list<string> $eventNames
     */
    private function validate(string $id, array $eventNames): void
    {
        foreach ($eventNames as $eventName) {
            $eventName = ltrim($eventName, '\\');
            if (isset(self::REPLACEMENTS[$eventName])) {
                throw new InvalidArgumentException(\sprintf('The service "%s" listens to the event "%s", which does not exist anymore. Listen to "%s" instead.', $id, $eventName, self::REPLACEMENTS[$eventName]));
            }
        }
    }

    /**
     * @return list<string>
     */
    private function getEventNamesFromTypeDeclaration(ContainerBuilder $container, string $id, string $method): array
    {
        $class = $this->getReflectionClass($container, $id);
        if (null === $class || !$class->hasMethod($method)) {
            return [];
        }

        $type = ($class->getMethod($method)->getParameters()[0] ?? null)?->getType();
        $types = $type instanceof \ReflectionUnionType ? $type->getTypes() : [$type];

        $eventNames = [];
        foreach ($types as $type) {
            if ($type instanceof \ReflectionNamedType) {
                $eventNames[] = $type->getName();
            }
        }

        return $eventNames;
    }

    /**
     * @return \ReflectionClass<object>|null
     */
    private function getReflectionClass(ContainerBuilder $container, string $id): ?\ReflectionClass
    {
        return $container->getReflectionClass($container->getDefinition($id)->getClass(), false);
    }
}
