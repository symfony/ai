<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Toolbox;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Tests\Fixtures\Tool\Customer;
use Symfony\AI\Agent\Toolbox\Argument\ToolArgumentResolverInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;
use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\AI\Agent\Toolbox\MapToolArgumentsSchemaFactory;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Agent\Toolbox\ToolFactory\ReflectionToolFactory;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\SomeStructure;

final class CustomArgumentResolverTest extends TestCase
{
    public function testInjectedParameterAndItsDefinitionsAreHiddenFromTheModel()
    {
        $tool = new #[AsTool('orders', 'Lists orders')] class {
            public function __invoke(Customer $customer, int $limit = 10): string
            {
                return $customer->name.':'.$limit;
            }
        };
        $toolbox = $this->createToolbox($tool, $this->createResolver(false, [new Customer('Jane')]));

        $this->assertSame([
            'type' => 'object',
            'properties' => ['limit' => ['type' => 'integer']],
            'additionalProperties' => false,
        ], $toolbox->getTools()[0]->getParameters());

        $result = $toolbox->execute(new ToolCall('call_1', 'orders', ['customer' => ['name' => 'spoofed'], 'limit' => 5]));

        $this->assertSame('Jane:5', $result->getResult());
    }

    public function testDefinitionsOfVisibleParametersAreKept()
    {
        $tool = new #[AsTool('refer', 'Refers a customer')] class {
            public function __invoke(Customer $customer, Customer $friend): string
            {
                return $customer->name.':'.$friend->name;
            }
        };
        $toolbox = $this->createToolbox($tool, $this->createResolver(false, [new Customer('Jane')], 'customer'));
        $schema = $toolbox->getTools()[0]->getParameters();

        $this->assertSame(['friend'], array_keys($schema['properties']));
        $this->assertCount(1, $schema['$defs']);

        $result = $toolbox->execute(new ToolCall('call_1', 'refer', ['friend' => ['name' => 'Joe']]));

        $this->assertSame('Jane:Joe', $result->getResult());
    }

    public function testParameterProvidedByTheModelStaysInTheSchema()
    {
        $tool = new #[AsTool('orders', 'Lists orders')] class {
            public function __invoke(Customer $customer): string
            {
                return $customer->name;
            }
        };
        $toolbox = $this->createToolbox($tool, $this->createResolver(true, [new Customer('Jane')]));

        $this->assertSame(['customer'], array_keys($toolbox->getTools()[0]->getParameters()['properties']));
        $this->assertSame('Jane', $toolbox->execute(new ToolCall('call_1', 'orders', ['customer' => 'jane']))->getResult());
    }

    public function testInjectedParameterNextToMappedArguments()
    {
        $tool = new #[AsTool('orders', 'Lists orders')] class {
            public function __invoke(#[MapToolArguments] SomeStructure $filter, Customer $customer): string
            {
                return $customer->name.':'.$filter->some;
            }
        };
        $toolbox = $this->createToolbox($tool, $this->createResolver(false, [new Customer('Jane')]));

        $this->assertSame(['some'], array_keys($toolbox->getTools()[0]->getParameters()['properties']));
        $this->assertSame('Jane:open', $toolbox->execute(new ToolCall('call_1', 'orders', ['some' => 'open']))->getResult());
    }

    public function testDefaultIsUsedWhenTheResolverYieldsNothing()
    {
        $tool = new #[AsTool('orders', 'Lists orders')] class {
            public function __invoke(?Customer $customer = null): string
            {
                return $customer->name ?? 'anonymous';
            }
        };
        $toolbox = $this->createToolbox($tool, $this->createResolver(false, []));

        $this->assertSame('anonymous', $toolbox->execute(new ToolCall('call_1', 'orders'))->getResult());
    }

    public function testMandatoryParameterIsRejectedWhenTheResolverYieldsNothing()
    {
        $tool = new #[AsTool('orders', 'Lists orders')] class {
            public function __invoke(Customer $customer): string
            {
                return $customer->name;
            }
        };
        $toolbox = $this->createToolbox($tool, $this->createResolver(false, []));

        $this->expectException(InvalidToolCallArgumentsException::class);
        $this->expectExceptionMessage('Parameter "customer" is mandatory for tool "orders".');

        $toolbox->execute(new ToolCall('call_1', 'orders'));
    }

    private function createToolbox(object $tool, ToolArgumentResolverInterface $resolver): Toolbox
    {
        return new Toolbox(
            [$tool],
            new ReflectionToolFactory(new MapToolArgumentsSchemaFactory(new Factory(), [$resolver])),
            new ToolCallArgumentResolver(null, null, [$resolver]),
        );
    }

    /**
     * @param list<Customer> $values
     */
    private function createResolver(bool $providedByModel, array $values, ?string $name = null): ToolArgumentResolverInterface
    {
        return new class($providedByModel, $values, $name) implements ToolArgumentResolverInterface {
            /**
             * @param list<Customer> $values
             */
            public function __construct(
                private readonly bool $providedByModel,
                private readonly array $values,
                private readonly ?string $name,
            ) {
            }

            public function supports(\ReflectionParameter $parameter): bool
            {
                if (null !== $this->name && $this->name !== $parameter->getName()) {
                    return false;
                }

                $type = $parameter->getType();

                return $type instanceof \ReflectionNamedType && Customer::class === $type->getName();
            }

            public function isProvidedByModel(): bool
            {
                return $this->providedByModel;
            }

            public function resolve(\ReflectionParameter $parameter, ToolCall $toolCall): iterable
            {
                return $this->values;
            }
        };
    }
}
