<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Contract\JsonSchema;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;
use Symfony\AI\Platform\StructuredOutput\MissingPropertiesResolver;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\City;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\PolymorphicType\Circle;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\PolymorphicType\Drawing;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\PolymorphicType\OrderFilter;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\PolymorphicType\SearchRequest;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\PolymorphicType\Square;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\TreeNode;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\Trip;
use Symfony\Component\Serializer\Attribute\SerializedName;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class PropertySelectionTest extends TestCase
{
    public function testDescribesOnlyTheSelectedProperties()
    {
        $schema = $this->describe(new City('Berlin'));

        $this->assertSame(['population', 'country', 'mayor'], array_keys($schema['properties']));
    }

    public function testRenamedPropertiesAreSelectedByTheirPhpName()
    {
        $schema = $this->describe(new class {
            public ?string $name = 'Berlin';
            #[SerializedName('pop')]
            public ?int $population = null;
        });

        $this->assertSame(['pop'], array_keys($schema['properties']));
    }

    public function testNarrowsEveryOccurrenceOfAClassOnItsOwn()
    {
        $schema = $this->describe(new Trip('Tour', new City('Berlin', 3500000, 'Germany'), new City('Paris', null, 'France', 'Anne Hidalgo')));

        $this->assertSame(['mayor'], array_keys($schema['properties']['destination']['properties']));
        $this->assertSame(['population'], array_keys($schema['properties']['origin']['properties']));
    }

    public function testExistingNestedObjectIsNotNullableButMissingOneIs()
    {
        $schema = $this->describe(new Trip('Tour', new City('Berlin')));

        $this->assertSame('object', $schema['properties']['destination']['type']);
        $this->assertArrayNotHasKey('anyOf', $schema['properties']['destination']);
        $this->assertContains(['type' => 'null'], $schema['properties']['origin']['anyOf']);
        $this->assertSame(['name', 'population', 'country', 'mayor'], array_keys($schema['properties']['origin']['anyOf'][0]['properties']));
    }

    public function testDescribesOnlyTheClassOfAnExistingPolymorphicObject()
    {
        $schema = $this->describe(new Drawing('Logo', new Circle(2.0)));

        $this->assertArrayNotHasKey('anyOf', $schema['properties']['shape']);
        $this->assertSame(['kind', 'color'], array_keys($schema['properties']['shape']['properties']));
        $this->assertSame(['circle'], $schema['properties']['shape']['properties']['kind']['enum']);
    }

    public function testKeepsTheDiscriminatorThatIsAPropertyOfThePolymorphicObject()
    {
        $schema = $this->describe(new SearchRequest('cheap flights', new OrderFilter('order', '42')));

        $this->assertSame(['filter'], array_keys($schema['properties']));
        $this->assertSame(['type', 'userResponsible', 'departureDate'], array_keys($schema['properties']['filter']['properties']));
    }

    public function testKeepsEqualSelectionsOfDifferentClassesApart()
    {
        $schema = $this->describe(new class(new Drawing('A', new Circle(2.0)), new Drawing('B', new Square(3.0))) {
            public function __construct(
                public Drawing $first,
                public Drawing $second,
            ) {
            }
        });

        $this->assertSame(['circle'], $schema['properties']['first']['properties']['shape']['properties']['kind']['enum']);
        $this->assertSame(['square'], $schema['properties']['second']['properties']['shape']['properties']['kind']['enum']);
    }

    public function testNarrowsAnExistingNodeOfARecursiveClass()
    {
        $schema = $this->describe(new TreeNode('root', new TreeNode('leaf')));

        $this->assertSame(['child'], array_keys($schema['properties']));
        $this->assertSame(['child'], array_keys($schema['properties']['child']['properties']));
        $this->assertCount(1, $schema['$defs']);
        $this->assertSame(['label', 'child'], array_keys(array_values($schema['$defs'])[0]['properties']));
    }

    public function testDoesNotAffectOtherSchemasOfTheSameFactory()
    {
        $factory = new Factory();
        $expected = $factory->buildProperties(Trip::class);

        $factory->buildProperties(Trip::class, [Factory::PROPERTY_SELECTION => (new MissingPropertiesResolver())->resolve(new Trip('Tour'))]);

        $this->assertSame($expected, $factory->buildProperties(Trip::class));
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(object $instance): array
    {
        $schema = (new Factory())->buildProperties($instance::class, [Factory::PROPERTY_SELECTION => (new MissingPropertiesResolver())->resolve($instance)]);
        $this->assertNotNull($schema);

        return $schema;
    }
}
