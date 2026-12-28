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
use Symfony\AI\Agent\Toolbox\Event\ToolCallArgumentsResolved;
use Symfony\AI\Agent\Toolbox\Event\ToolCallFailed;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\Event\ToolCallsExecuted;
use Symfony\AI\Agent\Toolbox\Event\ToolCallSucceeded;
use Symfony\AI\Agent\Toolbox\Event\ToolExecutionStarting;
use Symfony\AI\AiBundle\DependencyInjection\RemovedToolEventsPass;
use Symfony\AI\AiBundle\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class RemovedToolEventsPassTest extends TestCase
{
    #[DataProvider('provideRemovedEvents')]
    public function testListenerOfARemovedEventFailsTheBuild(string $removed, string $replacement)
    {
        $container = new ContainerBuilder();
        $container->register('app.listener', \stdClass::class)
            ->addTag('kernel.event_listener', ['event' => 'Symfony\AI\Agent\Toolbox\Event\\'.$removed]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The service "app.listener" listens to the event "Symfony\AI\Agent\Toolbox\Event\%s", which does not exist anymore. Listen to "Symfony\AI\Agent\Toolbox\Event\%s" instead.', $removed, $replacement));

        (new RemovedToolEventsPass())->process($container);
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function provideRemovedEvents(): iterable
    {
        yield ['ToolCallArgumentsResolved', 'ToolArgumentsResolved'];
        yield ['ToolCallFailed', 'ToolExecutionFailed'];
        yield ['ToolCallSucceeded', 'ToolExecutionSucceeded'];
        yield ['ToolCallsExecuted', 'ToolCallRoundExecuted'];
        yield ['ToolCallsRequested', 'ToolCallRequested'];
        yield ['ToolResultsConverted', 'ToolResultConverted'];
    }

    /**
     * @param class-string         $class
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('provideRegistrations')]
    public function testEventNameIsReadLikeTheEventDispatcherDoes(string $class, string $tag, array $attributes, string $removed)
    {
        $container = new ContainerBuilder();
        $container->register('app.listener', $class)->addTag($tag, $attributes);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Symfony\AI\Agent\Toolbox\Event\\'.$removed.'", which does not exist anymore.');

        (new RemovedToolEventsPass())->process($container);
    }

    /**
     * @return iterable<string, array{class-string, string, array<string, mixed>, string}>
     */
    public static function provideRegistrations(): iterable
    {
        yield 'invokable' => [RemovedEventListener::class, 'kernel.event_listener', [], 'ToolCallArgumentsResolved'];
        yield 'method' => [RemovedEventListener::class, 'kernel.event_listener', ['method' => 'onFailure'], 'ToolCallFailed'];
        yield 'union type' => [RemovedEventListener::class, 'kernel.event_listener', ['method' => 'onAny'], 'ToolCallSucceeded'];
        yield 'subscriber' => [RemovedEventSubscriber::class, 'kernel.event_subscriber', [], 'ToolCallsExecuted'];
    }

    public function testOtherListenersAreLeftAlone()
    {
        $container = new ContainerBuilder();
        $container->register('app.current', CurrentEventListener::class)->addTag('kernel.event_listener');
        $container->register('app.named', CurrentEventListener::class)->addTag('kernel.event_listener', ['event' => 'kernel.request']);
        $container->register('app.missing', 'App\Missing')->addTag('kernel.event_listener');
        $container->register('app.missing_method', CurrentEventListener::class)->addTag('kernel.event_listener', ['method' => 'missing']);
        $container->register('app.untyped', CurrentEventListener::class)->addTag('kernel.event_listener', ['method' => 'untyped']);

        (new RemovedToolEventsPass())->process($container);

        $this->assertTrue($container->hasDefinition('app.current'));
    }
}

final class RemovedEventListener
{
    public function __invoke(ToolCallArgumentsResolved $event): void // @phpstan-ignore class.notFound
    {
    }

    public function onFailure(ToolCallFailed $event): void // @phpstan-ignore class.notFound
    {
    }

    public function onAny(ToolExecutionStarting|ToolCallSucceeded $event): void // @phpstan-ignore class.notFound
    {
    }
}

final class RemovedEventSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [ToolCallRequested::class => 'onRequested', ToolCallsExecuted::class => 'onExecuted']; // @phpstan-ignore class.notFound
    }
}

final class CurrentEventListener
{
    public function __invoke(ToolCallRequested $event): void
    {
    }

    public function untyped($event): void // @phpstan-ignore missingType.parameter
    {
    }
}
