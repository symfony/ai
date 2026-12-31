<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox\Argument;

use Symfony\AI\Agent\Toolbox\Exception\ToolConfigurationException;

/**
 * Finds the injected parameters of a tool method, for schema generation and argument resolution alike.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class ArgumentInjectors
{
    /**
     * @var list<ArgumentInjectorInterface>
     */
    private readonly array $injectors;

    public function __construct()
    {
        $this->injectors = [new ToolCallInjector(), new SourceCollectionInjector()];
    }

    /**
     * @return array<string, ArgumentInjectorInterface> Injectors indexed by the name of the parameter they supply
     *
     * @throws ToolConfigurationException When the method declares more than one parameter for the same injector
     */
    public function forMethod(\ReflectionMethod $method): array
    {
        $injectors = [];
        foreach ($method->getParameters() as $parameter) {
            foreach ($this->injectors as $injector) {
                if (!$injector->supports($parameter)) {
                    continue;
                }

                if (false !== $name = array_search($injector, $injectors, true)) {
                    throw ToolConfigurationException::duplicateInjectedParameter($method->getDeclaringClass()->getName(), $method->getName(), $name, $parameter->getName());
                }

                $injectors[$parameter->getName()] = $injector;
                break;
            }
        }

        return $injectors;
    }
}
