<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cache\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Cache\ResultNormalizer;
use Symfony\AI\Platform\Bridge\Cache\Tests\Fixtures\Basket;
use Symfony\AI\Platform\Bridge\Cache\Tests\Fixtures\City;
use Symfony\AI\Platform\Contract\Normalizer\Result\ToolCallNormalizer;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\ChoiceResult;
use Symfony\AI\Platform\Result\CommentaryResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class ResultNormalizerTest extends TestCase
{
    private NormalizerInterface $normalizer;

    protected function setUp(): void
    {
        $resultNormalizer = new ResultNormalizer(new ObjectNormalizer());
        $toolCallNormalizer = new ToolCallNormalizer();

        $this->normalizer = new Serializer([$toolCallNormalizer, $resultNormalizer]);
    }

    public function testNormalizerSupport()
    {
        $result = $this->createMock(ResultInterface::class);

        $normalizer = new ResultNormalizer(new ObjectNormalizer());

        $this->assertFalse($normalizer->supportsNormalization(new \stdClass()));
        $this->assertTrue($normalizer->supportsNormalization($result));
        $this->assertFalse($normalizer->supportsDenormalization(null, \stdClass::class));
        $this->assertFalse($normalizer->supportsDenormalization(null, \stdClass::class, null, [ResultNormalizer::CACHE_ENTRY => true]));
        $this->assertFalse($normalizer->supportsDenormalization(null, ResultInterface::class));
        $this->assertTrue($normalizer->supportsDenormalization(null, ResultInterface::class, null, [ResultNormalizer::CACHE_ENTRY => true]));
        $this->assertSame([
            ResultInterface::class => false,
        ], $normalizer->getSupportedTypes(''));
    }

    public function testSerializerDenormalizesResultOnlyForCacheEntries()
    {
        $serializer = new Serializer([new ResultNormalizer(new ObjectNormalizer()), new ObjectNormalizer()], [new JsonEncoder()]);
        $json = json_encode(['class' => TextResult::class, 'payload' => 'foo']);

        $this->assertEquals(new TextResult('foo'), $serializer->deserialize($json, ResultInterface::class, 'json', [ResultNormalizer::CACHE_ENTRY => true]));

        $this->expectException(NotNormalizableValueException::class);
        $serializer->deserialize($json, ResultInterface::class, 'json');
    }

    public function testNormalizerCanDenormalizeObjectResultOfUserlandClass()
    {
        $resultNormalizer = new ResultNormalizer(new ObjectNormalizer());

        $this->assertEquals(new ObjectResult(new City('Paris')), $resultNormalizer->denormalize([
            'class' => ObjectResult::class,
            'payload' => ['type' => City::class, 'content' => ['name' => 'Paris']],
        ], ResultInterface::class));
    }

    #[DataProvider('provideUnsupportedObjectResultType')]
    public function testNormalizerCannotDenormalizeObjectResultOfUnsupportedType(string $type)
    {
        $resultNormalizer = new ResultNormalizer(new ObjectNormalizer());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Unsupported object result type: "%s".', $type));

        $resultNormalizer->denormalize([
            'class' => ObjectResult::class,
            'payload' => ['type' => $type, 'content' => []],
        ], ResultInterface::class);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnsupportedObjectResultType(): iterable
    {
        yield 'built-in class' => [\ArrayObject::class];
        yield 'unknown class' => ['App\\Unknown'];
    }

    public function testNormalizerRejectsObjectsThatCannotBeRestoredOnlyForCacheEntries()
    {
        $result = new ObjectResult((new Basket())->applyDiscount(10));

        $this->assertSame(Basket::class, $this->normalizer->normalize($result)['payload']['type']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The object of type "%s" cannot be restored from its normalized form.', Basket::class));

        $this->normalizer->normalize($result, null, [ResultNormalizer::CACHE_ENTRY => true]);
    }

    public function testNormalizerCannotNormalizeStreamResult()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('"%s" cannot be normalized.', StreamResult::class));
        $this->expectExceptionCode(0);
        $this->normalizer->normalize(new StreamResult((static fn (): \Generator => yield from [])()));
    }

    /**
     * @param array{
     *     class: string,
     *     payload: array<string, mixed>,
     * } $expectedOutput
     */
    #[DataProvider('provideResultForNormalization')]
    public function testNormalizerCanNormalize(ResultInterface $result, array $expectedOutput)
    {
        $this->assertSame($expectedOutput, $this->normalizer->normalize($result));
    }

    /**
     * @param array{
     *     class: string,
     *     payload: array<string, mixed>,
     * } $expectedOutput
     */
    #[DataProvider('provideResultForNormalization')]
    public function testNormalizerCanDenormalize(ResultInterface $result, array $expectedOutput)
    {
        $resultNormalizer = new ResultNormalizer(new ObjectNormalizer());

        $this->assertEquals($result, $resultNormalizer->denormalize($expectedOutput, ResultInterface::class));
    }

    public function testNormalizerCanDenormalizeTextResultCachedAsArrayWithoutSignatureAndPhase()
    {
        $resultNormalizer = new ResultNormalizer(new ObjectNormalizer());

        $this->assertEquals(new TextResult('foo'), $resultNormalizer->denormalize([
            'class' => TextResult::class,
            'payload' => ['content' => 'foo'],
        ], ResultInterface::class));
    }

    public static function provideResultForNormalization(): \Generator
    {
        yield BinaryResult::class => [
            new BinaryResult('foo'),
            [
                'class' => BinaryResult::class,
                'payload' => [
                    'asBase64' => base64_encode('foo'),
                    'mimeType' => null,
                ],
            ],
        ];
        yield ChoiceResult::class => [
            new ChoiceResult([
                new TextResult('foo'),
                new TextResult('bar'),
            ]),
            [
                'class' => ChoiceResult::class,
                'payload' => [
                    [
                        'class' => TextResult::class,
                        'payload' => 'foo',
                    ],
                    [
                        'class' => TextResult::class,
                        'payload' => 'bar',
                    ],
                ],
            ],
        ];
        yield MultiPartResult::class => [
            new MultiPartResult([
                new ThinkingResult('thinking…'),
                new TextResult('answer'),
            ]),
            [
                'class' => MultiPartResult::class,
                'payload' => [
                    [
                        'class' => ThinkingResult::class,
                        'payload' => ['content' => 'thinking…', 'signature' => null],
                    ],
                    [
                        'class' => TextResult::class,
                        'payload' => 'answer',
                    ],
                ],
            ],
        ];
        yield ThinkingResult::class => [
            new ThinkingResult('reasoning summary', 'sig_abc'),
            [
                'class' => ThinkingResult::class,
                'payload' => ['content' => 'reasoning summary', 'signature' => 'sig_abc'],
            ],
        ];
        yield CommentaryResult::class => [
            new MultiPartResult([
                new CommentaryResult('I will look up the weather.'),
                new ToolCallResult([new ToolCall('call-1', 'get_weather', ['city' => 'Paris'])]),
            ]),
            [
                'class' => MultiPartResult::class,
                'payload' => [
                    [
                        'class' => CommentaryResult::class,
                        'payload' => 'I will look up the weather.',
                    ],
                    [
                        'class' => ToolCallResult::class,
                        'payload' => [
                            [
                                'id' => 'call-1',
                                'type' => 'function',
                                'function' => [
                                    'name' => 'get_weather',
                                    'arguments' => '{"city":"Paris"}',
                                ],
                                'signature' => null,
                            ],
                        ],
                    ],
                ],
            ],
        ];
        yield ObjectResult::class.'-array' => [
            new ObjectResult([
                'foo' => 'bar',
            ]),
            [
                'class' => ObjectResult::class,
                'payload' => [
                    'type' => 'array',
                    'content' => [
                        'foo' => 'bar',
                    ],
                    'text' => null,
                ],
            ],
        ];
        yield ObjectResult::class.'-text' => [
            new ObjectResult(['foo' => 'bar'], '{"foo": "bar"}'),
            [
                'class' => ObjectResult::class,
                'payload' => [
                    'type' => 'array',
                    'content' => [
                        'foo' => 'bar',
                    ],
                    'text' => '{"foo": "bar"}',
                ],
            ],
        ];
        yield ObjectResult::class.'-object' => [
            new ObjectResult(new \stdClass()),
            [
                'class' => ObjectResult::class,
                'payload' => [
                    'type' => 'stdClass',
                    'content' => [],
                    'text' => null,
                ],
            ],
        ];
        yield TextResult::class => [
            new TextResult('foo'),
            [
                'class' => TextResult::class,
                'payload' => 'foo',
            ],
        ];
        yield TextResult::class.' with phase' => [
            new TextResult('foo', null, 'final_answer'),
            [
                'class' => TextResult::class,
                'payload' => ['content' => 'foo', 'signature' => null, 'phase' => 'final_answer'],
            ],
        ];
        yield TextResult::class.' with signature' => [
            new TextResult('foo', 'sig-1'),
            [
                'class' => TextResult::class,
                'payload' => ['content' => 'foo', 'signature' => 'sig-1', 'phase' => null],
            ],
        ];
        yield ToolCallResult::class => [
            new ToolCallResult([
                new ToolCall('call-1', 'get_weather', ['city' => 'Paris']),
            ]),
            [
                'class' => ToolCallResult::class,
                'payload' => [
                    [
                        'id' => 'call-1',
                        'type' => 'function',
                        'function' => [
                            'name' => 'get_weather',
                            'arguments' => '{"city":"Paris"}',
                        ],
                        'signature' => null,
                    ],
                ],
            ],
        ];
        yield VectorResult::class => [
            new VectorResult([new Vector([0.1, 0.2, 0.3])]),
            [
                'class' => VectorResult::class,
                'payload' => [
                    [
                        'data' => [0.1, 0.2, 0.3],
                        'dimensions' => 3,
                    ],
                ],
            ],
        ];
    }
}
