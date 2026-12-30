<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\StructuredOutput;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\StructuredOutput\MissingPropertiesResolver;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\City;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\Itinerary;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\MathReasoning;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\PolymorphicType\OrderFilter;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\PolymorphicType\SearchRequest;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\Step;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\Ticket;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\TreeNode;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\Trip;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\TripWithoutGetter;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\User;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\UserWithAccessors;
use Symfony\Component\Serializer\Attribute\Ignore;

final class MissingPropertiesResolverTest extends TestCase
{
    private MissingPropertiesResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new MissingPropertiesResolver();
    }

    public function testSelectsOnlyMissingProperties()
    {
        $this->assertSame(['population', 'mayor'], $this->resolver->resolve(new City('Berlin', null, 'Germany'))->toAttributes());
    }

    public function testTreatsUninitializedAndNullAsMissing()
    {
        $user = new User();
        $this->assertSame(['id', 'name', 'createdAt', 'isActive', 'age'], $this->resolver->resolve($user)->toAttributes());

        $user->id = 1;
        $user->name = 'john';
        $user->isActive = false;
        $this->assertSame(['createdAt', 'age'], $this->resolver->resolve($user)->toAttributes());
    }

    public function testReadsPrivatePropertiesBehindAccessors()
    {
        $user = new UserWithAccessors();
        $user->setId(1);
        $user->setIsActive(true);

        $this->assertSame(['name', 'createdAt', 'age'], $this->resolver->resolve($user)->toAttributes());
    }

    public function testTreatsEmptyCollectionsAsMissing()
    {
        $this->assertSame(['steps'], $this->resolver->resolve(new MathReasoning([], '', 0.0))->toAttributes());
        $this->assertSame(['stops'], $this->resolver->resolve(new Itinerary('Tour'))->toAttributes());

        $this->expectException(InvalidArgumentException::class);

        $this->resolver->resolve(new Itinerary('Tour', new \ArrayObject(['Berlin'])));
    }

    public function testSelectsMissingPropertiesOfNestedObjects()
    {
        $selection = $this->resolver->resolve(new Trip(null, new City('Berlin', null, 'Germany')));

        $this->assertSame(['title', 'destination' => ['population', 'mayor'], 'origin'], $selection->toAttributes());
    }

    public function testLeavesOutNestedObjectsWithNothingMissing()
    {
        $trip = new Trip(null, new City('Berlin', 3500000, 'Germany', 'Kai Wegner'));

        $this->assertSame(['title', 'origin'], $this->resolver->resolve($trip)->toAttributes());
    }

    public function testLeavesOutPropertiesThatCannotBeWrittenOntoTheInstance()
    {
        // The readonly code can only be set through the constructor, which populating an existing instance never calls
        $this->assertSame(['seat'], $this->resolver->resolve(new Ticket())->toAttributes());
    }

    public function testLeavesOutNestedObjectsThatCannotBeRead()
    {
        $trip = new TripWithoutGetter();
        $this->assertSame(['title', 'destination'], $this->resolver->resolve($trip)->toAttributes());

        // The Serializer would replace the city instead of completing it
        $trip->setDestination(new City('Berlin'));
        $this->assertSame(['title'], $this->resolver->resolve($trip)->toAttributes());
    }

    public function testSelectsPolymorphicNestedObjectsByTheirOwnClass()
    {
        $selection = $this->resolver->resolve(new SearchRequest('cheap flights', new OrderFilter('order', '42')));

        $this->assertSame(['filter' => ['userResponsible', 'departureDate']], $selection->toAttributes());
        $this->assertSame(OrderFilter::class, $selection->getProperties()['filter']?->getClass());
    }

    public function testLeavesOutIgnoredProperties()
    {
        $this->assertSame(['name'], $this->resolver->resolve(new class {
            public ?string $name = null;
            #[Ignore]
            public ?string $internal = null;
        })->toAttributes());
    }

    public function testSelectsMissingPropertiesOfSelfReferencingObjects()
    {
        // The root is complete but for its child, and the child still lacks its own child
        $tree = new TreeNode('root', new TreeNode('leaf'));

        $this->assertSame(['child' => ['child']], $this->resolver->resolve($tree)->toAttributes());
    }

    public function testStopsAtObjectsAlreadyBeingResolved()
    {
        // The child points back to the root, which must not be resolved a second time
        $root = new TreeNode('root');
        $root->child = new TreeNode(null, $root);

        $this->assertSame(['child' => ['label']], $this->resolver->resolve($root)->toAttributes());
    }

    public function testCopiesTheObjectsTheSelectionWritesTo()
    {
        $trip = new Trip(null, new City('Berlin'), new City('Paris', 2100000, 'France', 'Anne Hidalgo'));
        $copies = $this->resolver->copy($trip, $this->resolver->resolve($trip));

        $copy = $copies[spl_object_id($trip)];
        $this->assertInstanceOf(Trip::class, $copy);
        $this->assertNotSame($trip, $copy);
        $this->assertNotSame($trip->destination, $copy->destination);
        $this->assertSame($copies[spl_object_id($trip->destination)], $copy->destination);
        $this->assertSame($trip->origin, $copy->origin);
    }

    public function testCopiesEmptyCollectionsAndCycles()
    {
        $itinerary = new Itinerary('Tour');
        $copy = $this->resolver->copy($itinerary, $this->resolver->resolve($itinerary))[spl_object_id($itinerary)];
        $itinerary->stops->append('Berlin');

        $this->assertInstanceOf(Itinerary::class, $copy);
        $this->assertCount(0, $copy->stops);

        $root = new TreeNode('root');
        $root->child = new TreeNode(null, $root);
        $copy = $this->resolver->copy($root, $this->resolver->resolve($root))[spl_object_id($root)];

        $this->assertInstanceOf(TreeNode::class, $copy);
        $this->assertNotSame($root->child, $copy->child);
        $this->assertSame($copy, $copy->child?->child);
    }

    public function testThrowsWhenNothingIsMissing()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The given "%s" instance has no missing properties left to describe.', City::class));

        $this->resolver->resolve(new City('Berlin', 3500000, 'Germany', 'Kai Wegner'));
    }

    public function testThrowsWhenOnlyScalarsAndFilledCollectionsAreGiven()
    {
        $this->expectException(InvalidArgumentException::class);

        // A non-empty collection, an empty string and a zero are all given: nothing is left to select
        $this->resolver->resolve(new MathReasoning([new Step('a', 'b')], '', 0.0));
    }
}
