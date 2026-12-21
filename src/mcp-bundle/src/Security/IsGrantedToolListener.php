<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\McpBundle\Security;

use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\Handler\ToolHandlerInterface;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Container\ContainerInterface;
use Symfony\AI\McpBundle\Exception\LogicException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerAttributeEvent;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Adds the #[IsGranted] attributes of the tools that a request calls to the attributes of the MCP controller.
 *
 * Symfony checks them before the MCP server runs, as for any controller. A denial then reaches the firewall
 * instead of becoming a JSON-RPC error, so that clients get a 401 or a 403 challenge.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 *
 * @internal
 */
final class IsGrantedToolListener implements EventSubscriberInterface
{
    /**
     * @param array<string, array<string, array{class-string, string}>> $tools        the handler of each tool that has #[IsGranted] attributes, by tool name, by controller
     * @param array<string, int|null>                                   $maxBodyBytes the "max_body_bytes" option of the server, by controller
     * @param ServiceProviderInterface<RegistryInterface>               $registries   the registry of the server, by controller
     * @param ServiceProviderInterface<ContainerInterface>              $containers   the container that resolves the handler ids of the server, by controller
     */
    public function __construct(
        private readonly array $tools,
        private readonly array $maxBodyBytes,
        private readonly ServiceProviderInterface $registries,
        private readonly ServiceProviderInterface $containers,
    ) {
    }

    public function onKernelController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $controller = $request->attributes->get('_controller');

        if (!\is_string($controller) || !$this->registries->has($controller) || !$request->isMethod('POST')) {
            return;
        }

        $body = $request->getContent();

        // The transport answers a larger body with a 413 before any tool runs
        if (\strlen($body) > ($this->maxBodyBytes[$controller] ?? StreamableHttpTransport::DEFAULT_MAX_BODY_BYTES)) {
            return;
        }

        $attributes = [];
        foreach ($this->getCalledTools($body) as $name) {
            foreach ($this->getHandlerReflectors($controller, $name) as $reflector) {
                foreach ($reflector->getAttributes(IsGranted::class) as $attribute) {
                    $attributes[] = $attribute->newInstance();
                }
            }
        }

        if ([] === $attributes) {
            return;
        }

        if (class_exists(ControllerAttributeEvent::class)) {
            $event->setController($event->getController(), [...$event->getAttributes('*'), ...$attributes]);

            return;
        }

        $grouped = $event->getAttributes();
        $grouped[IsGranted::class] = [...$grouped[IsGranted::class] ?? [], ...$attributes];
        // @phpstan-ignore argument.type (Symfony < 8.1 groups the attributes by class)
        $event->setController($event->getController(), $grouped);
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => 'onKernelController'];
    }

    /**
     * A listed tool is reflected from its class, as the registry only holds the service id of an MCP App tool.
     * Other handlers are resolved in the order of the SDK's ReferenceHandler.
     *
     * @return list<\ReflectionClass<object>|\ReflectionFunctionAbstract>
     */
    private function getHandlerReflectors(string $controller, string $name): array
    {
        if (isset($this->tools[$controller][$name])) {
            $handler = $this->tools[$controller][$name];
        } else {
            $registry = $this->registries->get($controller);

            if (!$registry->hasTool($name)) {
                return [];
            }

            $handler = $registry->getTool($name)->handler;
        }

        if (\is_string($handler) && !(class_exists($handler) && method_exists($handler, '__invoke')) && $this->containers->has($controller) && $this->containers->get($controller)->has($handler)) {
            $service = $this->containers->get($controller)->get($handler);
            $handler = $service instanceof \Closure ? $service : [$service, '__invoke'];
        }

        // The SDK's ExplicitElementLoader wraps a ToolHandlerInterface in a closure of the ReferenceHandler scope,
        // a wrapper that can't be unwrapped is left to the fail closed branch below
        if ($handler instanceof \Closure && ReferenceHandler::class === (new \ReflectionFunction($handler))->getClosureScopeClass()?->getName()) {
            $wrapped = (new \ReflectionFunction($handler))->getClosureUsedVariables()['handler'] ?? null;
            $handler = $wrapped instanceof ToolHandlerInterface ? [$wrapped, 'execute'] : null;
        }

        if ($handler instanceof \Closure) {
            $function = new \ReflectionFunction($handler);
            $class = $function->isAnonymous() ? null : $function->getClosureCalledClass();

            return null === $class ? [$function] : [$class, $function];
        }

        if (\is_array($handler) && method_exists($handler[0], $handler[1])) {
            return [new \ReflectionClass($handler[0]), new \ReflectionMethod($handler[0], $handler[1])];
        }

        if (\is_string($handler)) {
            if (class_exists($handler) && method_exists($handler, '__invoke')) {
                return [new \ReflectionClass($handler), new \ReflectionMethod($handler, '__invoke')];
            }

            if (\function_exists($handler)) {
                return [new \ReflectionFunction($handler)];
            }

            if (str_contains($handler, '::')) {
                [$class, $method] = explode('::', $handler, 2);

                if (method_exists($class, $method)) {
                    return [new \ReflectionClass($class), new \ReflectionMethod($class, $method)];
                }
            }
        }

        // Fail closed: a guarded tool must not run unchecked
        throw new LogicException(\sprintf('Cannot read the #[IsGranted] attributes of the handler of the "%s" MCP tool.', $name));
    }

    /**
     * @return iterable<string>
     */
    private function getCalledTools(string $body): iterable
    {
        // Same depth as the transport: a lower one would skip the check of deeply nested calls
        $messages = json_decode($body, true, 512);

        if (!\is_array($messages)) {
            return;
        }

        // a JSON-RPC batch is a list of messages
        foreach (array_is_list($messages) ? $messages : [$messages] as $message) {
            if (\is_array($message) && 'tools/call' === ($message['method'] ?? null) && \is_string($name = $message['params']['name'] ?? null)) {
                yield $name;
            }
        }
    }
}
