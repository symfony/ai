<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\PlatformOptions;

final class PlatformOptionsTest extends TestCase
{
    public function testNestMovesProviderOptionsUnderTheirKey()
    {
        $this->assertSame([
            PlatformOptions::TEMPERATURE => 0.5,
            PlatformOptions::STREAM => true,
            PlatformOptions::PROVIDER_OPTIONS => ['service_tier' => 'flex'],
        ], PlatformOptions::nest([
            PlatformOptions::TEMPERATURE => 0.5,
            'service_tier' => 'flex',
            PlatformOptions::STREAM => true,
        ]));
    }

    public function testNestKeepsExplicitProviderOptionsOverFlatOnes()
    {
        $this->assertSame([
            PlatformOptions::PROVIDER_OPTIONS => ['max_tokens' => 100, 'top_k' => 5],
        ], PlatformOptions::nest([
            'max_tokens' => 500,
            'top_k' => 5,
            PlatformOptions::PROVIDER_OPTIONS => ['max_tokens' => 100],
        ]));
    }

    public function testNestWithoutProviderOptions()
    {
        $this->assertSame([PlatformOptions::MAX_OUTPUT_TOKENS => 100], PlatformOptions::nest([PlatformOptions::MAX_OUTPUT_TOKENS => 100]));
    }

    public function testMergeCombinesTheProviderOptions()
    {
        $this->assertSame([
            PlatformOptions::TEMPERATURE => 0.2,
            PlatformOptions::PROVIDER_OPTIONS => ['top_k' => 5, 'seed' => 2],
            PlatformOptions::STREAM => true,
        ], PlatformOptions::merge([
            PlatformOptions::TEMPERATURE => 0.7,
            PlatformOptions::PROVIDER_OPTIONS => ['top_k' => 5, 'seed' => 1],
        ], [
            PlatformOptions::STREAM => true,
            PlatformOptions::TEMPERATURE => 0.2,
            PlatformOptions::PROVIDER_OPTIONS => ['seed' => 2],
        ]));
    }

    public function testMergeKeepsTheProviderOptionsOfOneSide()
    {
        $options = [PlatformOptions::PROVIDER_OPTIONS => ['top_k' => 5]];

        $this->assertSame($options, PlatformOptions::merge($options, []));
        $this->assertSame($options, PlatformOptions::merge([], $options));
    }

    public function testToProviderOptionsAddsCanonicalOptionsUnderTheirWireField()
    {
        $this->assertSame([
            'temperature' => 0.5,
            'top_k' => 5,
            'max_tokens' => 100,
        ], PlatformOptions::toProviderOptions([
            PlatformOptions::MAX_OUTPUT_TOKENS => 100,
            PlatformOptions::TEMPERATURE => 0.5,
            PlatformOptions::STREAM => true,
            PlatformOptions::PROVIDER_OPTIONS => ['top_k' => 5],
        ], [
            PlatformOptions::MAX_OUTPUT_TOKENS => 'max_tokens',
            PlatformOptions::TEMPERATURE => 'temperature',
        ]));
    }

    /**
     * @param array<string, mixed> $options
     */
    #[TestWith([[PlatformOptions::MAX_OUTPUT_TOKENS => 100, PlatformOptions::PROVIDER_OPTIONS => ['max_tokens' => 50]]])]
    #[TestWith([[PlatformOptions::PROVIDER_OPTIONS => ['max_tokens' => 50], PlatformOptions::MAX_OUTPUT_TOKENS => 100]])]
    public function testToProviderOptionsLetsTheProviderOptionWin(array $options)
    {
        $this->assertSame(['max_tokens' => 50], PlatformOptions::toProviderOptions($options, [PlatformOptions::MAX_OUTPUT_TOKENS => 'max_tokens']));
    }

    /**
     * @param array<string, mixed> $options
     */
    #[TestWith([[PlatformOptions::TOOLS => [['name' => 'clock']], PlatformOptions::PROVIDER_OPTIONS => ['tools' => [['type' => 'web_search']]]], 'tools'])]
    #[TestWith([[PlatformOptions::PROVIDER_OPTIONS => ['tools' => [['type' => 'web_search']]], PlatformOptions::TOOLS => [['name' => 'clock']]], 'tools'])]
    #[TestWith([[PlatformOptions::TOOLS => [['name' => 'clock']], PlatformOptions::PROVIDER_OPTIONS => ['functions' => [['type' => 'web_search']]]], 'functions'])]
    public function testToProviderOptionsAppendsTheToolsOfTheProviderOptions(array $options, string $wireField)
    {
        $this->assertSame(
            [$wireField => [['name' => 'clock'], ['type' => 'web_search']]],
            PlatformOptions::toProviderOptions($options, [PlatformOptions::TOOLS => $wireField]),
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    #[TestWith([[PlatformOptions::RESPONSE_FORMAT => ['type' => 'json_schema', 'json_schema' => ['name' => 'a']], PlatformOptions::PROVIDER_OPTIONS => ['response_format' => ['type' => 'json_object']]]])]
    #[TestWith([[PlatformOptions::PROVIDER_OPTIONS => ['response_format' => ['type' => 'json_object']], PlatformOptions::RESPONSE_FORMAT => ['type' => 'json_schema', 'json_schema' => ['name' => 'a']]]])]
    public function testToProviderOptionsDoesNotMixTwoResponseFormats(array $options)
    {
        $this->assertSame(
            ['response_format' => ['type' => 'json_object']],
            PlatformOptions::toProviderOptions($options, [PlatformOptions::RESPONSE_FORMAT => 'response_format']),
        );
    }

    public function testToProviderOptionsKeepsTheOrderOfTheOptions()
    {
        $this->assertSame([
            'stream' => false,
            'top_p' => 0.9,
            'tools' => [],
        ], PlatformOptions::toProviderOptions([
            PlatformOptions::STREAM => false,
            PlatformOptions::PROVIDER_OPTIONS => ['top_p' => 0.9],
            PlatformOptions::TOOLS => [],
            PlatformOptions::RESPONSE_FORMAT => null,
        ], [
            PlatformOptions::STREAM => 'stream',
            PlatformOptions::TOOLS => 'tools',
            PlatformOptions::RESPONSE_FORMAT => 'response_format',
        ]));
    }

    public function testToProviderOptionsDropsCanonicalOptionsWithoutWireField()
    {
        $this->assertSame([], PlatformOptions::toProviderOptions([PlatformOptions::TEMPERATURE => 0.5]));
    }

    public function testToProviderOptionsAddsNestedWireFields()
    {
        $this->assertSame([
            'generationConfig' => ['topK' => 5, 'temperature' => 0.1, 'maxOutputTokens' => 100],
        ], PlatformOptions::toProviderOptions([
            PlatformOptions::MAX_OUTPUT_TOKENS => 100,
            PlatformOptions::TEMPERATURE => 0.5,
            PlatformOptions::PROVIDER_OPTIONS => ['generationConfig' => ['topK' => 5, 'temperature' => 0.1]],
        ], [
            PlatformOptions::MAX_OUTPUT_TOKENS => 'generationConfig.maxOutputTokens',
            PlatformOptions::TEMPERATURE => 'generationConfig.temperature',
        ]));
    }
}
