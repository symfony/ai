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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Toolbox\Approval\ApprovalPolicyInterface;
use Symfony\AI\AiBundle\AiBundle;
use Symfony\AI\AiBundle\Tests\Fixture\Tool\ToolWithEffects;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\EventDispatcher\DependencyInjection\RegisterListenersPass;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Serializer\Serializer;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolApprovalTest extends TestCase
{
    /**
     * @param list<string> $suspended
     */
    #[DataProvider('provideApprovals')]
    public function testSuspendsTheCallsThatNeedApproval(mixed $requireApproval, array $suspended)
    {
        $this->assertSame($suspended, $this->suspendedCalls([ToolWithEffects::class], $requireApproval, ['read', 'append', 'delete', 'count']));
    }

    /**
     * @return iterable<string, array{mixed, list<string>}>
     */
    public static function provideApprovals(): iterable
    {
        yield 'false' => [false, []];
        yield 'true' => [true, ['append', 'delete']];
        yield 'list of names' => [['read'], ['read']];
        yield 'exception' => [['except' => ['append']], ['delete']];
        yield 'effects' => [['effects' => ['destructive']], ['append', 'delete']];
        yield 'effects and exception' => [['effects' => ['destructive'], 'except' => ['append']], ['delete']];
        yield 'single effect' => [['effects' => 'destructive'], ['append', 'delete']];
        yield 'effects and names' => [['effects' => ['destructive'], 'tools' => ['read']], ['read', 'append', 'delete']];
        yield 'service' => [['service' => 'approval_policy'], ['append']];
        yield 'disabled' => [['enabled' => false, 'effects' => ['destructive']], []];
    }

    /**
     * @param list<string> $suspended
     */
    #[DataProvider('provideOverrides')]
    public function testLastConfigurationReplacesTheOthers(mixed $requireApproval, mixed $override, array $suspended)
    {
        $this->assertSame($suspended, $this->suspendedCalls([ToolWithEffects::class], $requireApproval, ['read', 'append', 'delete'], [['require_approval' => $override]]));
    }

    /**
     * @return iterable<string, array{mixed, mixed, list<string>}>
     */
    public static function provideOverrides(): iterable
    {
        yield 'names by true' => [['delete'], true, ['append', 'delete']];
        yield 'effects by true' => [['effects' => ['destructive']], true, ['append', 'delete']];
        yield 'exception by true' => [['except' => ['append']], true, ['append', 'delete']];
        yield 'service by true' => [['service' => 'approval_policy'], true, ['append', 'delete']];
        yield 'names by names' => [['read'], ['delete'], ['delete']];
        yield 'service by names' => [['service' => 'approval_policy'], ['read'], ['read']];
        yield 'names by service' => [['read'], ['service' => 'approval_policy'], ['append']];
        yield 'true by false' => [true, false, []];
    }

    public function testConfigurationWithoutApprovalKeepsTheApproval()
    {
        $this->assertSame(['read'], $this->suspendedCalls([ToolWithEffects::class], ['read'], ['read', 'append'], [['max_tool_calls' => 5]]));
    }

    /**
     * @param array<string, mixed> $tool
     */
    #[DataProvider('provideNamedTools')]
    public function testToolsWithTheirOwnNameKeepTheirEffects(array $tool, bool $needsApproval)
    {
        $tool += ['service' => ToolWithEffects::class, 'name' => 'custom', 'description' => 'Custom'];

        $this->assertSame($needsApproval ? ['custom'] : [], $this->suspendedCalls([$tool], true, ['custom']));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function provideNamedTools(): iterable
    {
        yield 'attribute on the class' => [['method' => 'read'], false];
        yield 'attribute on the method' => [['method' => 'count'], false];
        yield 'attribute without effects' => [['method' => 'append'], true];
        yield 'configured effects' => [['method' => 'append', 'effects' => ['read_only']], false];
        yield 'child definition' => [['service' => 'child_tool', 'method' => 'read'], false];
        yield 'no effects replace the attribute' => [['method' => 'read', 'effects' => []], true];
        yield 'configured effects replace the attribute' => [['method' => 'read', 'effects' => ['destructive']], true];
    }

    /**
     * @param array<string, mixed> $tool
     */
    #[DataProvider('provideNamedToolsSelectedByEffect')]
    public function testSelectionByEffectKeepsTheDeclarationOfNamedTools(array $tool, bool $needsApproval)
    {
        $tool += ['service' => ToolWithEffects::class, 'name' => 'custom', 'description' => 'Custom'];

        $this->assertSame($needsApproval ? ['custom'] : [], $this->suspendedCalls([$tool], ['effects' => ['destructive']], ['custom']));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function provideNamedToolsSelectedByEffect(): iterable
    {
        yield 'undeclared' => [['method' => 'append'], true];
        yield 'attribute with an empty list' => [['method' => 'touch'], false];
        yield 'configured empty list' => [['method' => 'append', 'effects' => []], false];
    }

    /**
     * @param list<string|array<string, mixed>> $tools
     * @param list<string>                      $calls
     * @param list<array<string, mixed>>        $overrides agent options of further configuration files
     *
     * @return list<string>
     */
    private function suspendedCalls(array $tools, mixed $requireApproval, array $calls, array $overrides = []): array
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.environment', 'prod');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setDefinition('event_dispatcher', new Definition(EventDispatcher::class));
        $container->addCompilerPass(new RegisterListenersPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->register('mock_platform', PlatformInterface::class)->setSynthetic(true);
        $container->register('approval_policy', ApprovalPolicyInterface::class)->setSynthetic(true);
        $container->register('serializer', Serializer::class);
        $container->register('logger', NullLogger::class);
        $container->register(ToolWithEffects::class);
        $container->setDefinition('child_tool', new ChildDefinition(ToolWithEffects::class));

        $bundle = new AiBundle();
        $bundle->getContainerExtension()->load([['agent' => ['assistant' => [
            'platform' => 'mock_platform',
            'model' => 'gpt-4',
            'tools' => $tools,
            'require_approval' => $requireApproval,
        ]]], ...\array_map(static fn (array $options): array => ['agent' => ['assistant' => $options]], $overrides)], $container);
        $bundle->build($container);
        $container->setAlias('test.agent', 'ai.agent.assistant')->setPublic(true);
        $container->compile();

        $requested = false;
        $container->set('mock_platform', MockPlatformFactory::createPlatform(static function () use (&$requested, $calls) {
            if ($requested) {
                return new TextResult('Done.');
            }
            $requested = true;

            return new ToolCallResult(\array_map(static fn (string $name): ToolCall => new ToolCall('id_'.$name, $name), $calls));
        }));
        $container->set('approval_policy', new class implements ApprovalPolicyInterface {
            public function needsApproval(ToolCall $toolCall, ?Tool $tool): bool
            {
                return 'append' === $toolCall->getName() && 'append' === $tool?->getName();
            }
        });

        $agent = $container->get('test.agent');
        $this->assertInstanceOf(AgentInterface::class, $agent);

        $execution = $agent->call(new MessageBag(Message::ofUser('Hi')));
        $execution->getResult();

        return \array_map(static fn (ToolCall $toolCall): string => $toolCall->getName(), $execution->getPendingToolCalls());
    }
}
