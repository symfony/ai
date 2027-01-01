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
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Tests\Fixtures\Tool\ToolSources;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;
use Symfony\AI\Agent\Toolbox\Event\ToolArgumentsResolved;
use Symfony\AI\Agent\Toolbox\EventListener\ValidateToolCallArgumentsListener;
use Symfony\AI\Agent\Toolbox\Exception\ToolConfigurationException;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Agent\Toolbox\ToolFactory\ReflectionToolFactory;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\SomeStructure;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class SourceCollectionInjectionTest extends TestCase
{
    public function testResolverSuppliesAFreshCollectionPerCallAndHidesItFromSchema()
    {
        $toolbox = new Toolbox([new ToolSources()]);

        $this->assertSame([
            'type' => 'object',
            'properties' => [
                'query' => [
                    'type' => 'string',
                    'description' => 'Search query',
                ],
            ],
            'required' => ['query'],
            'additionalProperties' => false,
        ], $toolbox->getTools()[0]->getParameters());

        $first = $toolbox->execute(new ToolCall('first', 'tool_sources', ['query' => 'a', 'sources' => 'spoofed']));
        $second = $toolbox->execute(new ToolCall('second', 'tool_sources', ['query' => 'b']));

        $this->assertNotSame($first->getSources(), $second->getSources());
        $this->assertCount(1, $first->getSources());
        $this->assertCount(1, $second->getSources());
    }

    public function testNullableSourceCollectionIsInjectedAndHiddenFromSchema()
    {
        $tool = new #[AsTool('optional_sources', 'Records a source into an optional collection')] class {
            public function __invoke(string $query, ?SourceCollection $sources = null): string
            {
                $sources?->add(new Source($query, 'https://example.com/'.$query, 'body'));

                return $query;
            }
        };
        $toolbox = new Toolbox([$tool]);

        $this->assertSame([
            'type' => 'object',
            'properties' => ['query' => ['type' => 'string']],
            'required' => ['query'],
            'additionalProperties' => false,
        ], $toolbox->getTools()[0]->getParameters());

        $result = $toolbox->execute(new ToolCall('call_1', 'optional_sources', ['query' => 'cats', 'sources' => null]));

        $this->assertSame('cats', $result->getResult());
        $this->assertCount(1, $result->getSources());
        $this->assertSame('cats', $result->getSources()->all()[0]->getName());
    }

    public function testMemoryFactoryHidesTheSourceCollection()
    {
        $tool = new ToolSources();
        $factory = (new MemoryToolFactory())->addTool($tool, 'tool_sources', 'Tool that records some sources');
        $toolbox = new Toolbox([$tool], $factory);

        $this->assertSame(['query'], array_keys($toolbox->getTools()[0]->getParameters()['properties']));
        $this->assertCount(1, $toolbox->execute(new ToolCall('call_1', 'tool_sources', ['query' => 'a']))->getSources());
    }

    public function testToolWithOnlyInjectedParametersHasNoModelParameters()
    {
        $tool = new #[AsTool('only_injected', 'Only injected parameters')] class {
            public function __invoke(ToolCall $call, SourceCollection $refs): string
            {
                $refs->add(new Source($call->getId(), 'ref', 'content'));

                return $call->getId();
            }
        };
        $toolbox = new Toolbox([$tool]);

        $this->assertNull($toolbox->getTools()[0]->getParameters());

        $result = $toolbox->execute(new ToolCall('call_42', 'only_injected'));

        $this->assertSame('call_42', $result->getResult());
        $this->assertCount(1, $result->getSources());
        $this->assertSame('call_42', $result->getSources()->all()[0]->getName());
    }

    public function testMappedArgumentsCanReceiveSourceCollectionAndToolCall()
    {
        $tool = new #[AsTool('mapped_sources', 'Mapped DTO with sources and tool call')] class {
            public function __invoke(#[MapToolArguments] SomeStructure $recipe, ToolCall $call, SourceCollection $refs): string
            {
                $refs->add(new Source($recipe->some ?? '', 'call:'.$call->getId(), 'content'));

                return $recipe->some.':'.$call->getId();
            }
        };
        $toolbox = new Toolbox([$tool]);
        $schema = $toolbox->getTools()[0]->getParameters();

        $this->assertSame(['some'], array_keys($schema['properties']));

        $result = $toolbox->execute(new ToolCall('id_1', 'mapped_sources', ['some' => 'flour']));

        $this->assertSame('flour:id_1', $result->getResult());
        $this->assertCount(1, $result->getSources());
        $this->assertSame('call:id_1', $result->getSources()->all()[0]->getReference());
    }

    public function testToolWithoutSourceCollectionHasNullSources()
    {
        $tool = new #[AsTool('plain', 'Does not collect sources')] class {
            public function __invoke(string $query): string
            {
                return $query;
            }
        };
        $toolbox = new Toolbox([$tool]);

        $result = $toolbox->execute(new ToolCall('call_1', 'plain', ['query' => 'hello']));

        $this->assertSame('hello', $result->getResult());
        $this->assertNull($result->getSources());
    }

    public function testMultipleSourceCollectionParametersAreRejected()
    {
        $tool = new #[AsTool('two_collections', 'Declares two source collections')] class {
            public function __invoke(SourceCollection $first, SourceCollection $second): string
            {
                return 'done';
            }
        };
        $toolbox = new Toolbox([$tool]);

        try {
            $toolbox->execute(new ToolCall('call_1', 'two_collections'));
            $this->fail('Expected the second source collection to be rejected.');
        } catch (ToolExecutionException $e) {
            $this->assertInstanceOf(ToolConfigurationException::class, $e->getPrevious());
            $this->assertStringContainsString('The parameters "$first" and "$second" of ', $e->getPrevious()->getMessage());
        }
    }

    public function testValidateToolCallArgumentsListenerAllowsInjectedSourceCollection()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolArgumentsResolved::class, new ValidateToolCallArgumentsListener());

        $toolbox = new Toolbox([new ToolSources()], new ReflectionToolFactory(), new ToolCallArgumentResolver(), new NullLogger(), $dispatcher);
        $result = $toolbox->execute(new ToolCall('call_1', 'tool_sources', ['query' => 'valid']));

        $this->assertCount(1, $result->getSources());
    }

    public function testRequiredSourceCollectionBeforeOptionalParametersWorksAndStaysOutOfSchema()
    {
        $tool = new #[AsTool('search', 'Searches with an optional limit')] class {
            public function __invoke(string $query, SourceCollection $sources, int $limit = 5): string
            {
                $sources->add(new Source($query, 'https://example.com/'.$query, (string) $limit));

                return $query.':'.$limit;
            }
        };
        $toolbox = new Toolbox([$tool]);

        $this->assertSame([
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string'],
                'limit' => ['type' => 'integer'],
            ],
            'required' => ['query'],
            'additionalProperties' => false,
        ], $toolbox->getTools()[0]->getParameters());

        $defaultLimit = $toolbox->execute(new ToolCall('call_1', 'search', ['query' => 'cats']));
        $this->assertSame('cats:5', $defaultLimit->getResult());
        $this->assertSame('5', $defaultLimit->getSources()?->all()[0]->getContent());

        $customLimit = $toolbox->execute(new ToolCall('call_2', 'search', ['query' => 'dogs', 'limit' => 2]));
        $this->assertSame('dogs:2', $customLimit->getResult());
        $this->assertSame('2', $customLimit->getSources()?->all()[0]->getContent());
    }
}
