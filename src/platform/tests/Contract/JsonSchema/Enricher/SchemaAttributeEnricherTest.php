<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Contract\JsonSchema\Enricher;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Contract\JsonSchema\Enricher\SchemaAttributeEnricher;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\IOException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Tests\Fixtures\JsonSchema\ColorProvider;
use Symfony\AI\Platform\Tests\Fixtures\JsonSchema\ContextAwareProvider;
use Symfony\AI\Platform\Tests\Fixtures\JsonSchema\LongerStaticEnumDto;
use Symfony\AI\Platform\Tests\Fixtures\JsonSchema\SearchQueryDto;
use Symfony\AI\Platform\Tests\Fixtures\JsonSchema\StatusProvider;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\SchemaAttributeRefDto;

final class SchemaAttributeEnricherTest extends TestCase
{
    public function testFileIsMergedIntoGeneratedSchema()
    {
        $enricher = new SchemaAttributeEnricher();
        $parameter = new \ReflectionParameter([SchemaAttributeRefDto::class, '__construct'], 'schemaFromFile');

        $schema = $enricher->apply($parameter, ['type' => ['string', 'null'], 'minLength' => 1]);

        $this->assertSame(['type' => 'string', 'minLength' => 1, 'description' => 'This is a test schema from a ref file.'], $schema);
    }

    public function testFileListReplacesGeneratedList()
    {
        $enricher = new SchemaAttributeEnricher();
        $parameter = new \ReflectionParameter([SchemaAttributeRefDto::class, '__construct'], 'enumFromFile');

        $schema = $enricher->apply($parameter, ['type' => 'string', 'enum' => ['low', 'normal', 'high']]);

        $this->assertSame(['type' => 'string', 'enum' => ['low', 'normal']], $schema);
    }

    public function testApplyWithNonExistentFile()
    {
        $enricher = new SchemaAttributeEnricher();
        $property = new \ReflectionParameter([SchemaAttributeRefDto::class, '__construct'], 'nonExistentSchema');
        $schema = [];

        $this->expectException(InvalidArgumentException::class);
        $schema = $enricher->apply($property, $schema);
    }

    public function testApplyWithInvalidJson()
    {
        $enricher = new SchemaAttributeEnricher();
        $property = new \ReflectionParameter([SchemaAttributeRefDto::class, '__construct'], 'nonJsonSchema');
        $schema = [];

        $this->expectException(IOException::class);
        $schema = $enricher->apply($property, $schema);
    }

    public function testMergesFragmentFromProviderOnParameter()
    {
        $enricher = new SchemaAttributeEnricher([
            StatusProvider::class => new StatusProvider(['active', 'archived']),
        ]);

        $reflector = new \ReflectionParameter([SearchQueryDto::class, 'search'], 'status');
        $schema = ['type' => 'string', 'description' => 'pre-existing'];

        $schema = $enricher->apply($reflector, $schema);

        $this->assertSame([
            'type' => 'string',
            'description' => 'pre-existing',
            'enum' => ['active', 'archived'],
        ], $schema);
    }

    public function testMergesFragmentFromProviderOnProperty()
    {
        $enricher = new SchemaAttributeEnricher([
            ColorProvider::class => new ColorProvider(['red', 'blue']),
        ]);

        $reflector = new \ReflectionProperty(SearchQueryDto::class, 'color');
        $schema = ['type' => 'string'];

        $schema = $enricher->apply($reflector, $schema);

        $this->assertSame(['type' => 'string', 'enum' => ['red', 'blue']], $schema);
    }

    public function testMergesFragmentWithContext()
    {
        $enricher = new SchemaAttributeEnricher([
            ContextAwareProvider::class => new ContextAwareProvider(),
        ]);

        $reflector = new \ReflectionParameter([SearchQueryDto::class, 'search'], 'category');
        $schema = ['type' => 'string'];

        $schema = $enricher->apply($reflector, $schema);

        $this->assertSame(['type' => 'string', 'enum' => ['foo', 'bar']], $schema);
    }

    public function testThrowsWhenProviderIsNotRegistered()
    {
        $enricher = new SchemaAttributeEnricher();

        $reflector = new \ReflectionParameter([SearchQueryDto::class, 'search'], 'status');
        $schema = ['type' => 'string'];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Schema provider "'.StatusProvider::class.'" is not registered. Register it as a service tagged "ai.platform.json_schema.provider" or pass it to the enricher.');

        $schema = $enricher->apply($reflector, $schema);
    }

    public function testResolvesProviderByArbitraryServiceId()
    {
        $enricher = new SchemaAttributeEnricher([
            'app.provider.tag' => new StatusProvider(['draft', 'published']),
        ]);

        $reflector = new \ReflectionParameter([SearchQueryDto::class, 'searchByServiceId'], 'tag');
        $schema = ['type' => 'string'];

        $schema = $enricher->apply($reflector, $schema);

        $this->assertSame(['type' => 'string', 'enum' => ['draft', 'published']], $schema);
    }

    public function testProviderEnumFullyReplacesLongerStaticEnum()
    {
        $enricher = new SchemaAttributeEnricher([
            StatusProvider::class => new StatusProvider(['active', 'archived']),
        ]);

        // LongerStaticEnumDto::$status carries #[JsonSchemaConstraint(enum: ['a', 'b', 'c'])] and #[JsonSchemaProvider(StatusProvider::class)].
        $reflector = new \ReflectionProperty(LongerStaticEnumDto::class, 'status');
        $schema = ['type' => 'string'];

        $schema = $enricher->apply($reflector, $schema);

        // The runtime fragment must replace the static enum wholesale, not merge by index
        // (which would leave the trailing 'c' from the static enum behind).
        $this->assertSame(['type' => 'string', 'enum' => ['active', 'archived']], $schema);
    }

    public function testProviderEnumReplacesEnumLeftByEarlierEnricher()
    {
        $enricher = new SchemaAttributeEnricher([
            StatusProvider::class => new StatusProvider(['active', 'archived']),
        ]);

        // SearchQueryDto::$status only carries #[JsonSchemaProvider(StatusProvider::class)] (no
        // static enum), so the incoming enum stands in for one an earlier enricher produced
        // (e.g. the generator listing cases() for a backed-enum-typed property).
        $reflector = new \ReflectionProperty(SearchQueryDto::class, 'status');
        $schema = ['type' => 'string', 'enum' => ['draft', 'review', 'published', 'archived']];

        $schema = $enricher->apply($reflector, $schema);

        $this->assertSame(['type' => 'string', 'enum' => ['active', 'archived']], $schema);
    }
}
