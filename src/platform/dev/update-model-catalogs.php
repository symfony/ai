<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * Regenerates the static model lists of the platform ModelCatalog classes.
 *
 * Per-provider bridges are sourced from models.dev (https://models.dev/api.json), whose model ids
 * match the bridge catalog keys and which exposes reasoning/tool_call/modalities. The mapping reuses
 * Symfony\AI\Platform\Bridge\ModelsDev\CapabilityMapper.
 *
 * The OpenRouter bridge is sourced from the OpenRouter API, reusing the modality mapping already in
 * Symfony\AI\Platform\Bridge\OpenRouter\ModelApiCatalog.
 *
 * The HuggingFace bridge is sourced from the Hugging Face Hub API and the chat model listing of its
 * router, reusing the task and capability mapping of Symfony\AI\Platform\Bridge\HuggingFace\ModelMapper.
 * Its list is rewritten instead of merged, since models frequently go offline on Hugging Face
 * Inference Providers. Pinned models are always looked up, so they stay listed while they are
 * served, even outside the most downloaded ones.
 *
 * Hand-curated entries win, unless the bridge excludes the model. Only OpenRouter removes models
 * missing from its complete catalog.
 * Capability corrections stay manual. The content between the "// STATIC LIST START" and
 * "// STATIC LIST END" markers is rewritten; everything else in the file is left untouched.
 *
 * A catalog that cannot be updated is reported as "[skipped]" and doesn't stop the others; the script
 * then exits with 1.
 *
 * Usage:
 *   php dev/update-model-catalogs.php [--dry-run] [--allow-large-prune] [<bridge>]
 *
 * @author Kévin Dunglas <kevin@les-tilleuls.coop>
 */

use Symfony\AI\Platform\Bridge\Gemini\ModelApiCatalog as GeminiModelApiCatalog;
use Symfony\AI\Platform\Bridge\HuggingFace\ApiClient as HuggingFaceApiClient;
use Symfony\AI\Platform\Bridge\HuggingFace\Completions as HuggingFaceCompletions;
use Symfony\AI\Platform\Bridge\HuggingFace\ModelMapper as HuggingFaceModelMapper;
use Symfony\AI\Platform\Bridge\ModelsDev\CapabilityMapper;
use Symfony\AI\Platform\Bridge\OpenRouter\ModelApiCatalog;
use Symfony\AI\Platform\Capability;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\SingleCommandApplication;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

require __DIR__.'/../vendor/autoload.php';

const PLATFORM_DIR = __DIR__.'/..';
const BRIDGE_NS = 'Symfony\\AI\\Platform\\Bridge\\';

// Routing models injected at runtime by AbstractOpenRouterModelCatalog; they must stay out of the
// static list.
const OPENROUTER_ROUTING_KEYS = ['openrouter/auto', 'openrouter/bodybuilder', 'openrouter/free', '@preset'];

// Upstream model IDs that don't match are skipped, as they are written in generated PHP code.
const MODEL_ID_PATTERN = '/^[A-Za-z0-9._:\/@~+-]+$/D';

// Number of the most downloaded models listed per task pipeline of the Hugging Face inference service.
const HUGGINGFACE_MODELS_PER_PIPELINE = 20;

// featherless-ai serves thousands of fine-tunes without feature metadata; they stay with ModelApiCatalog.
const HUGGINGFACE_EXCLUDED_PROVIDERS = ['featherless-ai'];

// Task models used by the examples and tests, kept even when they drop out of the most downloaded ones.
const HUGGINGFACE_PINNED_MODELS = [
    'BAAI/bge-large-en-v1.5',
    'BAAI/bge-small-en-v1.5',
    'FacebookAI/xlm-roberta-base',
    'Helsinki-NLP/opus-mt-ru-en',
    'ProsusAI/finbert',
    'cross-encoder/ms-marco-MiniLM-L6-v2',
    'dbmdz/bert-large-cased-finetuned-conll03-english',
    'deepset/roberta-base-squad2',
    'facebook/bart-large-cnn',
    'facebook/bart-large-mnli',
    'facebook/detr-resnet-50',
    'google/tapas-base-finetuned-wtq',
    'google/vit-base-patch16-224',
    'nvidia/segformer-b0-finetuned-ade-512-512',
    'openai/whisper-large-v3',
    'sentence-transformers/all-MiniLM-L6-v2',
    'stabilityai/stable-diffusion-3-medium-diffusers',
];

/**
 * Per-provider bridges sourced from models.dev.
 *
 * "provider" is the models.dev top-level key. "default" is the model class used for chat/completion
 * models. "rules" pick a different class for matching models (evaluated in order). When "single" is
 * true the bridge has only one class, so embedding models from the source are skipped (they cannot
 * be represented). Models matching the optional "exclude" are left out and removed from the list.
 *
 * @var array<string, array{provider: string, default: class-string, single: bool, rules: list<array{0: callable(array): bool, 1: class-string}>, exclude?: callable(string): bool}>
 */
$modelsDevBridges = [
    'Anthropic' => [
        'provider' => 'anthropic',
        'default' => BRIDGE_NS.'Anthropic\\Claude',
        'single' => true,
        'rules' => [],
    ],
    'OpenAi' => [
        'provider' => 'openai',
        'default' => BRIDGE_NS.'OpenAi\\Gpt',
        'single' => false,
        'rules' => [
            [static fn (array $m): bool => CapabilityMapper::isImageGenerationModel($m), BRIDGE_NS.'OpenAi\\Image'],
            [static fn (array $m): bool => CapabilityMapper::isEmbeddingModel($m), BRIDGE_NS.'OpenAi\\Embeddings'],
        ],
    ],
    'Gemini' => [
        'provider' => 'google',
        'default' => BRIDGE_NS.'Gemini\\Gemini',
        'single' => false,
        'rules' => [
            [static fn (array $m): bool => CapabilityMapper::isEmbeddingModel($m), BRIDGE_NS.'Gemini\\Embeddings'],
        ],
        // The bridge has no client for the Live API.
        'exclude' => static fn (string $id): bool => GeminiModelApiCatalog::isInteractionsOnly($id) || 1 === preg_match('/-(live|native-audio|streaming)(-|$)/', $id),
    ],
    'Mistral' => [
        'provider' => 'mistral',
        'default' => BRIDGE_NS.'Mistral\\Mistral',
        'single' => false,
        'rules' => [
            [static fn (array $m): bool => str_contains($m['id'] ?? '', 'ocr'), BRIDGE_NS.'Mistral\\Ocr'],
            [static fn (array $m): bool => str_contains($m['id'] ?? '', '-tts'), BRIDGE_NS.'Mistral\\TextToSpeech'],
            [static fn (array $m): bool => str_contains($m['id'] ?? '', 'moderation'), BRIDGE_NS.'Mistral\\Moderation'],
            [static fn (array $m): bool => CapabilityMapper::isEmbeddingModel($m), BRIDGE_NS.'Mistral\\Embeddings'],
        ],
    ],
    'DeepSeek' => [
        'provider' => 'deepseek',
        'default' => BRIDGE_NS.'DeepSeek\\DeepSeek',
        'single' => true,
        'rules' => [],
    ],
    'Cohere' => [
        'provider' => 'cohere',
        'default' => BRIDGE_NS.'Cohere\\Cohere',
        'single' => false,
        'rules' => [
            [static fn (array $m): bool => CapabilityMapper::isEmbeddingModel($m), BRIDGE_NS.'Cohere\\Embeddings'],
            [static fn (array $m): bool => str_contains($m['id'], 'rerank'), BRIDGE_NS.'Cohere\\Reranker'],
        ],
    ],
    'Cerebras' => [
        'provider' => 'cerebras',
        'default' => BRIDGE_NS.'Cerebras\\Model',
        'single' => true,
        'rules' => [],
    ],
];

$application = (new SingleCommandApplication())
    ->setName('Update Model Catalogs')
    ->addArgument('bridge', InputArgument::OPTIONAL, 'Limit the update to a single bridge (e.g. "Anthropic", "OpenRouter")')
    ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print what would change without writing any file')
    ->addOption('allow-large-prune', null, InputOption::VALUE_NONE, 'Allow removing more than 25% of OpenRouter models; empty catalogs are still rejected')
    ->setCode(static function (InputInterface $input, OutputInterface $output) use ($modelsDevBridges): int {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $filter = $input->getArgument('bridge');

        // Retries transient 5xx/network failures: this runs unattended on a schedule.
        $http = new RetryableHttpClient(HttpClient::create());
        $modelsDevData = null;
        $failed = false;

        foreach ($modelsDevBridges as $bridge => $config) {
            if (null !== $filter && strtolower($filter) !== strtolower($bridge)) {
                continue;
            }

            $failed = !updateCatalog($io, $bridge, static function () use ($io, $http, &$modelsDevData, $bridge, $config, $dryRun): bool {
                $modelsDevData ??= fetchModelsDev($http);
                $providerData = $modelsDevData[$config['provider']]['models'] ?? null;
                if (null === $providerData) {
                    $io->warning(sprintf('%s: provider "%s" absent from models.dev.', $bridge, $config['provider']));

                    return false;
                }

                $fresh = [];
                foreach ($providerData as $id => $model) {
                    $model = normalizeModelData((string) $id, $model);
                    if ($config['single'] && CapabilityMapper::isEmbeddingModel($model)) {
                        continue;
                    }

                    $fresh[(string) $id] = [
                        'class' => pickClass($model, $config),
                        'capabilities' => CapabilityMapper::map($model),
                    ];
                }

                return writeCatalog($io, $bridge, $fresh, true, $dryRun, exclude: $config['exclude'] ?? null);
            }) || $failed;
        }

        if (null === $filter || 'openrouter' === strtolower($filter)) {
            $allowLargePrune = (bool) $input->getOption('allow-large-prune');
            $failed = !updateCatalog($io, 'OpenRouter', static fn (): bool => writeCatalog($io, 'OpenRouter', fetchOpenRouter($http), true, $dryRun, OPENROUTER_ROUTING_KEYS, prune: true, allowLargePrune: $allowLargePrune)) || $failed;
        }

        if (null === $filter || 'huggingface' === strtolower($filter)) {
            $failed = !updateCatalog($io, 'HuggingFace', static fn (): bool => writeCatalog($io, 'HuggingFace', fetchHuggingFace($http), false, $dryRun)) || $failed;
        }

        if ($failed) {
            $io->error('One or more catalogs could not be updated.');

            return Command::FAILURE;
        }

        $io->success($dryRun ? 'Dry-run complete.' : 'Catalogs updated.');

        return Command::SUCCESS;
    });

if (__FILE__ === realpath($_SERVER['SCRIPT_FILENAME'])) {
    $application->run();
}

/**
 * Runs the update of one catalog, so that its failure doesn't stop the others.
 *
 * @param callable(): bool $update
 */
function updateCatalog(SymfonyStyle $io, string $bridge, callable $update): bool
{
    try {
        $updated = $update();
    } catch (Throwable $e) {
        $io->error(sprintf('%s: %s', $bridge, $e->getMessage()));
        $updated = false;
    }

    if (!$updated) {
        // The workflow reads this line
        $io->writeln('<error>[skipped]</error> '.$bridge);
    }

    return $updated;
}

/**
 * @return array<string, mixed>
 */
function fetchModelsDev(HttpClientInterface $http): array
{
    return $http->request('GET', 'https://models.dev/api.json')->toArray();
}

/**
 * Reuses the OpenRouter API → capability mapping by exposing the protected fetch methods.
 *
 * @return array<string, array{class: class-string, capabilities: list<Capability>}>
 */
function fetchOpenRouter(HttpClientInterface $http): array
{
    // ModelApiCatalog is final; reflection reuses its protected modality→capability mapping without
    // duplicating it. Its public getModels() also injects the parent routing models (openrouter/auto
    // etc.) which must stay out of the static list, hence calling the fetch methods directly.
    $catalog = new ModelApiCatalog($http);

    $models = [];
    foreach (['fetchRemoteModels', 'fetchRemoteEmbeddings'] as $method) {
        $ref = new ReflectionMethod($catalog, $method);
        foreach ($ref->invoke($catalog) as $id => $config) {
            $models[$id] = $config;
        }
    }

    return $models;
}

/**
 * Lists the chat models of the inference providers, the most downloaded models of each task
 * pipeline of the Hugging Face inference service and the pinned models that are still served.
 *
 * @return array<string, array{class: class-string, capabilities: list<Capability>}>
 */
function fetchHuggingFace(HttpClientInterface $http): array
{
    $apiClient = new HuggingFaceApiClient($http);
    $chatModels = $apiClient->listChatModels();
    $models = [];

    foreach (['text-generation', 'image-text-to-text'] as $pipelineTag) {
        foreach ($apiClient->listModels(['pipeline_tag' => $pipelineTag]) as $model) {
            $model['inferenceProviderMapping'] = array_filter(
                $model['inferenceProviderMapping'] ?? [],
                static fn (array $mapping): bool => !in_array($mapping['provider'] ?? null, HUGGINGFACE_EXCLUDED_PROVIDERS, true),
            );

            $definition = HuggingFaceModelMapper::map($model, null, $chatModels[$model['id']] ?? null);
            if (HuggingFaceCompletions::class === ($definition['class'] ?? null)) {
                $models[$model['id']] = $definition;
            }
        }
    }

    foreach (HuggingFaceModelMapper::getPipelineTasks() as $task) {
        $filters = ['inference_provider' => 'hf-inference', 'pipeline_tag' => $task, 'sort' => 'downloads'];

        foreach ($apiClient->listModels($filters, HUGGINGFACE_MODELS_PER_PIPELINE) as $model) {
            $definition = HuggingFaceModelMapper::map($model, null, $chatModels[$model['id']] ?? null);
            if (null !== $definition) {
                $models[$model['id']] ??= $definition;
            }
        }
    }

    foreach (HUGGINGFACE_PINNED_MODELS as $modelId) {
        $model = $apiClient->findModel($modelId);
        if (null === $model) {
            continue;
        }

        $definition = HuggingFaceModelMapper::map($model, null, $chatModels[$modelId] ?? null);
        if (null !== $definition) {
            $models[$modelId] ??= $definition;
        }
    }

    return $models;
}

/**
 * Fills in defaults so CapabilityMapper never trips on a missing key.
 *
 * @param array<string, mixed> $model
 *
 * @return array<string, mixed>
 */
function normalizeModelData(string $id, array $model): array
{
    $model['id'] = $id;
    $model['tool_call'] ??= false;
    $model['reasoning'] ??= false;
    $model['attachment'] ??= false;
    $model['modalities'] ??= [];
    $model['modalities']['input'] ??= [];
    $model['modalities']['output'] ??= [];

    return $model;
}

/**
 * @param array<string, mixed>                                                                                      $model
 * @param array{default: class-string, single: bool, rules: list<array{0: callable(array): bool, 1: class-string}>} $config
 *
 * @return class-string
 */
function pickClass(array $model, array $config): string
{
    if (!$config['single']) {
        foreach ($config['rules'] as [$matches, $class]) {
            if ($matches($model)) {
                return $class;
            }
        }
    }

    return $config['default'];
}

/**
 * Merges fresh entries with the curated baseline (when $merge), renders the PHP array literal and
 * rewrites it between the STATIC LIST markers.
 *
 * @param array<string, array{class: class-string, capabilities: list<Capability>}> $fresh
 * @param list<string>                                                              $excludeKeys
 * @param (callable(string): bool)|null                                             $exclude     Models to leave out, even when they are already listed
 */
function writeCatalog(SymfonyStyle $io, string $bridge, array $fresh, bool $merge, bool $dryRun, array $excludeKeys = [], bool $prune = false, bool $allowLargePrune = false, ?callable $exclude = null): bool
{
    $file = PLATFORM_DIR.'/src/Bridge/'.$bridge.'/ModelCatalog.php';
    $source = file_get_contents($file);
    if (false === $source) {
        $io->error(sprintf('%s: cannot read %s', $bridge, $file));

        return false;
    }

    foreach (array_keys($fresh) as $id) {
        if (!preg_match(MODEL_ID_PATTERN, (string) $id)) {
            $io->warning(sprintf('%s: skipped the model ID %s, it contains unexpected characters.', $bridge, json_encode((string) $id, \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE)));
            unset($fresh[$id]);
        }
    }

    $catalogClass = BRIDGE_NS.$bridge.'\\ModelCatalog';
    $existing = [];
    if ($merge) {
        /** @var Symfony\AI\Platform\ModelCatalog\AbstractModelCatalog $catalog */
        $catalog = new $catalogClass();
        $existing = $catalog->getModels();
    }

    $baseline = array_diff_key($existing, array_flip($excludeKeys));
    $removed = $prune ? array_diff_key($baseline, $fresh) : [];
    if ($prune && ([] === $fresh || (!$allowLargePrune && count($removed) > count($baseline) * 0.25))) {
        if ($dryRun && [] !== $removed) {
            $io->section('Removed models');
            $io->listing(array_keys($removed));
        }
        $io->error(sprintf('%s: refusing to remove %d of %d models; the upstream catalog may be incomplete.', $bridge, count($removed), count($baseline)));
        if ([] !== $fresh) {
            $io->note('Review the removed IDs with --dry-run, then use --allow-large-prune to accept the larger removal.');
        }

        return false;
    }

    if (null !== $exclude) {
        $removed += array_filter($baseline, $exclude, \ARRAY_FILTER_USE_KEY);
        $excludeKeys = [...$excludeKeys, ...array_filter(array_keys($existing + $fresh), $exclude)];
    }

    $curated = $prune ? array_intersect_key($existing, $fresh) : $existing;
    $models = $merge ? array_replace($fresh, $curated) : $fresh;
    foreach ($excludeKeys as $key) {
        unset($models[$key]);
    }
    ksort($models);

    $namespace = '';
    if (preg_match('/^namespace (.+);$/m', $source, $m)) {
        $namespace = $m[1];
    }

    $source = ensureUseStatements($source, $namespace, $models);
    $new = replaceStaticList($source, renderBlock($models));
    if (null === $new) {
        $io->error(sprintf('%s: no $defaultModels block found.', $bridge));

        return false;
    }

    $added = array_diff(array_keys($models), array_keys($existing));
    $summary = sprintf('%s: %d models (%d new, %d removed)', $bridge, count($models), count($added), count($removed));

    if ($dryRun) {
        $io->writeln('<comment>[dry-run]</comment> '.$summary);
        if ([] !== $added) {
            $io->section('Added models');
            $io->listing(array_values($added));
        }
        if ([] !== $removed) {
            $io->section('Removed models');
            $io->listing(array_keys($removed));
        }

        return true;
    }

    if ($new === $source) {
        $io->writeln('<info>[unchanged]</info> '.$summary);

        return true;
    }

    file_put_contents($file, $new);
    $io->writeln('<info>[written]</info> '.$summary);

    return true;
}

/**
 * Ensures every model class has a matching use statement (or is in the file namespace).
 *
 * @param array<string, array{class: class-string, capabilities: list<Capability>}> $models
 */
function ensureUseStatements(string $source, string $namespace, array $models): string
{
    preg_match_all('/^use (.+);$/m', $source, $m);
    $imported = $m[1];

    $missing = [];
    foreach ($models as $config) {
        $fqcn = ltrim($config['class'], '\\');
        if (in_array($fqcn, $imported, true) || in_array($fqcn, $missing, true)) {
            continue;
        }
        if (substr($fqcn, 0, strrpos($fqcn, '\\')) === $namespace) {
            continue; // same namespace, no import needed
        }
        $missing[] = $fqcn;
    }

    if ([] === $missing) {
        return $source;
    }

    $lines = array_map(static fn (string $c): string => 'use '.$c.';', $missing);

    // Insert after the last existing use statement.
    return preg_replace('/^(use .+;\n)(?!use )/m', '$1'.implode("\n", $lines)."\n", $source, 1);
}

/**
 * The block is inserted through a callback, as a replacement string would interpret its backslashes and "$n".
 */
function replaceStaticList(string $source, string $block): ?string
{
    $marked = '~[ ]{8}// STATIC LIST START\n.*?\n[ ]{8}// STATIC LIST END~s';
    $bare = '~[ ]{8}\$defaultModels = \[.*?\n[ ]{8}\];~s';

    if (preg_match($marked, $source)) {
        return preg_replace_callback($marked, static fn (): string => $block, $source, 1);
    }

    if (preg_match($bare, $source)) {
        return preg_replace_callback($bare, static fn (): string => $block, $source, 1);
    }

    return null;
}

/**
 * @param array<string, array{class: class-string, capabilities: list<Capability>}> $models
 */
function renderBlock(array $models): string
{
    $out = "        // STATIC LIST START\n";
    $out .= "        // This list is generated from external metadata. Run dev/update-model-catalogs.php to refresh it.\n";
    $out .= "        \$defaultModels = [\n";

    foreach ($models as $id => $config) {
        $class = substr($config['class'], strrpos($config['class'], '\\') + 1);
        $out .= '            '.var_export((string) $id, true)." => [\n";
        $out .= '                '."'class' => ".$class."::class,\n";
        $out .= "                'capabilities' => [\n";
        foreach ($config['capabilities'] as $capability) {
            $name = $capability instanceof Capability ? $capability->name : (string) $capability;
            $out .= '                    Capability::'.$name.",\n";
        }
        $out .= "                ],\n";
        $out .= "            ],\n";
    }

    $out .= "        ];\n";
    $out .= '        // STATIC LIST END';

    return $out;
}
