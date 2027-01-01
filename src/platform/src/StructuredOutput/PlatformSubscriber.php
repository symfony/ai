<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\StructuredOutput;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;
use Symfony\AI\Platform\Contract\JsonSchema\PropertySelection;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Event\ResultEvent;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\MissingModelSupportException;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class PlatformSubscriber implements EventSubscriberInterface
{
    public const RESPONSE_FORMAT = 'response_format';

    /**
     * Whether to ask only for the properties the instance given as response format is still missing.
     */
    public const MISSING_PROPERTIES_ONLY = 'missing_properties_only';

    private ?string $outputType = null;

    private ?object $objectToPopulate = null;

    private ?PropertySelection $selection = null;

    private readonly MissingPropertiesResolver $missingPropertiesResolver;

    private SerializerInterface&DenormalizerInterface $serializer;

    private ?NameConverterInterface $nameConverter = null;

    public function __construct(
        private readonly ResponseFormatFactoryInterface $responseFormatFactory = new ResponseFormatFactory(),
        (SerializerInterface&DenormalizerInterface)|null $serializer = null,
    ) {
        $this->serializer = $serializer ?? new Serializer();
        $this->missingPropertiesResolver = new MissingPropertiesResolver();
    }

    public static function getSubscribedEvents(): array
    {
        return [
            InvocationEvent::class => 'processInput',
            ResultEvent::class => 'processResult',
        ];
    }

    /**
     * @throws MissingModelSupportException When structured output is requested but the model doesn't support it
     */
    public function processInput(InvocationEvent $event): void
    {
        $this->reset();

        $options = $event->getOptions();
        $missingPropertiesOnly = $options[self::MISSING_PROPERTIES_ONLY] ?? false;

        if (\array_key_exists(self::MISSING_PROPERTIES_ONLY, $options)) {
            // Providers would forward this option to the API.
            unset($options[self::MISSING_PROPERTIES_ONLY]);
            $event->setOptions($options);
        }

        if ($missingPropertiesOnly && !\is_object($options[self::RESPONSE_FORMAT] ?? null)) {
            throw new InvalidArgumentException(\sprintf('The "%s" option requires the "%s" option to be the instance to populate.', self::MISSING_PROPERTIES_ONLY, self::RESPONSE_FORMAT));
        }

        if (!isset($options[self::RESPONSE_FORMAT])) {
            return;
        }

        $responseFormat = $options[self::RESPONSE_FORMAT];

        if (\is_object($responseFormat)) {
            $this->objectToPopulate = $responseFormat;
            $className = $responseFormat::class;
        } elseif (\is_string($responseFormat)) {
            if (class_exists($responseFormat)) {
                $className = $responseFormat;
            } elseif (str_contains($responseFormat, '\\')) {
                throw new InvalidArgumentException(\sprintf('The response format class "%s" does not exist.', $responseFormat));
            } else {
                return;
            }
        } else {
            return;
        }

        if (!$event->getModel()->supports(Capability::OUTPUT_STRUCTURED)) {
            throw MissingModelSupportException::forStructuredOutput($event->getModel());
        }

        $context = [];
        if ($missingPropertiesOnly && null !== $this->objectToPopulate) {
            // A retry hands over the selection of the first request, as the rejected answer already filled the instance
            $this->selection = $missingPropertiesOnly instanceof PropertySelection ? $missingPropertiesOnly : $this->missingPropertiesResolver->resolve($this->objectToPopulate);
            $context[Factory::PROPERTY_SELECTION] = $this->selection;
        }

        $format = $this->responseFormatFactory->create($className, $context);

        // an object that gets populated is not created, so its constructor is not called
        if (null === $this->objectToPopulate) {
            $this->assertRequiredConstructorArgumentsAreInSchema($className, $format['json_schema']['schema'] ?? null);
        }

        $this->outputType = $className;

        $options[self::RESPONSE_FORMAT] = $format;

        $event->setOptions($options);
    }

    public function processResult(ResultEvent $event): void
    {
        $options = $event->getOptions();

        // Only a schema is an array, a string is a format of the provider like "json" or "mp3"
        if (!\is_array($options[self::RESPONSE_FORMAT] ?? null)) {
            return;
        }

        $deferred = $event->getDeferredResult();
        $converter = new ResultConverter(
            $deferred->getResultConverter(),
            $this->serializer,
            $this->outputType,
            $this->objectToPopulate,
            $this->selection?->toAttributes(),
        );

        $event->setDeferredResult(new DeferredResult($converter, $deferred->getRawResult(), $options));

        $this->reset();
    }

    /**
     * @param class-string $className
     */
    private function assertRequiredConstructorArgumentsAreInSchema(string $className, mixed $schema): void
    {
        if (!\is_array($schema) || !isset($schema['properties']) || !\is_array($schema['properties'])) {
            return;
        }

        $class = new \ReflectionClass($className);
        if (!$class->isInstantiable() || null === $constructor = $class->getConstructor()) {
            return;
        }

        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->isOptional()) {
                continue;
            }

            if ($parameter->hasType() && $parameter->getType()->allowsNull()) {
                continue;
            }

            $this->nameConverter ??= new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()));
            $serializedName = $this->nameConverter->normalize($parameter->name, $className);

            if (\array_key_exists($serializedName, $schema['properties'])) {
                continue;
            }

            throw new InvalidArgumentException(\sprintf('The constructor argument "$%s" of "%s" is required, but the response format has no "%s" property to fill it: give it a default value or do not exclude it with "#[Ignore]".', $parameter->name, $className, $serializedName));
        }
    }

    private function reset(): void
    {
        $this->outputType = null;
        $this->objectToPopulate = null;
        $this->selection = null;
    }
}
