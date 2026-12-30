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

use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Event\ResultConvertedEvent;
use Symfony\AI\Platform\Event\ResultErrorEvent;
use Symfony\AI\Platform\Event\ResultEvent;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\HttpExceptionConverter;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;

/**
 * A provider encapsulating a single inference backend.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Provider implements ProviderInterface
{
    /**
     * Caches the most recently resolved model so supports() and invoke() in
     * the same invocation cycle don't hit API-backed catalogs twice.
     */
    private ?Model $resolvedModel = null;

    /**
     * The name given to supports(), with the options that the name of the resolved model no longer has.
     */
    private ?string $resolvedModelName = null;

    /**
     * @param non-empty-string                   $name
     * @param iterable<ModelClientInterface>     $modelClients
     * @param iterable<ResultConverterInterface> $resultConverters
     */
    public function __construct(
        private readonly string $name,
        private readonly iterable $modelClients,
        private readonly iterable $resultConverters,
        private readonly ModelCatalogInterface $modelCatalog,
        private ?Contract $contract = null,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
        $this->contract = $contract ?? Contract::create();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function supports(string|Model $model): bool
    {
        if ($model instanceof Model) {
            foreach ($this->modelClients as $modelClient) {
                if ($modelClient->supports($model)) {
                    return true;
                }
            }

            return false;
        }

        try {
            $this->resolvedModel = $this->modelCatalog->getModel($model);
            $this->resolvedModelName = $model;

            return true;
        } catch (ModelNotFoundException) {
            $this->resolvedModel = null;

            return false;
        }
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        if ($model instanceof Model) {
            $this->resolvedModel = null;
        } elseif (null !== $this->resolvedModel && $this->resolvedModelName === $model) {
            $model = $this->resolvedModel;
            $this->resolvedModel = null;
        } else {
            $model = $this->modelCatalog->getModel($model);
        }

        $invocationEvent = new InvocationEvent($model, $input, $options, $this);
        $this->eventDispatcher?->dispatch($invocationEvent);

        $model = $invocationEvent->getModel();
        $input = $invocationEvent->getInput();
        $options = $invocationEvent->getOptions();

        try {
            $questions = isset($options['questions']) ? $this->contract->createQuestionsOption($options['questions'], $model) : null;
            $payload = $this->contract->createRequestPayload($model, $input, $options);

            $this->validateOptions($options);

            if (isset($options['tools'])) {
                $options['tools'] = $this->contract->createToolOption($options['tools'], $model);
            }

            if (null !== $questions) {
                $options['questions'] = $questions;
            }

            $rawResult = $this->doInvoke($model, $payload, $options);
        } catch (HttpClientExceptionInterface $e) {
            throw (new HttpExceptionConverter())->convert($e);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException(\sprintf('The request could not be encoded: "%s".', $e->getMessage()), previous: $e);
        }

        $result = $this->convertResult($model, $rawResult, $options);

        $resultEvent = new ResultEvent($model, $result, $options, $input, $this);
        $this->eventDispatcher?->dispatch($resultEvent);

        // Register on the deferred result the ResultEvent listeners ultimately produced, since a
        // listener may swap it out via setDeferredResult(). A listener that resolves the result
        // eagerly (defeating the laziness) would therefore convert before these are registered and
        // miss ResultConvertedEvent.
        $deferredResult = $resultEvent->getDeferredResult();

        if (null !== $this->eventDispatcher) {
            $deferredResult->onConvert(function (ResultInterface $result) use ($model, $options, $input): ResultInterface {
                $event = new ResultConvertedEvent($model, $result, $options, $input, $this);
                $this->eventDispatcher->dispatch($event);

                return $event->getResult();
            });
            $deferredResult->onError(function (\Throwable $error) use ($model, $options, $input): void {
                $this->eventDispatcher->dispatch(new ResultErrorEvent($model, $error, $options, $input, $this));
            });
        }

        return $deferredResult;
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->modelCatalog;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function validateOptions(array $options): void
    {
        foreach (array_keys($options) as $name) {
            if (!PlatformOptions::isPlatformOption($name)) {
                throw new InvalidArgumentException(\sprintf('The option "%s" is not a platform option, pass it under "%s" instead.', $name, PlatformOptions::PROVIDER_OPTIONS));
            }
        }

        if (\array_key_exists(PlatformOptions::PROVIDER_OPTIONS, $options) && !\is_array($options[PlatformOptions::PROVIDER_OPTIONS])) {
            throw new InvalidArgumentException(\sprintf('The option "%s" must be an array, "%s" given.', PlatformOptions::PROVIDER_OPTIONS, get_debug_type($options[PlatformOptions::PROVIDER_OPTIONS])));
        }

        // the result converters decide on streaming by the platform option only
        if (isset($options[PlatformOptions::PROVIDER_OPTIONS][PlatformOptions::STREAM])) {
            throw new InvalidArgumentException(\sprintf('The option "%s" is a platform option, pass it on the top level instead of under "%s".', PlatformOptions::STREAM, PlatformOptions::PROVIDER_OPTIONS));
        }
    }

    /**
     * @param array<string, mixed>|string $payload
     * @param array<string, mixed>        $options
     */
    private function doInvoke(Model $model, array|string $payload, array $options = []): RawResultInterface
    {
        foreach ($this->modelClients as $modelClient) {
            if ($modelClient->supports($model)) {
                return $modelClient->request($model, $payload, $options);
            }
        }

        throw new ModelNotFoundException(\sprintf('No ModelClient registered for model "%s" (%s) in provider "%s".', $model->getName(), $model::class, $this->name));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function convertResult(Model $model, RawResultInterface $result, array $options): DeferredResult
    {
        foreach ($this->resultConverters as $resultConverter) {
            if ($resultConverter->supports($model)) {
                return new DeferredResult($resultConverter, $result, $options);
            }
        }

        throw new RuntimeException(\sprintf('No ResultConverter registered for model "%s" (%s) in provider "%s".', $model->getName(), $model::class, $this->name));
    }
}
