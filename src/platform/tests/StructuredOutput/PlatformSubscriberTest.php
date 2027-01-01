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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Event\ResultEvent;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\MissingModelSupportException;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Metadata\Metadata;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\AI\Platform\StructuredOutput\ResponseFormatFactory;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\City;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\IgnoredOptionalConstructorArguments;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\IgnoredRequiredConstructorArgument;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\IgnoredUntypedConstructorArgument;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\MathReasoning;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\MathReasoningWithAttributes;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\PolymorphicType\Circle;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\PolymorphicType\Drawing;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\PolymorphicType\ListItemAge;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\PolymorphicType\ListItemName;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\PolymorphicType\ListOfPolymorphicTypesDto;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\SomeStructure;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\Step;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\Trip;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\UnionType\HumanReadableTimeUnion;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\UnionType\UnionTypeDto;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\UnionType\UnixTimestampUnion;
use Symfony\Component\Serializer\Attribute\SerializedName;

final class PlatformSubscriberTest extends TestCase
{
    public function testProcessInputWithOutputStructure()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));
        $event = new InvocationEvent(new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]), new MessageBag(), [
            'response_format' => SomeStructure::class,
        ]);

        $processor->processInput($event);

        $this->assertSame(['response_format' => ['some' => 'format']], $event->getOptions());
    }

    public function testProcessInputWithoutOutputStructure()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory());
        $event = new InvocationEvent(new Model('gpt-4'), new MessageBag());

        $processor->processInput($event);

        $this->assertSame([], $event->getOptions());
    }

    public function testWithResponseFormatForNonLlmModel()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory());

        $model = new Model('dalle-2');
        $event = new InvocationEvent($model, 'some input text', ['response_format' => 'url']);

        $processor->processInput($event);

        $this->assertSame(['response_format' => 'url'], $event->getOptions());
    }

    public function testProcessInputThrowsExceptionWhenLlmDoesNotSupportStructuredOutput()
    {
        $this->expectException(MissingModelSupportException::class);

        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory());

        $model = new Model('gpt-3');
        $event = new InvocationEvent($model, new MessageBag(), ['response_format' => SomeStructure::class]);

        $processor->processInput($event);
    }

    public function testProcessOutputWithResponseFormat()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));

        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);
        $invocationEvent = new InvocationEvent($model, new MessageBag(), ['response_format' => SomeStructure::class]);
        $processor->processInput($invocationEvent);

        $converter = new PlainConverter(new TextResult('{"some": "data"}'));
        $deferred = new DeferredResult($converter, new InMemoryRawResult());
        $resultEvent = new ResultEvent($model, $deferred, $invocationEvent->getOptions());

        $processor->processResult($resultEvent);

        $deferredResult = $resultEvent->getDeferredResult();
        $this->assertInstanceOf(ObjectResult::class, $deferredResult->getResult());
        $this->assertInstanceOf(SomeStructure::class, $deferredResult->asObject());
        $this->assertInstanceOf(Metadata::class, $deferredResult->getResult()->getMetadata());
        $this->assertSame('data', $deferredResult->asObject()->some);
    }

    public function testProcessOutputWithComplexResponseFormat()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));

        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);
        $options = ['response_format' => MathReasoning::class];
        $invocationEvent = new InvocationEvent($model, new MessageBag(), $options);
        $processor->processInput($invocationEvent);

        $converter = new PlainConverter(new TextResult(<<<JSON
            {
                "steps": [
                    {
                        "explanation": "We want to isolate the term with x. First, let's subtract 7 from both sides of the equation.",
                        "output": "8x + 7 - 7 = -23 - 7"
                    },
                    {
                        "explanation": "This simplifies to 8x = -30.",
                        "output": "8x = -30"
                    },
                    {
                        "explanation": "Next, to solve for x, we need to divide both sides of the equation by 8.",
                        "output": "x = -30 / 8"
                    },
                    {
                        "explanation": "Now we simplify -30 / 8 to its simplest form.",
                        "output": "x = -15 / 4"
                    },
                    {
                        "explanation": "Dividing both the numerator and the denominator by their greatest common divisor, we finalize our solution.",
                        "output": "x = -3.75"
                    }
                ],
                "finalAnswer": "x = -3.75",
                "result": -3.75
            }
            JSON));
        $deferred = new DeferredResult($converter, new InMemoryRawResult());
        $resultEvent = new ResultEvent($model, $deferred, $invocationEvent->getOptions());

        $processor->processResult($resultEvent);

        $deferredResult = $resultEvent->getDeferredResult();
        $this->assertInstanceOf(ObjectResult::class, $result = $deferredResult->getResult());
        /* @var MathReasoning $structure */
        $this->assertInstanceOf(MathReasoning::class, $structure = $deferredResult->asObject());
        $this->assertInstanceOf(Metadata::class, $result->getMetadata());
        $this->assertCount(5, $structure->steps);
        $this->assertInstanceOf(Step::class, $structure->steps[0]);
        $this->assertInstanceOf(Step::class, $structure->steps[1]);
        $this->assertInstanceOf(Step::class, $structure->steps[2]);
        $this->assertInstanceOf(Step::class, $structure->steps[3]);
        $this->assertInstanceOf(Step::class, $structure->steps[4]);
        $this->assertSame('x = -3.75', $structure->finalAnswer);
        $this->assertSame(-3.75, $structure->result);
    }

    public function testProcessOutputHonorsSerializerMetadata()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));

        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);
        $invocationEvent = new InvocationEvent($model, new MessageBag(), ['response_format' => MathReasoningWithAttributes::class]);
        $processor->processInput($invocationEvent);

        $converter = new PlainConverter(new TextResult('{"steps": [], "final_answer": "x = -3.75", "result": -3.75}'));
        $resultEvent = new ResultEvent($model, new DeferredResult($converter, new InMemoryRawResult()), $invocationEvent->getOptions());

        $processor->processResult($resultEvent);

        $structure = $resultEvent->getDeferredResult()->asObject();
        $this->assertInstanceOf(MathReasoningWithAttributes::class, $structure);
        $this->assertSame('x = -3.75', $structure->finalAnswer);
        $this->assertSame(0.0, $structure->result);
    }

    #[DataProvider('requiredConstructorArgumentProvider')]
    public function testProcessInputRejectsRequiredConstructorArgumentMissingInSchema(string $className)
    {
        $processor = new PlatformSubscriber();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The constructor argument "$total" of "%s" is required, but the response format has no "total" property to fill it', $className));

        $processor->processInput(new InvocationEvent(new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]), new MessageBag(), ['response_format' => $className]));
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function requiredConstructorArgumentProvider(): iterable
    {
        yield 'typed' => [IgnoredRequiredConstructorArgument::class];
        yield 'untyped' => [IgnoredUntypedConstructorArgument::class];
    }

    public function testProcessOutputWithOptionalConstructorArgumentsMissingInSchema()
    {
        $processor = new PlatformSubscriber();

        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);
        $invocationEvent = new InvocationEvent($model, new MessageBag(), ['response_format' => IgnoredOptionalConstructorArguments::class]);
        $processor->processInput($invocationEvent);

        $this->assertSame(['invoice_number'], $invocationEvent->getOptions()['response_format']['json_schema']['schema']['required']);

        $converter = new PlainConverter(new TextResult('{"invoice_number": "INV-1"}'));
        $resultEvent = new ResultEvent($model, new DeferredResult($converter, new InMemoryRawResult()), $invocationEvent->getOptions());
        $processor->processResult($resultEvent);

        $structure = $resultEvent->getDeferredResult()->asObject();
        $this->assertInstanceOf(IgnoredOptionalConstructorArguments::class, $structure);
        $this->assertSame('INV-1', $structure->number);
        $this->assertNull($structure->note);
        $this->assertNull($structure->metadata);
        $this->assertSame('EUR', $structure->currency);
    }

    public function testProcessOutputPopulatesObjectWithRequiredConstructorArgumentMissingInSchema()
    {
        $processor = new PlatformSubscriber();
        $object = new IgnoredRequiredConstructorArgument('INV-1', 12.5);

        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);
        $invocationEvent = new InvocationEvent($model, new MessageBag(), ['response_format' => $object]);
        $processor->processInput($invocationEvent);

        $converter = new PlainConverter(new TextResult('{"number": "INV-2"}'));
        $resultEvent = new ResultEvent($model, new DeferredResult($converter, new InMemoryRawResult()), $invocationEvent->getOptions());
        $processor->processResult($resultEvent);

        $this->assertSame($object, $resultEvent->getDeferredResult()->asObject());
        $this->assertSame('INV-2', $object->number);
        $this->assertSame(12.5, $object->total);
    }

    /**
     * @param class-string $expectedTimeStructure
     */
    #[DataProvider('unionTimeTypeProvider')]
    public function testProcessOutputWithUnionTypeResponseFormat(TextResult $result, string $expectedTimeStructure)
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));

        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);
        $options = ['response_format' => UnionTypeDto::class];
        $invocationEvent = new InvocationEvent($model, new MessageBag(), $options);
        $processor->processInput($invocationEvent);

        $converter = new PlainConverter($result);
        $deferred = new DeferredResult($converter, new InMemoryRawResult());
        $resultEvent = new ResultEvent($model, $deferred, $invocationEvent->getOptions());

        $processor->processResult($resultEvent);

        $this->assertInstanceOf(ObjectResult::class, $resultEvent->getDeferredResult()->getResult());
        /** @var UnionTypeDto $structure */
        $structure = $resultEvent->getDeferredResult()->asObject();
        $this->assertInstanceOf(UnionTypeDto::class, $structure);

        $this->assertInstanceOf($expectedTimeStructure, $structure->time);
    }

    public static function unionTimeTypeProvider(): array
    {
        $unixTimestampResult = new TextResult(<<<JSON
          {
            "time": {
                "timestamp": 2212121
              }
          }
        JSON);

        $humanReadableResult = new TextResult(<<<JSON
          {
            "time": {
                "readableTime": "2023-10-10T10:10:10+00:00"
              }
          }
        JSON);

        return [
            [$unixTimestampResult, UnixTimestampUnion::class],
            [$humanReadableResult, HumanReadableTimeUnion::class],
        ];
    }

    public function testProcessOutputWithCorrectPolymorphicTypesResponseFormat()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));

        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);
        $options = ['response_format' => ListOfPolymorphicTypesDto::class];
        $invocationEvent = new InvocationEvent($model, new MessageBag(), $options);
        $processor->processInput($invocationEvent);

        $converter = new PlainConverter(new TextResult(<<<JSON
            {
                "items": [
                    {
                        "type": "name",
                        "name": "John Doe"
                    },
                    {
                        "type": "age",
                        "age": 24
                    }
                ]
            }
            JSON));
        $deferred = new DeferredResult($converter, new InMemoryRawResult());
        $resultEvent = new ResultEvent($model, $deferred, $invocationEvent->getOptions());

        $processor->processResult($resultEvent);

        $this->assertInstanceOf(ObjectResult::class, $resultEvent->getDeferredResult()->getResult());

        /** @var ListOfPolymorphicTypesDto $structure */
        $structure = $resultEvent->getDeferredResult()->asObject();
        $this->assertInstanceOf(ListOfPolymorphicTypesDto::class, $structure);

        $this->assertCount(2, $structure->items);

        $nameItem = $structure->items[0];
        $ageItem = $structure->items[1];

        $this->assertInstanceOf(ListItemName::class, $nameItem);
        $this->assertInstanceOf(ListItemAge::class, $ageItem);

        $this->assertSame('John Doe', $nameItem->name);
        $this->assertSame(24, $ageItem->age);

        $this->assertSame('name', $nameItem->type);
        $this->assertSame('age', $ageItem->type);
    }

    /**
     * @param non-empty-string $responseFormat
     */
    #[TestWith(['json', 'Hello there'])]
    #[TestWith(['text', 'Hello there'])]
    #[TestWith(['json', '{"some": "data"}'])]
    public function testProcessOutputKeepsTextOfPlainResponseFormat(string $responseFormat, string $text)
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory());

        $model = new Model('whisper-1');
        $invocationEvent = new InvocationEvent($model, 'some audio', ['response_format' => $responseFormat]);
        $processor->processInput($invocationEvent);

        $deferred = new DeferredResult(new PlainConverter(new TextResult($text)), new InMemoryRawResult());
        $resultEvent = new ResultEvent($model, $deferred, $invocationEvent->getOptions());
        $processor->processResult($resultEvent);

        $this->assertSame($text, $resultEvent->getDeferredResult()->asText());
    }

    public function testProcessOutputWithoutResponseFormat()
    {
        $resultFormatFactory = new ConfigurableResponseFormatFactory();
        $processor = new PlatformSubscriber($resultFormatFactory);

        $converter = new PlainConverter($result = new TextResult('{"some": "data"}'));
        $deferred = new DeferredResult($converter, new InMemoryRawResult());
        $event = new ResultEvent(new Model('gpt4', [Capability::OUTPUT_STRUCTURED]), $deferred);

        $processor->processResult($event);

        $this->assertSame($result, $event->getDeferredResult()->getResult());
    }

    public function testProcessInputWithObjectInstance()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));
        $city = new City(name: 'Berlin');
        $event = new InvocationEvent(new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]), new MessageBag(), [
            'response_format' => $city,
        ]);

        $processor->processInput($event);

        $this->assertSame(['response_format' => ['some' => 'format']], $event->getOptions());
    }

    public function testProcessOutputWithObjectInstance()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));

        $city = new City(name: 'Berlin');
        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);
        $invocationEvent = new InvocationEvent($model, new MessageBag(), ['response_format' => $city]);
        $processor->processInput($invocationEvent);

        $converter = new PlainConverter(new TextResult('{"name": "Berlin", "population": 3500000, "country": "Germany", "mayor": "Kai Wegner"}'));
        $deferred = new DeferredResult($converter, new InMemoryRawResult());
        $resultEvent = new ResultEvent($model, $deferred, $invocationEvent->getOptions());

        $processor->processResult($resultEvent);

        $deferredResult = $resultEvent->getDeferredResult();
        $this->assertInstanceOf(ObjectResult::class, $deferredResult->getResult());
        $result = $deferredResult->asObject();
        $this->assertInstanceOf(City::class, $result);
        $this->assertSame($city, $result);
        $this->assertSame('Berlin', $result->name);
        $this->assertSame(3500000, $result->population);
        $this->assertSame('Germany', $result->country);
        $this->assertSame('Kai Wegner', $result->mayor);
    }

    public function testObjectInstancePreservesExistingValues()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));

        $city = new City(name: 'Berlin', country: 'Germany');
        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);
        $invocationEvent = new InvocationEvent($model, new MessageBag(), ['response_format' => $city]);
        $processor->processInput($invocationEvent);

        $converter = new PlainConverter(new TextResult('{"population": 3500000, "mayor": "Kai Wegner"}'));
        $deferred = new DeferredResult($converter, new InMemoryRawResult());
        $resultEvent = new ResultEvent($model, $deferred, $invocationEvent->getOptions());

        $processor->processResult($resultEvent);

        /** @var City $result */
        $result = $resultEvent->getDeferredResult()->asObject();
        $this->assertSame($city, $result);
        $this->assertSame('Berlin', $result->name);
        $this->assertSame('Germany', $result->country);
        $this->assertSame(3500000, $result->population);
        $this->assertSame('Kai Wegner', $result->mayor);
    }

    public function testMissingPropertiesOnlyNarrowsTheSchemaToTheInstance()
    {
        $processor = new PlatformSubscriber(new ResponseFormatFactory());
        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);

        $city = new City('Berlin');
        $invocationEvent = new InvocationEvent($model, new MessageBag(), [
            'response_format' => $city,
            'missing_properties_only' => true,
        ]);
        $processor->processInput($invocationEvent);

        $options = $invocationEvent->getOptions();
        $this->assertSame(['response_format'], array_keys($options));
        $this->assertSame('City', $options['response_format']['json_schema']['name']);
        $this->assertSame(['population', 'country', 'mayor'], array_keys($options['response_format']['json_schema']['schema']['properties']));

        $converter = new PlainConverter(new TextResult('{"population": 3500000, "country": "Germany", "mayor": "Kai Wegner"}'));
        $resultEvent = new ResultEvent($model, new DeferredResult($converter, new InMemoryRawResult()), $options);
        $processor->processResult($resultEvent);

        $this->assertSame($city, $resultEvent->getDeferredResult()->asObject());
        $this->assertSame('Berlin', $city->name);
        $this->assertSame(3500000, $city->population);
    }

    public function testMissingPropertiesOnlyPopulatesNestedObjectsInPlace()
    {
        $processor = new PlatformSubscriber(new ResponseFormatFactory());
        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);

        $berlin = new City('Berlin');
        $trip = new Trip(null, $berlin);
        $invocationEvent = new InvocationEvent($model, new MessageBag(), [
            'response_format' => $trip,
            'missing_properties_only' => true,
        ]);
        $processor->processInput($invocationEvent);

        $converter = new PlainConverter(new TextResult('{"title": "City trip", "destination": {"population": 3500000}}'));
        $resultEvent = new ResultEvent($model, new DeferredResult($converter, new InMemoryRawResult()), $invocationEvent->getOptions());
        $processor->processResult($resultEvent);

        $this->assertSame($trip, $resultEvent->getDeferredResult()->asObject());
        $this->assertSame('City trip', $trip->title);
        $this->assertSame($berlin, $trip->destination);
        $this->assertSame('Berlin', $berlin->name);
        $this->assertSame(3500000, $berlin->population);
    }

    public function testMissingPropertiesOnlyKeepsGivenValuesTheModelAnswersAnyway()
    {
        $processor = new PlatformSubscriber(new ResponseFormatFactory());
        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);

        $berlin = new City('Berlin');
        $trip = new Trip('City trip', $berlin);
        $invocationEvent = new InvocationEvent($model, new MessageBag(), [
            'response_format' => $trip,
            'missing_properties_only' => true,
        ]);
        $processor->processInput($invocationEvent);

        $converter = new PlainConverter(new TextResult('{"title": "Overwritten", "destination": {"name": "Paris", "population": 3500000}}'));
        $resultEvent = new ResultEvent($model, new DeferredResult($converter, new InMemoryRawResult()), $invocationEvent->getOptions());
        $processor->processResult($resultEvent);

        $resultEvent->getDeferredResult()->asObject();

        $this->assertSame('City trip', $trip->title);
        $this->assertSame('Berlin', $berlin->name);
        $this->assertSame(3500000, $berlin->population);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[TestWith([['missing_properties_only' => true]])]
    #[TestWith([['response_format' => City::class, 'missing_properties_only' => true]])]
    #[TestWith([['response_format' => 'url', 'missing_properties_only' => true]])]
    #[TestWith([['response_format' => ['type' => 'json_schema'], 'missing_properties_only' => true]])]
    public function testMissingPropertiesOnlyRequiresAnInstanceAsResponseFormat(array $options)
    {
        $processor = new PlatformSubscriber(new ResponseFormatFactory());
        $event = new InvocationEvent(new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]), new MessageBag(), $options);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "missing_properties_only" option requires the "response_format" option to be the instance to populate.');

        $processor->processInput($event);
    }

    public function testMissingPropertiesOnlyThrowsWhenNothingIsMissing()
    {
        $processor = new PlatformSubscriber(new ResponseFormatFactory());
        $event = new InvocationEvent(new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]), new MessageBag(), [
            'response_format' => new City('Berlin', 3500000, 'Germany', 'Kai Wegner'),
            'missing_properties_only' => true,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The given "%s" instance has no missing properties left to describe.', City::class));

        $processor->processInput($event);
    }

    public function testDisabledMissingPropertiesOnlyIsStrippedFromTheOptions()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));
        $event = new InvocationEvent(new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]), new MessageBag(), [
            'response_format' => new City('Berlin'),
            'missing_properties_only' => false,
        ]);

        $processor->processInput($event);

        $this->assertSame(['response_format' => ['some' => 'format']], $event->getOptions());
    }

    public function testMissingPropertiesOnlyWritesRenamedProperties()
    {
        $instance = new class {
            public ?string $name = 'Berlin';
            #[SerializedName('pop')]
            public ?int $population = null;
        };

        $this->populateMissingProperties($instance, '{"pop": 3500000, "name": "Paris"}');

        $this->assertSame('Berlin', $instance->name);
        $this->assertSame(3500000, $instance->population);
    }

    public function testMissingPropertiesOnlyPopulatesPolymorphicObjectsInPlace()
    {
        $circle = new Circle(2.0);
        $drawing = new Drawing('Logo', $circle);

        $this->populateMissingProperties($drawing, '{"shape": {"kind": "circle", "color": "red"}}');

        $this->assertSame($circle, $drawing->shape);
        $this->assertSame(2.0, $circle->radius);
        $this->assertSame('red', $circle->color);
    }

    public function testProcessInputAllowsStreamingWithStructuredOutput()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory());

        $city = new City(name: 'Berlin');
        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);
        $event = new InvocationEvent($model, new MessageBag(), [
            'response_format' => $city,
            'stream' => true,
        ]);

        $processor->processInput($event);

        $options = $event->getOptions();
        $this->assertTrue($options['stream']);
        $this->assertNotSame($city, $options['response_format']);
        $this->assertIsArray($options['response_format']);
    }

    public function testProcessInputIgnoresNonObjectNonClassString()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory());

        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);
        $event = new InvocationEvent($model, new MessageBag(), [
            'response_format' => 'invalid-class-name',
        ]);

        $processor->processInput($event);

        $this->assertSame(['response_format' => 'invalid-class-name'], $event->getOptions());
    }

    public function testProcessInputIgnoresNonObjectInvalidClass()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory());

        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);
        $event = new InvocationEvent($model, new MessageBag(), [
            'response_format' => 'App\\Dto\\NonExistentClass',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The response format class "App\\Dto\\NonExistentClass" does not exist.');

        $processor->processInput($event);
    }

    public function testProcessInputIgnoresNonStructuredOutputResponseFormats()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory());

        $model = new Model('dalle-2');
        $event = new InvocationEvent($model, new MessageBag(), [
            'response_format' => 'url',
        ]);

        $processor->processInput($event);

        $this->assertSame(['response_format' => 'url'], $event->getOptions());
    }

    public function testObjectToPopulateIsNotReusedForFollowingInvocation()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));

        $city1 = new City(name: 'Berlin');
        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);
        $invocationEvent1 = new InvocationEvent($model, new MessageBag(), ['response_format' => $city1]);
        $processor->processInput($invocationEvent1);

        $converter = new PlainConverter(new TextResult('{"name": "Berlin", "population": 3500000}'));
        $deferred = new DeferredResult($converter, new InMemoryRawResult());
        $resultEvent1 = new ResultEvent($model, $deferred, $invocationEvent1->getOptions());
        $processor->processResult($resultEvent1);

        $invocationEvent2 = new InvocationEvent($model, new MessageBag(), ['response_format' => City::class]);
        $processor->processInput($invocationEvent2);

        $converter2 = new PlainConverter(new TextResult('{"name": "Paris", "population": 2161000}'));
        $deferred2 = new DeferredResult($converter2, new InMemoryRawResult());
        $resultEvent2 = new ResultEvent($model, $deferred2, $invocationEvent2->getOptions());
        $processor->processResult($resultEvent2);

        $result2 = $resultEvent2->getDeferredResult()->asObject();

        $this->assertInstanceOf(City::class, $result2);
        $this->assertNotSame($city1, $result2);
        $this->assertSame('Paris', $result2->name);
    }

    public function testMultipleObjectInstancesInSequenceAreHandledCorrectly()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));

        $city1 = new City(name: 'Berlin');
        $city2 = new City(name: 'Paris');

        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);

        // First invocation
        $invocationEvent1 = new InvocationEvent($model, new MessageBag(), ['response_format' => $city1]);
        $processor->processInput($invocationEvent1);
        $this->assertSame(['response_format' => ['some' => 'format']], $invocationEvent1->getOptions());

        $converter1 = new PlainConverter(new TextResult('{"name": "Berlin", "population": 3500000}'));
        $deferred1 = new DeferredResult($converter1, new InMemoryRawResult());
        $resultEvent1 = new ResultEvent($model, $deferred1, $invocationEvent1->getOptions());
        $processor->processResult($resultEvent1);

        $result1 = $resultEvent1->getDeferredResult()->asObject();
        $this->assertSame($city1, $result1);

        // Second invocation with different object
        $invocationEvent2 = new InvocationEvent($model, new MessageBag(), ['response_format' => $city2]);
        $processor->processInput($invocationEvent2);

        $converter2 = new PlainConverter(new TextResult('{"name": "Paris", "population": 2161000}'));
        $deferred2 = new DeferredResult($converter2, new InMemoryRawResult());
        $resultEvent2 = new ResultEvent($model, $deferred2, $invocationEvent2->getOptions());
        $processor->processResult($resultEvent2);

        $result2 = $resultEvent2->getDeferredResult()->asObject();
        $this->assertSame($city2, $result2);

        $this->assertSame('Berlin', $city1->name);
        $this->assertSame(3500000, $city1->population);
        $this->assertSame('Paris', $city2->name);
        $this->assertSame(2161000, $city2->population);
    }

    public function testOutputTypeIsNotReusedForFollowingInvocationWithRawResponseFormat()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));
        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);

        $invocationEvent1 = new InvocationEvent($model, new MessageBag(), ['response_format' => SomeStructure::class]);
        $processor->processInput($invocationEvent1);

        $converter1 = new PlainConverter(new TextResult('{"some": "data"}'));
        $deferred1 = new DeferredResult($converter1, new InMemoryRawResult());
        $resultEvent1 = new ResultEvent($model, $deferred1, $invocationEvent1->getOptions());
        $processor->processResult($resultEvent1);

        // A raw JSON schema is passed through untouched by processInput(), so no output type is set.
        $rawResponseFormat = ['type' => 'json_schema', 'json_schema' => ['name' => 'city', 'schema' => ['type' => 'object']]];
        $invocationEvent2 = new InvocationEvent($model, new MessageBag(), ['response_format' => $rawResponseFormat]);
        $processor->processInput($invocationEvent2);

        $this->assertSame(['response_format' => $rawResponseFormat], $invocationEvent2->getOptions());

        $converter2 = new PlainConverter(new TextResult('{"name": "Paris"}'));
        $deferred2 = new DeferredResult($converter2, new InMemoryRawResult());
        $resultEvent2 = new ResultEvent($model, $deferred2, $invocationEvent2->getOptions());
        $processor->processResult($resultEvent2);

        $this->assertSame(['name' => 'Paris'], $resultEvent2->getDeferredResult()->getResult()->getContent());
    }

    public function testOutputTypeIsNotReusedForFollowingInvocationWithNonClassStringResponseFormat()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));
        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);

        $invocationEvent1 = new InvocationEvent($model, new MessageBag(), ['response_format' => SomeStructure::class]);
        $processor->processInput($invocationEvent1);

        $converter1 = new PlainConverter(new TextResult('{"some": "data"}'));
        $deferred1 = new DeferredResult($converter1, new InMemoryRawResult());
        $resultEvent1 = new ResultEvent($model, $deferred1, $invocationEvent1->getOptions());
        $processor->processResult($resultEvent1);

        $invocationEvent2 = new InvocationEvent($model, new MessageBag(), ['response_format' => 'json_object']);
        $processor->processInput($invocationEvent2);

        $this->assertSame(['response_format' => 'json_object'], $invocationEvent2->getOptions());

        $converter2 = new PlainConverter(new TextResult('{"name": "Paris"}'));
        $deferred2 = new DeferredResult($converter2, new InMemoryRawResult());
        $resultEvent2 = new ResultEvent($model, $deferred2, $invocationEvent2->getOptions());
        $processor->processResult($resultEvent2);

        $this->assertSame('{"name": "Paris"}', $resultEvent2->getDeferredResult()->getResult()->getContent());
    }

    public function testInvocationWithoutResultEventDoesNotLeakStateIntoFollowingInvocation()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));
        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);

        // The provider call fails, so this invocation never reaches processResult().
        $city = new City(name: 'Berlin');
        $invocationEvent1 = new InvocationEvent($model, new MessageBag(), ['response_format' => $city]);
        $processor->processInput($invocationEvent1);

        $rawResponseFormat = ['type' => 'json_schema', 'json_schema' => ['name' => 'city', 'schema' => ['type' => 'object']]];
        $invocationEvent2 = new InvocationEvent($model, new MessageBag(), ['response_format' => $rawResponseFormat]);
        $processor->processInput($invocationEvent2);

        $converter2 = new PlainConverter(new TextResult('{"name": "Paris", "population": 2161000}'));
        $deferred2 = new DeferredResult($converter2, new InMemoryRawResult());
        $resultEvent2 = new ResultEvent($model, $deferred2, $invocationEvent2->getOptions());
        $processor->processResult($resultEvent2);

        $this->assertSame(['name' => 'Paris', 'population' => 2161000], $resultEvent2->getDeferredResult()->getResult()->getContent());
        $this->assertSame('Berlin', $city->name);
        $this->assertNull($city->population);
    }

    public function testInvocationFailingInProcessInputDoesNotLeakStateIntoFollowingInvocation()
    {
        $processor = new PlatformSubscriber(new ConfigurableResponseFormatFactory(['some' => 'format']));
        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);

        $invocationEvent1 = new InvocationEvent($model, new MessageBag(), ['response_format' => SomeStructure::class]);
        $processor->processInput($invocationEvent1);

        $converter1 = new PlainConverter(new TextResult('{"some": "data"}'));
        $deferred1 = new DeferredResult($converter1, new InMemoryRawResult());
        $resultEvent1 = new ResultEvent($model, $deferred1, $invocationEvent1->getOptions());
        $processor->processResult($resultEvent1);

        // processInput() stores the object to populate before it rejects the unsupported model.
        $city = new City(name: 'Berlin');
        $unsupportedModel = new Model('gpt-3');
        $invocationEvent2 = new InvocationEvent($unsupportedModel, new MessageBag(), ['response_format' => $city]);

        try {
            $processor->processInput($invocationEvent2);
            $this->fail(\sprintf('Expected "%s" to be thrown.', MissingModelSupportException::class));
        } catch (MissingModelSupportException) {
        }

        // A class, not a raw schema: the object to populate is only consulted once an output
        // type is set, so a leaked one would be deserialized into here.
        $invocationEvent3 = new InvocationEvent($model, new MessageBag(), ['response_format' => City::class]);
        $processor->processInput($invocationEvent3);

        $converter3 = new PlainConverter(new TextResult('{"name": "Paris", "population": 2161000}'));
        $deferred3 = new DeferredResult($converter3, new InMemoryRawResult());
        $resultEvent3 = new ResultEvent($model, $deferred3, $invocationEvent3->getOptions());
        $processor->processResult($resultEvent3);

        $this->assertNotSame($city, $resultEvent3->getDeferredResult()->asObject());
        $this->assertSame('Berlin', $city->name);
        $this->assertNull($city->population);
    }

    private function populateMissingProperties(object $instance, string $answer): void
    {
        $processor = new PlatformSubscriber();
        $model = new Model('gpt-4', [Capability::OUTPUT_STRUCTURED]);

        $invocationEvent = new InvocationEvent($model, new MessageBag(), ['response_format' => $instance, 'missing_properties_only' => true]);
        $processor->processInput($invocationEvent);

        $resultEvent = new ResultEvent($model, new DeferredResult(new PlainConverter(new TextResult($answer)), new InMemoryRawResult()), $invocationEvent->getOptions());
        $processor->processResult($resultEvent);

        $this->assertSame($instance, $resultEvent->getDeferredResult()->asObject());
    }
}
