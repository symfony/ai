<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\StructuredOutput\Validator;

use Symfony\AI\Platform\Contract\JsonSchema\PropertySelection;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Event\ResultEvent;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\StructuredOutput\MissingPropertiesResolver;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Validator\Constraints\GroupSequence;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @author Valtteri R <valtzu@gmail.com>
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ValidatorSubscriber implements EventSubscriberInterface
{
    /**
     * A boolean, a group, a list of groups or a GroupSequence, "Default" if not set.
     */
    public const VALIDATE_RESPONSE = 'validate_response';

    /**
     * How often to hand the violations back to the model and let it answer again.
     */
    public const VALIDATION_RETRIES = 'validation_retries';

    private readonly ValidatorInterface $validator;

    /**
     * The running invocation before other listeners changed it, a retry passes them again.
     */
    private ?InvocationEvent $invocation = null;

    public function __construct(
        ?ValidatorInterface $validator = null,
        private readonly int $retries = 0,
        private readonly ViolationFormatterInterface $violationFormatter = new ViolationFormatter(),
    ) {
        if ($retries < 0) {
            throw new InvalidArgumentException(\sprintf('The number of retries must not be negative, %d given.', $retries));
        }

        $this->validator = $validator ?? Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
    }

    public static function getSubscribedEvents(): array
    {
        return [
            InvocationEvent::class => ['processInput', 10],
            ResultEvent::class => ['processResult', -10],
        ];
    }

    public function processInput(InvocationEvent $event): void
    {
        $this->invocation = null;

        $options = $event->getOptions();

        // Fail before the request is sent.
        if (false !== $validate = $options[self::VALIDATE_RESPONSE] ?? true) {
            $this->resolveGroups($validate);
        }
        $this->resolveRetries($options);

        if (isset($options[PlatformSubscriber::RESPONSE_FORMAT])) {
            $this->invocation = clone $event;
        }

        if (!\array_key_exists(self::VALIDATE_RESPONSE, $options) && !\array_key_exists(self::VALIDATION_RETRIES, $options)) {
            return;
        }

        // Providers would forward these options to the API.
        unset($options[self::VALIDATE_RESPONSE], $options[self::VALIDATION_RETRIES]);

        $event->setOptions($options);
    }

    public function processResult(ResultEvent $event): void
    {
        $invocation = $this->invocation;
        $this->invocation = null;

        $options = $event->getOptions();

        if (!isset($options[PlatformSubscriber::RESPONSE_FORMAT])) {
            return;
        }

        $validate = $invocation?->getOptions()[self::VALIDATE_RESPONSE] ?? true;

        if (false === $validate) {
            return;
        }

        $deferred = $event->getDeferredResult();
        $converter = new ValidatorResultConverter(
            $deferred->getResultConverter(),
            $this->validator,
            $this->resolveGroups($validate),
            $this->createRetry($event, $invocation),
        );

        $event->setDeferredResult(new DeferredResult($converter, $deferred->getRawResult(), $options));
    }

    /**
     * @return string|list<string>|GroupSequence|null
     */
    private function resolveGroups(mixed $validate): string|array|GroupSequence|null
    {
        if (true === $validate) {
            return null;
        }

        if (\is_string($validate) || \is_array($validate) || $validate instanceof GroupSequence) {
            return $validate;
        }

        throw new InvalidArgumentException(\sprintf('The "%s" option must be a boolean, a validation group, a list of validation groups or an instance of "%s", "%s" given.', self::VALIDATE_RESPONSE, GroupSequence::class, get_debug_type($validate)));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveRetries(array $options): int
    {
        $retries = $options[self::VALIDATION_RETRIES] ?? $this->retries;

        if (\is_int($retries) && $retries >= 0) {
            return $retries;
        }

        if (\is_int($retries)) {
            throw new InvalidArgumentException(\sprintf('The "%s" option must be a non-negative integer, %d given.', self::VALIDATION_RETRIES, $retries));
        }

        throw new InvalidArgumentException(\sprintf('The "%s" option must be a non-negative integer, "%s" given.', self::VALIDATION_RETRIES, get_debug_type($retries)));
    }

    /**
     * @return (\Closure(ConstraintViolationListInterface, string|null): ResultInterface)|null
     */
    private function createRetry(ResultEvent $event, ?InvocationEvent $invocation): ?\Closure
    {
        $provider = $event->getProvider();

        if (null === $invocation || null === $provider || !$event->getInput() instanceof MessageBag) {
            return null;
        }

        $options = $invocation->getOptions();
        $retries = $this->resolveRetries($options);

        if (0 === $retries) {
            return null;
        }

        $options[self::VALIDATION_RETRIES] = $retries - 1;

        $populatedObject = $options[PlatformSubscriber::RESPONSE_FORMAT];
        $selection = $options[PlatformSubscriber::MISSING_PROPERTIES_ONLY] ?? false;
        $resolver = new MissingPropertiesResolver();
        if (\is_object($populatedObject) && $selection && !$selection instanceof PropertySelection) {
            // The rejected answer fills the instance, so the retry has to ask for the same properties again.
            $options[PlatformSubscriber::MISSING_PROPERTIES_ONLY] = $selection = $resolver->resolve($populatedObject);
        }

        if (\is_object($populatedObject) && \is_array($options['template_vars'] ?? null)) {
            // The rejected answer is written to the object, but must not show up in the prompt.
            $copies = $selection instanceof PropertySelection
                ? $resolver->copy($populatedObject, $selection)
                : [spl_object_id($populatedObject) => clone $populatedObject];
            $options['template_vars'] = array_map(static fn (mixed $var): mixed => \is_object($var) ? $copies[spl_object_id($var)] ?? $var : $var, $options['template_vars']);
        }

        $input = $invocation->getInput();
        if (\is_string($input)) {
            $input = new MessageBag(Message::ofUser($input));
        }
        if (!$input instanceof MessageBag) {
            $input = $event->getInput();
        }

        $model = $invocation->getModel();
        $modelOptions = $model->getOptions();
        // The provider adds the options of the model again, unless a listener replaces the model.
        $providerOptions = self::withoutModelOptions($options[PlatformOptions::PROVIDER_OPTIONS] ?? [], $modelOptions[PlatformOptions::PROVIDER_OPTIONS] ?? []);
        unset($options[PlatformOptions::PROVIDER_OPTIONS]);
        $options = self::withoutModelOptions($options, $modelOptions);
        if ([] !== $providerOptions) {
            $options[PlatformOptions::PROVIDER_OPTIONS] = $providerOptions;
        }
        $formatter = $this->violationFormatter;

        return static function (ConstraintViolationListInterface $violations, ?string $text) use ($provider, $model, $input, $options, $formatter): ResultInterface {
            if (null !== $text) {
                $input = $input->with(Message::ofAssistant($text));
            }

            $input = $input->with(Message::ofUser($formatter->format($violations)));

            $retry = $provider->invoke($model, $input, $options);

            // Drops the callbacks of the retry, so result and error events fire once.
            return (new DeferredResult($retry->getResultConverter(), $retry->getRawResult(), $retry->getOptions()))->getResult();
        };
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $modelOptions
     *
     * @return array<string, mixed>
     */
    private static function withoutModelOptions(array $options, array $modelOptions): array
    {
        return array_filter(
            $options,
            static fn (mixed $value, string $name): bool => !\array_key_exists($name, $modelOptions) || $value !== $modelOptions[$name],
            \ARRAY_FILTER_USE_BOTH,
        );
    }
}
