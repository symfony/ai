<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle\Tests\Security;

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Event\ToolArgumentsResolved;
use Symfony\AI\AiBundle\Exception\RuntimeException;
use Symfony\AI\AiBundle\Security\EventListener\IsGrantedToolAttributeListener;
use Symfony\AI\AiBundle\Tests\Fixture\Tool\LazyToolProxy;
use Symfony\AI\AiBundle\Tests\Fixture\Tool\LazyToolWithIsGrantedOnClass;
use Symfony\AI\AiBundle\Tests\Fixture\Tool\LazyToolWithIsGrantedOnMethod;
use Symfony\AI\AiBundle\Tests\Fixture\Tool\ToolWithIsGrantedOnClass;
use Symfony\AI\AiBundle\Tests\Fixture\Tool\ToolWithIsGrantedOnMethod;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\VarExporter\LazyObjectInterface;

class IsGrantedToolAttributeListenerTest extends TestCase
{
    private EventDispatcherInterface $dispatcher;
    private AuthorizationCheckerInterface&MockObject $authChecker;

    #[TestWith([new ToolWithIsGrantedOnMethod(), new Tool(new ExecutionReference(ToolWithIsGrantedOnMethod::class, 'simple'), 'simple', '')])]
    #[TestWith([new ToolWithIsGrantedOnMethod(), new Tool(new ExecutionReference(ToolWithIsGrantedOnMethod::class, 'expressionAsSubject'), 'expressionAsSubject', '')])]
    #[TestWith([new ToolWithIsGrantedOnClass(), new Tool(new ExecutionReference(ToolWithIsGrantedOnClass::class, '__invoke'), 'ToolWithIsGrantedOnClass', '')])]
    public function testItWillThrowWhenNotGranted(object $tool, Tool $metadata)
    {
        $this->authChecker->expects($this->once())->method('isGranted')->willReturn(false);

        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage(\sprintf('No access to %s tool.', $metadata->getName()));
        $this->dispatcher->dispatch(new ToolArgumentsResolved(new ToolCall('call_123', 'tool'), $tool, $metadata, []));
    }

    #[DataProvider('provideLazyTools')]
    public function testItWillThrowWhenNotGrantedOnLazyTool(object $tool, string $message)
    {
        $this->authChecker->expects($this->once())->method('isGranted')->with('ROLE_ADMIN')->willReturn(false);

        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage($message);
        $this->dispatcher->dispatch(new ToolArgumentsResolved(new ToolCall('call_123', 'tool'), $tool, new Tool(new ExecutionReference($tool::class, '__invoke'), 'lazy_tool', ''), []));
    }

    /**
     * @return iterable<string, array{object, string}>
     */
    public static function provideLazyTools(): iterable
    {
        yield 'ghost, class guard' => [new class extends LazyToolWithIsGrantedOnClass implements LazyObjectInterface {
            public function isLazyObjectInitialized(bool $partial = false): bool
            {
                return true;
            }

            public function initializeLazyObject(): static
            {
                return $this;
            }

            public function resetLazyObject(): bool
            {
                return false;
            }
        }, 'No access to LazyToolWithIsGrantedOnClass tool.'];

        yield 'ghost, method guard' => [new class extends LazyToolWithIsGrantedOnMethod implements LazyObjectInterface {
            public function isLazyObjectInitialized(bool $partial = false): bool
            {
                return true;
            }

            public function initializeLazyObject(): static
            {
                return $this;
            }

            public function resetLazyObject(): bool
            {
                return false;
            }
        }, 'No access to LazyToolWithIsGrantedOnMethod tool.'];

        yield 'interface proxy, class guard' => [new LazyToolProxy(new LazyToolWithIsGrantedOnClass()), 'No access to LazyToolWithIsGrantedOnClass tool.'];
        yield 'interface proxy, method guard' => [new LazyToolProxy(new LazyToolWithIsGrantedOnMethod()), 'No access to LazyToolWithIsGrantedOnMethod tool.'];
    }

    #[TestWith([new ToolWithIsGrantedOnMethod(), new Tool(new ExecutionReference(ToolWithIsGrantedOnMethod::class, 'simple'), '', '')], 'method')]
    public function testItWillNotThrowWhenGranted(object $tool, Tool $metadata)
    {
        $this->authChecker->expects($this->once())->method('isGranted')->with('ROLE_USER')->willReturn(true);
        $this->dispatcher->dispatch(new ToolArgumentsResolved(new ToolCall('call_123', 'tool'), $tool, $metadata, []));
    }

    #[TestWith([new ToolWithIsGrantedOnMethod(), new Tool(new ExecutionReference(ToolWithIsGrantedOnMethod::class, 'argumentAsSubject'), '', '')], 'method')]
    #[TestWith([new ToolWithIsGrantedOnClass(), new Tool(new ExecutionReference(ToolWithIsGrantedOnClass::class, '__invoke'), '', '')], 'class')]
    public function testItWillProvideArgumentAsSubject(object $tool, Tool $metadata)
    {
        $this->authChecker->expects($this->once())->method('isGranted')->with('test:permission', 44)->willReturn(true);
        $this->dispatcher->dispatch(new ToolArgumentsResolved(new ToolCall('call_123', 'tool'), $tool, $metadata, ['itemId' => 44]));
    }

    #[TestWith([new ToolWithIsGrantedOnMethod(), new Tool(new ExecutionReference(ToolWithIsGrantedOnMethod::class, 'expressionAsSubject'), '', '')], 'method')]
    public function testItWillEvaluateSubjectExpression(object $tool, Tool $metadata)
    {
        $this->authChecker->expects($this->once())->method('isGranted')->with('test:permission', 44)->willReturn(true);
        $this->dispatcher->dispatch(new ToolArgumentsResolved(new ToolCall('call_123', 'tool'), $tool, $metadata, ['itemId' => 44]));
    }

    #[TestWith([new ToolWithIsGrantedOnMethod(), new Tool(new ExecutionReference(ToolWithIsGrantedOnMethod::class, 'simple'), 'simple', '')])]
    #[TestWith([new ToolWithIsGrantedOnClass(), new Tool(new ExecutionReference(ToolWithIsGrantedOnClass::class, '__invoke'), 'ToolWithIsGrantedOnClass', '')])]
    public function testItWillThrowWithoutAuthorizationChecker(object $tool, Tool $metadata)
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolArgumentsResolved::class, new IsGrantedToolAttributeListener(null));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Using #[IsGrantedTool] attribute requires the SecurityBundle.');
        $dispatcher->dispatch(new ToolArgumentsResolved(new ToolCall('call_123', 'tool'), $tool, $metadata, []));
    }

    #[Before]
    protected function setupTool(): void
    {
        $this->dispatcher = new EventDispatcher();
        $this->authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $this->dispatcher->addListener(ToolArgumentsResolved::class, new IsGrantedToolAttributeListener($this->authChecker));
    }
}
