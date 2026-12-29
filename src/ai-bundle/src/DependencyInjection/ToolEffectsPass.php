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

use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Applies the effects of the #[AsTool] attribute to tools that are configured with their own name and description.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolEffectsPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $id => $definition) {
            if (!str_starts_with($id, 'ai.toolbox.') || !str_ends_with($id, '.memory_factory')) {
                continue;
            }

            $calls = $definition->getMethodCalls();
            foreach ($calls as $i => [$method, $arguments]) {
                if ('addTool' !== $method || isset($arguments[5]) || !$arguments[0] instanceof Reference || !$container->has((string) $arguments[0])) {
                    continue;
                }

                $effects = $this->findEffects($container, (string) $arguments[0], $arguments[3]);
                if (null !== $effects) {
                    $calls[$i][1] = [...\array_slice($arguments, 0, 4), [], $effects];
                }
            }
            $definition->setMethodCalls($calls);
        }
    }

    /**
     * @return list<Effect>|null
     */
    private function findEffects(ContainerBuilder $container, string $id, string $method): ?array
    {
        $definition = $container->findDefinition($id);
        while (null === $definition->getClass() && $definition instanceof ChildDefinition) {
            $definition = $container->findDefinition($definition->getParent());
        }

        $class = $container->getReflectionClass($definition->getClass(), false);
        if (null === $class) {
            return null;
        }

        foreach ($class->getAttributes(AsTool::class) as $attribute) {
            $asTool = $attribute->newInstance();
            if ($asTool->method === $method) {
                return $asTool->effects;
            }
        }

        if (!$class->hasMethod($method)) {
            return null;
        }

        foreach ($class->getMethod($method)->getAttributes(AsTool::class) as $attribute) {
            return $attribute->newInstance()->effects;
        }

        return null;
    }
}
