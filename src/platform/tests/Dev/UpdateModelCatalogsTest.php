<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Dev;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Bridge\OpenAi\Gpt;
use Symfony\AI\Platform\Bridge\OpenAi\ModelCatalog as OpenAiModelCatalog;
use Symfony\AI\Platform\Bridge\OpenRouter\ModelCatalog;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * @author Andrey Bolonin <andreybolonin1989@gmail.com>
 */
final class UpdateModelCatalogsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__.'/../../dev/update-model-catalogs.php';
    }

    public function testModelsDevPreservesCuratedEntries()
    {
        $output = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $output);

        $this->assertTrue(writeCatalog($io, 'OpenAi', [], true, true));
        $this->assertStringContainsString(\sprintf('%d models (0 new, 0 removed)', \count((new OpenAiModelCatalog())->getModels())), $output->fetch());
    }

    public function testExcludedModelsAreNeitherAddedNorKept()
    {
        $listed = array_key_first((new OpenAiModelCatalog())->getModels());
        $output = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $output);
        $fresh = ['excluded-model' => ['class' => Gpt::class, 'capabilities' => [Capability::INPUT_MESSAGES]]];

        $this->assertTrue(writeCatalog($io, 'OpenAi', $fresh, true, true, exclude: static fn (string $id): bool => \in_array($id, ['excluded-model', $listed], true)));
        $text = $output->fetch();
        $this->assertStringContainsString('(0 new, 1 removed)', $text);
        $this->assertStringContainsString($listed, $text);
    }

    public function testPruneRejectsEmptyAndPartialFeedsWithoutWriting()
    {
        $file = __DIR__.'/../../src/Bridge/OpenRouter/ModelCatalog.php';
        $source = file_get_contents($file);
        $baseline = array_diff_key((new ModelCatalog())->getModels(), array_flip(OPENROUTER_ROUTING_KEYS));

        foreach ([[], \array_slice($baseline, 0, (int) (\count($baseline) / 2), true)] as $fresh) {
            $output = new BufferedOutput();
            $io = new SymfonyStyle(new ArrayInput([]), $output);

            $this->assertFalse(writeCatalog($io, 'OpenRouter', $fresh, true, false, OPENROUTER_ROUTING_KEYS, prune: true));
            $this->assertStringContainsString('refusing to remove', $output->fetch());
            $this->assertSame($source, file_get_contents($file));
        }
    }

    public function testDryRunListsRemovalsWithoutWriting()
    {
        $file = __DIR__.'/../../src/Bridge/OpenRouter/ModelCatalog.php';
        $source = file_get_contents($file);
        $baseline = array_diff_key((new ModelCatalog())->getModels(), array_flip(OPENROUTER_ROUTING_KEYS));
        $removed = array_key_first($baseline);
        $fresh = $baseline;
        unset($fresh[$removed]);
        $output = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $output);

        $this->assertTrue(writeCatalog($io, 'OpenRouter', $fresh, true, true, OPENROUTER_ROUTING_KEYS, prune: true));
        $text = $output->fetch();
        $this->assertStringContainsString('0 new, 1 removed', $text);
        $this->assertStringContainsString('Removed models', $text);
        $this->assertStringContainsString($removed, $text);
        $this->assertSame($source, file_get_contents($file));
    }

    public function testRejectedDryRunListsRemovedIds()
    {
        $baseline = array_diff_key((new ModelCatalog())->getModels(), array_flip(OPENROUTER_ROUTING_KEYS));
        $fresh = \array_slice($baseline, 0, (int) (\count($baseline) / 2), true);
        $output = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $output);

        $this->assertFalse(writeCatalog($io, 'OpenRouter', $fresh, true, true, OPENROUTER_ROUTING_KEYS, prune: true));
        $text = $output->fetch();
        $this->assertStringContainsString('Removed models', $text);
        foreach (array_keys(array_diff_key($baseline, $fresh)) as $id) {
            $this->assertStringContainsString($id, $text);
        }
        $this->assertStringContainsString('--allow-large-prune', $text);
    }

    public function testExplicitOverrideAcceptsLargePruneWithoutWritingDuringDryRun()
    {
        $file = __DIR__.'/../../src/Bridge/OpenRouter/ModelCatalog.php';
        $source = file_get_contents($file);
        $baseline = array_diff_key((new ModelCatalog())->getModels(), array_flip(OPENROUTER_ROUTING_KEYS));
        $fresh = \array_slice($baseline, 0, (int) (\count($baseline) / 2), true);
        $output = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $output);

        $this->assertTrue(writeCatalog($io, 'OpenRouter', $fresh, true, true, OPENROUTER_ROUTING_KEYS, prune: true, allowLargePrune: true));
        $this->assertSame($source, file_get_contents($file));
    }

    public function testOverrideCannotAcceptEmptyFeed()
    {
        $file = __DIR__.'/../../src/Bridge/OpenRouter/ModelCatalog.php';
        $source = file_get_contents($file);
        $output = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $output);

        $this->assertFalse(writeCatalog($io, 'OpenRouter', [], true, false, OPENROUTER_ROUTING_KEYS, prune: true, allowLargePrune: true));
        $this->assertSame($source, file_get_contents($file));
    }

    /**
     * @param callable(): bool $update
     */
    #[DataProvider('provideFailingUpdates')]
    public function testFailingUpdateIsReportedAsSkipped(callable $update, string $message)
    {
        $output = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $output);

        $this->assertFalse(updateCatalog($io, 'OpenRouter', $update));
        $text = $output->fetch();
        $this->assertStringContainsString($message, $text);
        $this->assertMatchesRegularExpression('/^\[skipped\] OpenRouter$/m', $text);
    }

    /**
     * @return iterable<string, array{callable(): bool, string}>
     */
    public static function provideFailingUpdates(): iterable
    {
        yield 'refused update' => [static fn (): bool => false, '[skipped]'];
        yield 'platform exception' => [static fn (): bool => throw new InvalidArgumentException('Unknown modality.'), 'OpenRouter: Unknown modality.'];
        yield 'HTTP client exception' => [static fn (): bool => throw new TransportException('Timeout.'), 'OpenRouter: Timeout.'];
        yield 'PHP error' => [static fn (): bool => throw new \TypeError('Unexpected null.'), 'OpenRouter: Unexpected null.'];
    }

    public function testSuccessfulUpdateIsNotReportedAsSkipped()
    {
        $output = new BufferedOutput();

        $this->assertTrue(updateCatalog(new SymfonyStyle(new ArrayInput([]), $output), 'OpenRouter', static fn (): bool => true));
        $this->assertSame('', $output->fetch());
    }

    public function testStaticListKeepsBackslashesAndDollarSigns()
    {
        $source = file_get_contents(__DIR__.'/../../src/Bridge/Anthropic/ModelCatalog.php');
        $block = renderBlock(['a\\\'b$1' => ['class' => Claude::class, 'capabilities' => [Capability::INPUT_MESSAGES]]]);

        $this->assertStringContainsString("'a\\\\\\'b\$1' => [", $block);
        $this->assertStringContainsString($block, replaceStaticList($source, $block));
    }

    public function testSkipsModelIdsWithUnexpectedCharacters()
    {
        $output = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $output);
        $fresh = ["claude-x'y" => ['class' => Claude::class, 'capabilities' => [Capability::INPUT_MESSAGES]]];

        $this->assertTrue(writeCatalog($io, 'Anthropic', $fresh, true, true));
        $text = $output->fetch();
        $this->assertStringContainsString('skipped the model ID "claude-x\'y"', $text);
        $this->assertStringContainsString('(0 new, 0 removed)', $text);
    }
}
