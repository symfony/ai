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

use Symfony\AI\Platform\Contract\JsonSchema\PropertySelection;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\Component\PropertyAccess\Exception\ExceptionInterface as PropertyAccessExceptionInterface;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\Extractor\SerializerExtractor;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;

/**
 * Selects the properties an instance is still missing: uninitialized, null or empty collections that can be written.
 *
 * @internal
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class MissingPropertiesResolver
{
    private readonly SerializerExtractor $listExtractor;
    private readonly ReflectionExtractor $accessExtractor;
    private readonly PropertyAccessorInterface $propertyAccessor;

    public function __construct()
    {
        $this->listExtractor = new SerializerExtractor(new ClassMetadataFactory(new AttributeLoader()));
        $this->accessExtractor = new ReflectionExtractor();
        $this->propertyAccessor = PropertyAccess::createPropertyAccessor();
    }

    /**
     * @throws InvalidArgumentException When the instance is not missing anything
     */
    public function resolve(object $instance): PropertySelection
    {
        return $this->select($instance, [])
            ?? throw new InvalidArgumentException(\sprintf('The given "%s" instance has no missing properties left to describe.', $instance::class));
    }

    /**
     * Copies the instance and the nested objects the selection writes to, the copies refer to each other.
     *
     * @return array<int, object> The copies by the object id of their original
     */
    public function copy(object $instance, PropertySelection $selection): array
    {
        $copies = [];
        $this->collectCopies($instance, $selection, $copies);

        foreach ($copies as $copy) {
            for ($class = new \ReflectionObject($copy); false !== $class; $class = $class->getParentClass()) {
                foreach ($class->getProperties() as $property) {
                    if ($property->isStatic() || $property->isReadOnly() || (\PHP_VERSION_ID >= 80400 && $property->isVirtual()) || !$property->isInitialized($copy)) {
                        continue;
                    }

                    $value = $property->getValue($copy);
                    if (\is_object($value) && isset($copies[spl_object_id($value)])) {
                        $property->setValue($copy, $copies[spl_object_id($value)]);
                    }
                }
            }
        }

        return $copies;
    }

    /**
     * @param array<int, object> $copies
     */
    private function collectCopies(object $instance, ?PropertySelection $selection, array &$copies): void
    {
        if (!(new \ReflectionObject($instance))->isCloneable()) {
            return;
        }

        $copies[spl_object_id($instance)] ??= clone $instance;

        foreach ($selection?->getProperties() ?? [] as $name => $nested) {
            $value = $this->readValue($instance, $name);
            if (\is_object($value)) {
                $this->collectCopies($value, $nested, $copies);
            }
        }
    }

    /**
     * @param array<int, true> $resolving Object ids of the parents, to stop at cycles
     */
    private function select(object $instance, array $resolving): ?PropertySelection
    {
        $resolving[spl_object_id($instance)] = true;

        $properties = [];
        foreach ($this->listExtractor->getProperties($instance::class, ['serializer_groups' => null]) ?? [] as $name) {
            if (!$this->accessExtractor->isWritable($instance::class, $name)) {
                continue;
            }

            $value = $this->readValue($instance, $name);

            if (null === $value || [] === $value || ($value instanceof \Countable && 0 === \count($value))) {
                $properties[$name] = null;
                continue;
            }

            if (!$this->isPopulatable($value) || isset($resolving[spl_object_id($value)])) {
                continue;
            }

            // The Serializer replaces a nested object it cannot read
            if (!$this->propertyAccessor->isReadable($instance, $name)) {
                continue;
            }

            $selection = $this->select($value, $resolving);
            if (null !== $selection) {
                $properties[$name] = $selection;
            }
        }

        return [] === $properties ? null : new PropertySelection($instance::class, $properties);
    }

    /**
     * Prefers the property over its getter, which could throw when the property is uninitialized.
     */
    private function readValue(object $instance, string $name): mixed
    {
        for ($class = new \ReflectionObject($instance); false !== $class; $class = $class->getParentClass()) {
            if (!$class->hasProperty($name)) {
                continue;
            }

            $property = $class->getProperty($name);
            if ($property->isStatic()) {
                break;
            }

            return $property->isInitialized($instance) ? $property->getValue($instance) : null;
        }

        try {
            return $this->propertyAccessor->getValue($instance, $name);
        } catch (PropertyAccessExceptionInterface) {
            return null;
        }
    }

    /**
     * @phpstan-assert-if-true object $value
     */
    private function isPopulatable(mixed $value): bool
    {
        if (!\is_object($value) || $value instanceof \UnitEnum || $value instanceof \DateTimeInterface) {
            return false;
        }

        return (new \ReflectionObject($value))->isUserDefined();
    }
}
