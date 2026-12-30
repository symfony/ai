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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Contract\JsonSchema\Enricher\ValidatorConstraintsEnricher;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\ValidatorConstraintsFixture;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\ValidatorConstraintsIntlFixture;
use Symfony\Component\Intl\Countries;
use Symfony\Component\JsonSchema\Configuration;
use Symfony\Component\JsonSchema\PropertySchemaEnricher\PropertySchema;
use Symfony\Component\JsonSchema\SchemaDocument;
use Symfony\Component\Validator\Constraints\Xml;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Yaml\Yaml;

/**
 * @phpstan-import-type JsonSchema from Factory
 */
final class ValidatorConstraintsEnricherTest extends TestCase
{
    /**
     * @param JsonSchema|array<string, mixed>|null $initialSchema
     * @param JsonSchema|array<string, mixed>      $expectedSchema
     */
    #[DataProvider('provideDescribeCases')]
    #[RequiresMethod(Yaml::class, 'parse')]
    public function testDescribe(string $property, ?array $initialSchema, array $expectedSchema)
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $enricher = new ValidatorConstraintsEnricher($validator);

        $schema = $enricher->enrich(new PropertySchema(ValidatorConstraintsFixture::class, $property, null, $initialSchema ?? [], false), new Configuration(), new SchemaDocument())->schema;

        $this->assertSame($expectedSchema, $schema);
    }

    #[TestWith(['dateTime', '2026-12-25 13:37:42'])]
    #[TestWith(['timeWithSeconds', '13:37:42'])]
    #[TestWith(['week', '2026-W52'])]
    public function testPatternMatchesAValueTheConstraintAccepts(string $property, string $value)
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $enricher = new ValidatorConstraintsEnricher($validator);

        $schema = $enricher->enrich(new PropertySchema(ValidatorConstraintsFixture::class, $property, null, [], false), new Configuration(), new SchemaDocument())->schema;

        $this->assertCount(0, $validator->validatePropertyValue(ValidatorConstraintsFixture::class, $property, $value));
        $this->assertArrayHasKey('pattern', $schema);
        $this->assertMatchesRegularExpression('/'.$schema['pattern'].'/', $value);
    }

    #[RequiresMethod(Xml::class, '__construct')]
    #[RequiresPhpExtension('simplexml')]
    public function testDescribeXml()
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $enricher = new ValidatorConstraintsEnricher($validator);

        $schema = $enricher->enrich(new PropertySchema(ValidatorConstraintsFixture::class, 'xml', null, [], false), new Configuration(), new SchemaDocument())->schema;

        $this->assertSame(['contentMediaType' => 'application/xml'], $schema);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<mixed>|null, 2: array<mixed>}>
     */
    public static function provideDescribeCases(): iterable
    {
        yield 'AtLeastOneOf' => ['atLeastOneOf', null, ['anyOf' => [['const' => 'a'], ['type' => 'integer']]]];
        yield 'All' => ['all', null, ['type' => 'array', 'items' => ['maxLength' => 255]]];
        yield 'All, map' => ['all', ['type' => 'object', 'additionalProperties' => ['type' => 'string']], ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'maxLength' => 255]]];
        yield 'All, map without value schema' => ['all', ['type' => 'object'], ['type' => 'object']];
        yield 'All, array shape' => ['all', ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'additionalProperties' => false], ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'additionalProperties' => false]];
        yield 'All, non-array type' => ['all', ['type' => 'string'], ['type' => 'string']];
        yield 'Blank string' => ['blankString', ['type' => 'string'], ['type' => 'string', 'maxLength' => 0]];
        yield 'Blank nullable string' => ['blankString', ['type' => ['string', 'null']], ['type' => ['string', 'null'], 'maxLength' => 0]];
        yield 'Cidr' => ['cidr', null, ['description' => 'Any IP address.']];
        yield 'Collection' => ['collection', null, ['type' => 'object', 'properties' => ['a' => ['const' => 'hello'], 'b' => ['const' => 5]], 'required' => ['a', 'b']]];
        yield 'Collection, non-object type ' => ['collection', ['type' => 'array'], ['type' => 'array']];
        yield 'Count and unique array' => ['countedArray', null, ['minItems' => 2, 'maxItems' => 4, 'uniqueItems' => true]];
        yield 'Count map' => ['countedMap', ['type' => 'object'], ['type' => 'object', 'minProperties' => 2, 'maxProperties' => 4]];
        yield 'CssColor' => ['cssColor', ['description' => 'Background color.'], ['description' => "Background color.\nCSS color in one of the following formats: hex_short, hex_long"]];
        yield 'Choice string' => ['choiceString', null, ['enum' => ['a', 'b']]];
        yield 'Choice array' => ['choiceArray', ['type' => 'array', 'items' => ['type' => 'string']], ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['x', 'y']], 'minItems' => 1, 'maxItems' => 2]];
        yield 'Choice callback' => ['choiceCallback', ['type' => 'integer'], ['type' => 'integer', 'enum' => [1, 2, 3]]];
        yield 'Choice match=false' => ['choiceInverse', ['not' => ['enum' => [1]]], ['not' => ['enum' => [1, 2, 3]]]];
        yield 'Date format' => ['date', null, ['format' => 'date']];
        yield 'DateTime' => ['dateTime', null, ['pattern' => '^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01]) ([01]\d|2[0-3]):[0-5]\d:[0-5]\d$']];
        yield 'DateTime with the RFC 3339 format' => ['dateTimeRfc3339', null, ['format' => 'date-time']];
        yield 'DateTime with the ISO 8601 format' => ['dateTimeIso8601', null, ['format' => 'date-time']];
        yield 'DateTime with a date only' => ['dateTimeWithoutTime', null, ['format' => 'date']];
        yield 'DateTime with milliseconds' => ['dateTimeWithMilliseconds', null, ['description' => 'Date and time in the PHP format "Y-m-d\TH:i:s.vP".']];
        yield 'DateTime with a custom format' => ['dateTimeCustomFormat', null, ['description' => 'Date and time in the PHP format "d/m/Y H:i".']];
        yield 'Email format' => ['email', null, ['format' => 'email']];
        yield 'EqualTo' => ['equalTo', null, ['const' => 'foo']];
        yield 'Expression' => ['expression', null, ['description' => 'Must match Symfony Expression Language rule: "this.expression != null"']];
        yield 'ExpressionSyntax' => ['expressionSyntax', null, ['description' => 'Syntax: Symfony Expression Language. Available variables: foo, bar']];
        yield 'Hostname format' => ['hostname', null, ['format' => 'hostname']];
        yield 'IBAN' => ['iban', null, ['description' => 'IBAN without spaces or other separator characters.']];
        yield 'IPv4 format' => ['ipv4', null, ['format' => 'ipv4']];
        yield 'IPv6 format' => ['ipv6', null, ['format' => 'ipv6']];
        yield 'IsFalse const' => ['isFalse', null, ['const' => false]];
        yield 'IsNull const' => ['isNull', ['type' => ['string', 'null']], ['type' => ['string', 'null'], 'const' => null]];
        yield 'IsTrue const' => ['isTrue', null, ['const' => true]];
        yield 'Json' => ['json', null, ['contentMediaType' => 'application/json']];
        yield 'Length string' => ['lengthString', null, ['minLength' => 2, 'maxLength' => 4]];
        yield 'MacAddress' => ['macAddress', null, ['description' => 'MAC address, accepted type: all.']];
        yield 'LessThan' => ['lessThanNumber', null, ['exclusiveMaximum' => 50]];
        yield 'Negative' => ['strictlyNegativeNumber', null, ['exclusiveMaximum' => 0]];
        yield 'Negative or zero' => ['negativeNumber', null, ['maximum' => 0]];
        yield 'NotBlank string' => ['notBlankString', ['type' => 'string'], ['type' => 'string', 'minLength' => 1]];
        yield 'NotBlank nullable string' => ['notBlankString', ['type' => ['string', 'null']], ['type' => 'string', 'minLength' => 1]];
        yield 'NotBlank allowNull' => ['notBlankAllowNull', ['type' => ['string', 'null']], ['type' => ['string', 'null'], 'minLength' => 1]];
        yield 'NotBlank without type' => ['notBlankString', null, ['not' => ['enum' => [null]]]];
        yield 'NotNull without type' => ['notNull', null, ['not' => ['enum' => [null]]]];
        yield 'NotNull with null type' => ['notNull', ['type' => ['string', 'null']], ['type' => 'string']];
        yield 'NotNull with null only type' => ['notNull', ['type' => 'null'], ['enum' => []]];
        yield 'NotNull with nullable enum' => ['notNull', ['type' => ['string', 'null'], 'enum' => ['a', 'b', null]], ['type' => 'string', 'enum' => ['a', 'b']]];
        yield 'NotNull with anyOf' => ['notNull', ['anyOf' => [['$ref' => '#/$defs/Foo'], ['type' => 'null']]], ['anyOf' => [['$ref' => '#/$defs/Foo']]]];
        yield 'NotEqualTo' => ['notEqualTo', null, ['not' => ['enum' => ['bar']]]];
        yield 'Numeric range' => ['numberRange', null, ['multipleOf' => 3, 'exclusiveMinimum' => 10, 'maximum' => 100]];
        yield 'Positive' => ['positiveNumber', null, ['exclusiveMinimum' => 0]];
        yield 'Range constraint' => ['rangedNumber', null, ['minimum' => 5, 'maximum' => 15]];
        yield 'Regex string' => ['regexString', null, ['pattern' => '^[a-z]+$']];
        yield 'Regex anchored at the start only' => ['regexAnchoredAtStart', null, ['pattern' => '^\d{3}']];
        yield 'Regex with an escaped delimiter' => ['regexEscapedDelimiter', null, ['pattern' => '^\d+/\d+$']];
        yield 'Regex with modifier' => ['regexWithModifier', ['type' => 'string'], ['type' => 'string']];
        yield 'Regex with HTML pattern' => ['regexWithHtmlPattern', null, ['pattern' => '^(?:[A-Z]+|[a-z]+)$']];
        yield 'Regex with an empty HTML pattern' => ['regexWithoutHtmlPattern', ['type' => 'string'], ['type' => 'string']];
        yield 'Regex match=false' => ['regexNotMatching', ['type' => 'string'], ['type' => 'string']];
        yield 'Time pattern' => ['time', null, ['pattern' => '^([01]\d|2[0-3]):[0-5]\d$']];
        yield 'Time pattern with seconds' => ['timeWithSeconds', null, ['pattern' => '^([01]\d|2[0-3]):[0-5]\d:[0-5]\d$']];
        yield 'Timezone' => ['timezone', null, ['description' => 'Timezone in "Region/City" format.']];
        yield 'Type constraint narrows schema type' => ['typedByConstraint', ['type' => ['string', 'null', 'integer']], ['type' => ['string', 'null']]];
        yield 'Ulid pattern' => ['ulid', null, ['pattern' => '^[0-7][0-9A-HJKMNP-TV-Z]{25}$']];
        yield 'Url format' => ['url', null, ['format' => 'uri']];
        yield 'Uuid format' => ['uuid', null, ['format' => 'uuid']];
        yield 'Week' => ['week', null, ['pattern' => '^[0-9]{4}-W(0[1-9]|[1-4][0-9]|5[0-3])$']];
        yield 'WordCount between' => ['wordCountBetween', null, ['description' => 'Word count must be between 10 and 20.']];
        yield 'WordCount minimum' => ['wordCountMinimum', null, ['description' => 'Word count must be at least 10.']];
        yield 'WordCount maximum' => ['wordCountMaximum', null, ['description' => 'Word count must be no more than 20.']];
        yield 'Yaml' => ['yaml', null, ['contentMediaType' => 'application/yaml']];
    }

    /**
     * @param JsonSchema|array<string, mixed>|null $initialSchema
     * @param JsonSchema|array<string, mixed>      $expectedSchema
     */
    #[DataProvider('describeIntlProvider')]
    #[RequiresMethod(Countries::class, 'exists')]
    public function testDescribeIntl(string $property, ?array $initialSchema, array $expectedSchema)
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $enricher = new ValidatorConstraintsEnricher($validator);

        $schema = $enricher->enrich(new PropertySchema(ValidatorConstraintsIntlFixture::class, $property, null, $initialSchema ?? [], false), new Configuration(), new SchemaDocument())->schema;

        $this->assertSame($expectedSchema, $schema);
    }

    public static function describeIntlProvider(): iterable
    {
        yield 'Country alpha-2' => ['countryAlpha2', null, ['pattern' => '^[A-Z]{2}$', 'description' => 'ISO 3166-1 alpha-2 country code']];
        yield 'Country alpha-3' => ['countryAlpha3', null, ['pattern' => '^[A-Z]{3}$', 'description' => 'ISO 3166-1 alpha-3 country code']];
        yield 'Language alpha-2' => ['languageAlpha2', null, ['pattern' => '^[a-z]{2}$', 'description' => 'ISO 639-1 language code']];
        yield 'Language alpha-3' => ['languageAlpha3', null, ['pattern' => '^[a-z]{3}$', 'description' => 'ISO 639-2 (2T) language code']];
        yield 'Currency' => ['currency', null, ['pattern' => '^[A-Z]{3}$', 'description' => 'ISO 4217 currency code']];
        yield 'Locale' => ['locale', null, ['pattern' => '^[a-z]{2}([_-][A-Z]{2})?$']];
    }
}
