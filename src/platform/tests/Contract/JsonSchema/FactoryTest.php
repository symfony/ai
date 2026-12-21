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
use Symfony\AI\Agent\Tests\Fixtures\Tool\ToolNoParams;
use Symfony\AI\Agent\Tests\Fixtures\Tool\ToolOptionalParam;
use Symfony\AI\Agent\Tests\Fixtures\Tool\ToolRequiredParams;
use Symfony\AI\Agent\Tests\Fixtures\Tool\ToolWithBackedEnums;
use Symfony\AI\Agent\Tests\Fixtures\Tool\ToolWithObjectAccessors;
use Symfony\AI\Agent\Tests\Fixtures\Tool\ToolWithToolParameterAttribute;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;
use Symfony\AI\Platform\Tests\Fixtures\JsonSchema\Category;
use Symfony\AI\Platform\Tests\Fixtures\JsonSchema\CollectionShapesDto;
use Symfony\AI\Platform\Tests\Fixtures\JsonSchema\CollectionShapesTool;
use Symfony\AI\Platform\Tests\Fixtures\JsonSchema\ConstrainedMapsDto;
use Symfony\AI\Platform\Tests\Fixtures\JsonSchema\ConstraintOverridesValidatorDto;
use Symfony\AI\Platform\Tests\Fixtures\JsonSchema\NullabilityConstraintsDto;
use Symfony\AI\Platform\Tests\Fixtures\JsonSchema\OptionalParametersTool;
use Symfony\AI\Platform\Tests\Fixtures\JsonSchema\VariadicTool;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\ContextDateDto;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\ExampleBackedEnum;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\ExampleDto;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\GroupedDto;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\MathReasoning;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\MathReasoningWithAttributes;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\MetadataDto;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\PolymorphicType\ListOfPolymorphicTypesDto;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\SchemaAttributeValuesDto;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\SerializedNameOrder;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\SerializedPathDto;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\Step;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\UnionType\UnionTypeDto;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\User;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\UserWithConstructor;
use Symfony\Component\Validator\Constraints as Assert;

final class FactoryTest extends TestCase
{
    private const PERSON_SHAPE = [
        'type' => 'object',
        'properties' => [
            'age' => ['type' => 'integer'],
            'name' => ['type' => 'string'],
        ],
        'required' => ['name'],
        'additionalProperties' => false,
    ];
    private const STRING_MAP = ['type' => 'object', 'additionalProperties' => ['type' => 'string']];

    private Factory $factory;

    protected function setUp(): void
    {
        $this->factory = new Factory();
    }

    protected function tearDown(): void
    {
        unset($this->factory);
    }

    public function testBuildParametersDefinitionRequired()
    {
        $actual = $this->factory->buildParameters(ToolRequiredParams::class, 'bar');
        $expected = [
            'type' => 'object',
            'properties' => [
                'text' => [
                    'type' => 'string',
                    'description' => 'The text given to the tool',
                ],
                'number' => [
                    'type' => 'integer',
                    'description' => 'A number given to the tool',
                ],
            ],
            'required' => ['text', 'number'],
            'additionalProperties' => false,
        ];

        $this->assertSame($expected, $actual);
    }

    public function testBuildParametersDefinitionRequiredWithAdditionalToolParameterAttribute()
    {
        $actual = $this->factory->buildParameters(ToolWithToolParameterAttribute::class, '__invoke');
        $expected = [
            'type' => 'object',
            'properties' => [
                'animal' => [
                    'type' => 'string',
                    'description' => 'The animal given to the tool',
                    'enum' => ['dog', 'cat', 'bird'],
                ],
                'numberOfArticles' => [
                    'type' => 'integer',
                    'description' => 'The number of articles given to the tool',
                    'enum' => [42],
                ],
                'infoEmail' => [
                    'type' => 'string',
                    'description' => 'The info email given to the tool',
                    'enum' => ['info@example.de'],
                ],
                'locales' => [
                    'type' => 'string',
                    'description' => 'The locales given to the tool',
                    'enum' => [['de', 'en']],
                ],
                'text' => [
                    'type' => 'string',
                    'description' => 'The text given to the tool',
                    'pattern' => '^[a-zA-Z]+$',
                    'minLength' => 1,
                    'maxLength' => 10,
                ],
                'number' => [
                    'type' => 'integer',
                    'description' => 'The number given to the tool',
                    'minimum' => 1,
                    'maximum' => 10,
                    'exclusiveMinimum' => 1,
                    'exclusiveMaximum' => 10,
                    'multipleOf' => 2,
                ],
                'products' => [
                    'type' => 'array',
                    'description' => 'The products given to the tool',
                    'minItems' => 1,
                    'maxItems' => 10,
                    'uniqueItems' => true,
                ],
                'shippingAddress' => [
                    'type' => 'string',
                    'description' => 'The shipping address given to the tool',
                    'minProperties' => 1,
                    'maxProperties' => 10,
                ],
            ],
            'required' => [
                'animal',
                'numberOfArticles',
                'infoEmail',
                'locales',
                'text',
                'number',
                'products',
                'shippingAddress',
            ],
            'additionalProperties' => false,
        ];

        $this->assertSame($expected, $actual);
    }

    public function testBuildParametersDefinitionOptional()
    {
        $actual = $this->factory->buildParameters(ToolOptionalParam::class, 'bar');
        $expected = [
            'type' => 'object',
            'properties' => [
                'text' => [
                    'type' => 'string',
                    'description' => 'The text given to the tool',
                ],
                'number' => [
                    'type' => 'integer',
                    'description' => 'A number given to the tool',
                ],
            ],
            'required' => ['text'],
            'additionalProperties' => false,
        ];

        $this->assertSame($expected, $actual);
    }

    public function testBuildParametersDefinitionNone()
    {
        $actual = $this->factory->buildParameters(ToolNoParams::class, '__invoke');

        $this->assertNull($actual);
    }

    public function testBuildPropertiesForUserClass()
    {
        $expected = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'name' => [
                    'type' => 'string',
                    'description' => 'The name of the user in lowercase',
                ],
                'createdAt' => [
                    'type' => 'string',
                    'format' => 'date-time',
                ],
                'isActive' => ['type' => 'boolean'],
                'age' => ['type' => ['integer', 'null']],
            ],
            'required' => ['id', 'name', 'createdAt', 'isActive', 'age'],
            'additionalProperties' => false,
        ];

        $actual = $this->factory->buildProperties(User::class);

        $this->assertSame($expected, $actual);
    }

    public function testBuildPropertiesHonorsPromotedConstructorDefault()
    {
        $actual = $this->factory->buildProperties(UserWithConstructor::class);

        $this->assertNotNull($actual);
        $this->assertSame(['id', 'name', 'createdAt', 'isActive'], $actual['required']);
        $this->assertSame(['type' => ['integer', 'null']], $actual['properties']['age']);
    }

    public function testBuildPropertiesHonorsNonPromotedConstructorDefaults()
    {
        $dto = new class('continue') {
            public readonly ?string $task;
            public readonly ?string $artifactId;

            public function __construct(?string $task, ?string $artifactId = null)
            {
                $this->task = $task;
                $this->artifactId = $artifactId;
            }
        };

        $actual = $this->factory->buildProperties($dto::class);

        $this->assertNotNull($actual);
        $this->assertSame(['task'], $actual['required']);
        $this->assertSame(['type' => ['string', 'null']], $actual['properties']['artifactId']);
    }

    public function testBuildPropertiesAddsNullToTheEnumOfNullableProperties()
    {
        $dto = new class {
            public ?ExampleBackedEnum $priority = null;

            #[Assert\Choice(choices: ['low', 'high'])]
            public ?string $level = null;
        };

        $actual = $this->factory->buildProperties($dto::class);

        $this->assertNotNull($actual);
        $this->assertSame(['type' => ['integer', 'null'], 'enum' => [1, 5, null]], $actual['properties']['priority']);
        $this->assertSame(['type' => ['string', 'null'], 'enum' => ['low', 'high', null]], $actual['properties']['level']);
    }

    public function testBuildPropertiesWithOnlyOptionalFieldsRejectsUnknownProperties()
    {
        $dto = new class {
            public function __construct(public readonly ?string $artifactId = null)
            {
            }
        };

        $actual = $this->factory->buildProperties($dto::class);

        $this->assertNotNull($actual);
        $this->assertArrayNotHasKey('required', $actual);
        $this->assertFalse($actual['additionalProperties']);
    }

    public function testBuildPropertiesForMathReasoningClass()
    {
        $expected = [
            'type' => 'object',
            'properties' => [
                'steps' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'explanation' => ['type' => 'string'],
                            'output' => ['type' => 'string'],
                        ],
                        'required' => ['explanation', 'output'],
                        'additionalProperties' => false,
                    ],
                ],
                'finalAnswer' => ['type' => 'string'],
                'result' => ['type' => 'number'],
            ],
            'required' => ['steps', 'finalAnswer', 'result'],
            'additionalProperties' => false,
        ];

        $actual = $this->factory->buildProperties(MathReasoning::class);

        $this->assertSame($expected, $actual);
    }

    public function testBuildPropertiesForListOfPolymorphicTypesDto()
    {
        $expected = [
            'type' => 'object',
            'properties' => [
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'anyOf' => [
                            [
                                'type' => 'object',
                                'properties' => [
                                    'name' => ['type' => 'string'],
                                    'type' => [
                                        'type' => 'string',
                                        'pattern' => '^name$',
                                        'enum' => ['name'],
                                    ],
                                ],
                                'required' => [
                                    'name',
                                    'type',
                                ],
                                'additionalProperties' => false,
                            ],
                            [
                                'type' => 'object',
                                'properties' => [
                                    'age' => ['type' => 'integer'],
                                    'type' => [
                                        'type' => 'string',
                                        'pattern' => '^age$',
                                        'enum' => ['age'],
                                    ],
                                ],
                                'required' => [
                                    'age',
                                    'type',
                                ],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                ],
            ],
            'required' => ['items'],
            'additionalProperties' => false,
        ];

        $actual = $this->factory->buildProperties(ListOfPolymorphicTypesDto::class);

        $this->assertSame($expected, $actual);
        $this->assertSame($expected['type'], $actual['type']);
        $this->assertSame($expected['required'], $actual['required']);
    }

    public function testBuildPropertiesForMapOfMixedValues()
    {
        $actual = $this->factory->buildProperties(MetadataDto::class);

        $this->assertSame(['type' => 'object'], $actual['properties']['metadata']);
        $this->assertSame('{"type":"object"}', json_encode($actual['properties']['metadata']));
    }

    public function testBuildPropertiesDescribesMixedAsAnyValue()
    {
        $actual = $this->factory->buildProperties(CollectionShapesDto::class);

        $this->assertEquals(new \ArrayObject(), $actual['properties']['any']);
        $this->assertSame('{}', json_encode($actual['properties']['any']));
    }

    public function testBuildParametersDescribesMixedAsAnyValue()
    {
        $actual = $this->factory->buildParameters(CollectionShapesTool::class, '__invoke');

        $this->assertEquals(new \ArrayObject(), $actual['properties']['any']);
        $this->assertSame('{}', json_encode($actual['properties']['any']));
    }

    public function testBuildPropertiesAppliesValidatorConstraintsToMaps()
    {
        $actual = $this->factory->buildProperties(ConstrainedMapsDto::class);

        $this->assertSame([
            'type' => 'object',
            'additionalProperties' => ['type' => 'string', 'maxLength' => 5],
            'minProperties' => 1,
            'maxProperties' => 3,
        ], $actual['properties']['labels']);
        $this->assertSame([
            'type' => ['object', 'null'],
            'additionalProperties' => ['type' => 'integer', 'exclusiveMinimum' => 0],
        ], $actual['properties']['counts']);
        $this->assertSame([
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string']],
            'required' => ['name'],
            'additionalProperties' => false,
            'maxProperties' => 2,
        ], $actual['properties']['person']);
    }

    public function testBuildPropertiesForCollectionShapes()
    {
        $actual = $this->factory->buildProperties(CollectionShapesDto::class);

        $this->assertSame(self::PERSON_SHAPE, $actual['properties']['person']);
        $this->assertSame(self::STRING_MAP, $actual['properties']['labels']);
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $actual['properties']['byIndex']);
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $actual['properties']['tags']);
        $this->assertSame(['type' => 'array'], $actual['properties']['plain']);
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $actual['properties']['items']);
    }

    public function testBuildParametersForCollectionShapes()
    {
        $actual = $this->factory->buildParameters(CollectionShapesTool::class, '__invoke');

        $this->assertSame(self::PERSON_SHAPE, $actual['properties']['person']);
        $this->assertSame(self::STRING_MAP, $actual['properties']['labels']);
    }

    public function testBuildPropertiesForSelfReferencingClass()
    {
        $expected = [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
                'parent' => ['anyOf' => [['$ref' => '#/$defs/Category-closed_input'], ['type' => 'null']]],
            ],
            'required' => ['name'],
            'additionalProperties' => false,
        ];

        $actual = $this->factory->buildProperties(Category::class);

        $this->assertSame([...$expected, '$defs' => ['Category-closed_input' => $expected]], $actual);
    }

    public function testBuildParametersForSelfReferencingClass()
    {
        $category = [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
                'parent' => ['anyOf' => [['$ref' => '#/$defs/Category-closed_input'], ['type' => 'null']]],
            ],
            'required' => ['name'],
            'additionalProperties' => false,
        ];

        $actual = $this->factory->buildParameters(CollectionShapesTool::class, '__invoke');

        $this->assertSame($category, $actual['properties']['category']);
        $this->assertSame(['type' => 'array', 'items' => $category], $actual['properties']['categories']);
        $this->assertSame(['Category-closed_input' => $category], $actual['$defs']);
    }

    public function testBuildParametersDescribesVariadicParameterByItsItemSchema()
    {
        $this->assertSame([
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'description' => 'the search query'],
                'tags' => ['type' => 'string', 'description' => 'the tags to filter by'],
            ],
            'required' => ['query'],
            'additionalProperties' => false,
        ], $this->factory->buildParameters(VariadicTool::class, '__invoke'));
    }

    public function testBuildParametersLeavesOutAnEmptyRequiredList()
    {
        $this->assertSame([
            'type' => 'object',
            'properties' => [
                'limit' => ['type' => 'integer'],
            ],
            'additionalProperties' => false,
        ], $this->factory->buildParameters(OptionalParametersTool::class, '__invoke'));
    }

    public function testBuildPropertiesForUnionTypeDto()
    {
        $expected = [
            'type' => 'object',
            'properties' => [
                'time' => [
                    'anyOf' => [
                        [
                            'type' => 'object',
                            'properties' => [
                                'readableTime' => ['type' => 'string'],
                            ],
                            'required' => ['readableTime'],
                            'additionalProperties' => false,
                        ],
                        [
                            'type' => 'object',
                            'properties' => [
                                'timestamp' => ['type' => 'integer'],
                            ],
                            'required' => ['timestamp'],
                            'additionalProperties' => false,
                        ],
                        [
                            'type' => 'null',
                        ],
                    ],
                ],
            ],
            'required' => ['time'],
            'additionalProperties' => false,
        ];

        $actual = $this->factory->buildProperties(UnionTypeDto::class);

        $this->assertSame($expected, $actual);
        $this->assertSame($expected['type'], $actual['type']);
        $this->assertSame($expected['required'], $actual['required']);
    }

    public function testBuildPropertiesForStepClass()
    {
        $expected = [
            'type' => 'object',
            'properties' => [
                'explanation' => ['type' => 'string'],
                'output' => ['type' => 'string'],
            ],
            'required' => ['explanation', 'output'],
            'additionalProperties' => false,
        ];

        $actual = $this->factory->buildProperties(Step::class);

        $this->assertSame($expected, $actual);
    }

    public function testBuildPropertiesUsesSerializerMetadata()
    {
        $actual = $this->factory->buildProperties(MathReasoningWithAttributes::class);

        $this->assertSame(['steps', 'final_answer'], array_keys($actual['properties']));
        $this->assertSame(['steps', 'final_answer'], $actual['required']);
    }

    public function testBuildPropertiesUsesSerializedNamesInNestedSchemas()
    {
        $actual = $this->factory->buildProperties(SerializedNameOrder::class);

        $this->assertSame(['main_item', 'items'], array_keys($actual['properties']));
        $this->assertSame(['serving_size'], array_keys($actual['properties']['main_item']['properties']));
        $this->assertSame(['serving_size'], array_keys($actual['properties']['items']['items']['properties']));
    }

    public function testBuildPropertiesNestsSerializedPath()
    {
        $actual = $this->factory->buildProperties(SerializedPathDto::class);

        $this->assertSame(['meta', 'title'], array_keys($actual['properties']));
        $this->assertSame(['author'], array_keys($actual['properties']['meta']['properties']));
    }

    public function testBuildPropertiesOmitsDateTimeFormatForCustomContextFormat()
    {
        $actual = $this->factory->buildProperties(ContextDateDto::class);

        $this->assertSame(['type' => 'string'], $actual['properties']['date']);
    }

    public function testBuildPropertiesForExampleDto()
    {
        $expected = [
            'type' => 'object',
            'properties' => [
                'name' => [
                    'type' => 'string',
                ],
                'taxRate' => [
                    'type' => 'integer',
                    'enum' => [7, 19],
                ],
                'category' => [
                    'type' => ['string', 'null'],
                    'enum' => ['Foo', 'Bar', null],
                ],
                'quantity' => [
                    'type' => ['string', 'null'],
                    'description' => 'The quantity of the ingredient',
                    'examples' => ['2 cups'],
                ],
            ],
            'required' => ['name', 'taxRate', 'category'],
            'additionalProperties' => false,
        ];

        $actual = $this->factory->buildProperties(ExampleDto::class);

        $this->assertSame($expected, $actual);
    }

    public function testJsonSchemaConstraintOverridesValidatorConstraints()
    {
        $actual = $this->factory->buildProperties(ConstraintOverridesValidatorDto::class);

        $this->assertSame(['type' => 'string', 'maxLength' => 5], $actual['properties']['name']);
        $this->assertSame(['type' => 'string', 'enum' => ['low', 'normal']], $actual['properties']['priority']);
    }

    public function testBuildPropertiesAttributeValuesWin()
    {
        $expected = [
            'type' => 'object',
            'properties' => [
                'name' => [
                    'type' => 'string',
                    'description' => 'This is the attribute description.',
                    'examples' => ['Attribute example'],
                ],
            ],
            'required' => ['name'],
            'additionalProperties' => false,
        ];

        $actual = $this->factory->buildProperties(SchemaAttributeValuesDto::class);

        $this->assertSame($expected, $actual);
    }

    public function testBuildParametersWithBackedEnums()
    {
        $actual = $this->factory->buildParameters(ToolWithBackedEnums::class, '__invoke');
        $expected = [
            'type' => 'object',
            'properties' => [
                'searchTerms' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'The search terms',
                ],
                'mode' => [
                    'type' => 'string',
                    'enum' => ['and', 'or', 'not'],
                    'description' => 'The search mode',
                ],
                'priority' => [
                    'type' => 'integer',
                    'enum' => [1, 5, 10],
                    'description' => 'The search priority',
                ],
                'fallback' => [
                    'type' => ['string', 'null'],
                    'enum' => ['and', 'or', 'not', null],
                    'description' => 'Optional fallback mode',
                ],
            ],
            'required' => ['searchTerms', 'mode', 'priority'],
            'additionalProperties' => false,
        ];

        $this->assertSame($expected, $actual);
    }

    public function testBuildParametersWithObjectAccessors()
    {
        $actual = $this->factory->buildParameters(ToolWithObjectAccessors::class, '__invoke');
        $expected = [
            'type' => 'object',
            'properties' => [
                'object' => [
                    'type' => 'object',
                    'properties' => [
                        'value1' => [
                            'type' => 'integer',
                        ],
                        'value2' => [
                            'type' => 'number',
                        ],
                        'value3' => [
                            'type' => 'string',
                            'pattern' => '^foo$',
                        ],
                    ],
                    'required' => [
                        'value1',
                        'value2',
                        'value3',
                    ],
                    'additionalProperties' => false,
                ],
            ],
            'required' => ['object'],
            'additionalProperties' => false,
        ];

        $this->assertSame($expected, $actual);
    }

    public function testBuildPropertiesWithoutSerializerGroupsIncludesAllProperties()
    {
        $expected = [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
                'age' => ['type' => ['integer', 'null']],
                'slug' => ['type' => 'string'],
                'internal' => ['type' => 'string'],
            ],
            'required' => ['name', 'age', 'slug', 'internal'],
            'additionalProperties' => false,
        ];

        $actual = $this->factory->buildProperties(GroupedDto::class);

        $this->assertSame($expected, $actual);
    }

    public function testBuildPropertiesScopedToSerializerGroups()
    {
        $expected = [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
                'age' => ['type' => ['integer', 'null']],
            ],
            'required' => ['name', 'age'],
            'additionalProperties' => false,
        ];

        $actual = $this->factory->buildProperties(GroupedDto::class, ['serializer_groups' => ['write']]);

        $this->assertSame($expected, $actual);
    }

    public function testBuildPropertiesScopedToMultipleSerializerGroups()
    {
        $actual = $this->factory->buildProperties(GroupedDto::class, ['serializer_groups' => ['read', 'write']]);

        $this->assertSame(['name', 'age', 'slug'], array_keys($actual['properties']));
    }

    public function testBuildPropertiesWithNullabilityValidatorConstraints()
    {
        $expected = [
            'type' => 'object',
            'properties' => [
                'title' => [
                    'type' => 'string',
                    'minLength' => 1,
                ],
                'status' => [
                    'type' => 'integer',
                    'enum' => [1, 5],
                ],
                'note' => [
                    'type' => ['string', 'null'],
                    'minLength' => 1,
                ],
                'empty' => [
                    'type' => ['string', 'null'],
                    'maxLength' => 0,
                ],
            ],
            'required' => ['title', 'status'],
            'additionalProperties' => false,
        ];

        $this->assertSame($expected, $this->factory->buildProperties(NullabilityConstraintsDto::class));
    }
}
