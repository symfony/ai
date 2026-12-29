<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Event\ToolArgumentsResolved;
use Symfony\AI\Agent\Toolbox\Exception\ToolConfigurationException;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\Tool\Subagent;
use Symfony\AI\Agent\Toolbox\ToolFactory\ReflectionToolFactory;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Toolbox extends AbstractToolbox
{
    /**
     * List of tool metadata objects.
     *
     * @var Tool[]
     */
    private array $toolsMetadata;

    /**
     * Maps tool name to the specific object instance that was registered for it.
     *
     * @var array<string, object>
     */
    private array $instanceMap = [];

    /**
     * @param iterable<object> $tools
     */
    public function __construct(
        private readonly iterable $tools,
        private readonly ToolFactoryInterface $toolFactory = new ReflectionToolFactory(),
        private readonly ToolCallArgumentResolverInterface $argumentResolver = new ToolCallArgumentResolver(),
        LoggerInterface $logger = new NullLogger(),
        ?EventDispatcherInterface $eventDispatcher = null,
    ) {
        parent::__construct($logger, $eventDispatcher);
    }

    public function getTools(): array
    {
        if (isset($this->toolsMetadata)) {
            return $this->toolsMetadata;
        }

        $toolsMetadata = [];
        $registered = [];
        foreach ($this->tools as $tool) {
            // The same instance listed twice (e.g. a service referenced twice in the bundle config) is not ambiguous.
            if (isset($registered[spl_object_id($tool)])) {
                continue;
            }
            $registered[spl_object_id($tool)] = true;

            foreach ($this->toolFactory->getTool($tool) as $metadata) {
                $name = $metadata->getName();
                if (isset($toolsMetadata[$name])) {
                    throw ToolConfigurationException::duplicateToolNameInToolbox($name, $toolsMetadata[$name], $metadata);
                }

                $this->instanceMap[$name] = $tool;
                $toolsMetadata[$name] = $metadata;
            }
        }

        return $this->toolsMetadata = array_values($toolsMetadata);
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolveArguments(object $tool, Tool $metadata, ToolCall $toolCall): array
    {
        $arguments = $this->argumentResolver->resolveArguments($metadata, $toolCall);

        $this->eventDispatcher?->dispatch(new ToolArgumentsResolved($toolCall, $tool, $metadata, $arguments));

        if ($tool instanceof Subagent && null !== $toolCall->getDelegation()) {
            $arguments['delegation'] = $toolCall->getDelegation();
        }

        return $arguments;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    protected function invoke(object $tool, Tool $metadata, array $arguments): mixed
    {
        if ($tool instanceof Subagent) {
            return $tool->run(...$arguments);
        }

        return $tool->{$metadata->getReference()->getMethod()}(...$arguments);
    }

    protected function prepareSources(object $tool): ?SourceCollection
    {
        if (!$tool instanceof HasSourcesInterface) {
            return null;
        }

        $tool->setSourceCollection($sourceCollection = new SourceCollection());

        return $sourceCollection;
    }

    protected function getExecutable(Tool $metadata): object
    {
        if (isset($this->instanceMap[$metadata->getName()])) {
            return $this->instanceMap[$metadata->getName()];
        }

        $className = $metadata->getReference()->getClass();
        foreach ($this->tools as $tool) {
            if ($tool instanceof $className) {
                return $tool;
            }
        }

        throw ToolNotFoundException::notFoundForReference($metadata->getReference());
    }
}
