<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform;

use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @phpstan-import-type Caller from CallerStack
 *
 * @phpstan-type PlatformCallData array{
 *     model: string,
 *     input: array<mixed>|string|object,
 *     options: array<string, mixed>,
 *     result: DeferredResult|null,
 *     callers: list<Caller>,
 *     exception?: \Throwable,
 * }
 */
final class TraceablePlatform implements PlatformInterface, ResetInterface
{
    /**
     * @var PlatformCallData[]
     */
    private array $calls = [];
    /**
     * @var \WeakMap<ResultInterface, string>
     */
    private \WeakMap $resultCache;

    /**
     * @param CallerStack|null $callerStack attributes the calls to the agent and tool calls in progress, internal to the profiler
     */
    public function __construct(
        private readonly PlatformInterface $platform,
        private readonly ?Stopwatch $stopwatch = null,
        private readonly ?CallerStack $callerStack = null,
    ) {
        $this->resultCache = new \WeakMap();
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $modelName = $model instanceof Model ? $model->getName() : $model;
        $stopEvent = $this->startEvent($modelName);

        try {
            $deferredResult = $this->platform->invoke($model, $input, $options);
        } catch (\Throwable $exception) {
            $stopEvent();
            $this->calls[] = $this->describeCall($modelName, $input, $options, null) + ['exception' => $exception];

            throw $exception;
        }

        // Keep writing to the cache the stream started with, as reset() may swap it mid-stream
        $resultCache = $this->resultCache;

        // The request is only resolved on conversion, so the event spans until the result is available,
        // or until a stream is consumed, which keeps its own listeners
        $deferredResult->onConvert(static function (ResultInterface $result) use ($stopEvent, $resultCache): ResultInterface {
            if ($result instanceof StreamResult) {
                $result->addListener(new TraceableStreamListener($resultCache, $stopEvent));
            } else {
                $stopEvent();
            }

            return $result;
        });
        $deferredResult->onError(static function () use ($stopEvent): void {
            $stopEvent();
        });

        $this->calls[] = $this->describeCall($modelName, $input, $options, $deferredResult);

        return $deferredResult;
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->platform->getModelCatalog();
    }

    /**
     * @return PlatformCallData[]
     */
    public function getCalls(): array
    {
        return $this->calls;
    }

    /**
     * @return \WeakMap<ResultInterface, string>
     */
    public function getResultCache(): \WeakMap
    {
        return $this->resultCache;
    }

    public function reset(): void
    {
        $this->calls = [];
        $this->resultCache = new \WeakMap();
    }

    /**
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $options
     *
     * @return PlatformCallData
     */
    private function describeCall(string $modelName, array|string|object $input, array $options, ?DeferredResult $result): array
    {
        if ($input instanceof File) {
            $input = $input::class.': '.$input->getFormat();
        }

        if (\is_object($input)) {
            try {
                $input = clone $input;
            } catch (\Throwable) { // @phpstan-ignore catch.neverThrown (enums and generators cannot be cloned, and __clone() can throw)
                $input = get_debug_type($input);
            }
        }

        return [
            'model' => $modelName,
            'input' => $input,
            'options' => $options,
            'result' => $result,
            'callers' => $this->callerStack?->getCallers() ?? [],
        ];
    }

    /**
     * Starts a stopwatch event for the invocation and returns an idempotent closure stopping it.
     *
     * @return \Closure(): void
     */
    private function startEvent(string $modelName): \Closure
    {
        if (null === $this->stopwatch) {
            return static function (): void {};
        }

        $event = $this->stopwatch->start(\sprintf('ai.platform.invoke "%s"', $modelName), 'ai');
        $stopped = false;

        return static function () use ($event, &$stopped): void {
            // The profiler may have already closed the event when the result is consumed late
            if ($stopped || !$event->isStarted()) {
                return;
            }

            $stopped = true;
            $event->stop();
        };
    }
}
