<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\InputProcessor\SystemPromptInputProcessor;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Fixtures\AgenticSearch\AgenticSearchTools;
use Symfony\AI\Fixtures\AgenticSearch\DocumentCorpus;
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Store\Document\Loader\DirectoryLoader;
use Symfony\AI\Store\Document\Loader\MarkdownLoader;
use Symfony\AI\Store\Document\Vectorizer;
use Symfony\AI\Store\Indexer\DocumentIndexer;
use Symfony\AI\Store\Indexer\DocumentProcessor;
use Symfony\AI\Store\InMemory\Store as InMemoryStore;

require_once dirname(__DIR__).'/bootstrap.php';

/*
 * Instead of one query and one result set, the agent explores the documents in several steps, inspired by
 * Chroma's Context 1 model. It has four tools: semantic search, keyword search, reading a whole document, and
 * excluding irrelevant ones.
 */

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client());
$vectorizer = new Vectorizer($platform, 'text-embedding-3-small', logger());

$documents = [];
foreach ((new DirectoryLoader(['md' => new MarkdownLoader()]))->load(dirname(__DIR__, 2).'/fixtures/movies') as $document) {
    $documents[$document->getId()] = $document;
}

$store = new InMemoryStore();
$indexer = new DocumentIndexer(new DocumentProcessor($vectorizer, $store, logger: logger()));
$indexer->index($documents);

$corpus = new DocumentCorpus($vectorizer, $store, $documents);
$toolbox = new Toolbox([new AgenticSearchTools($corpus)], logger: logger());

$systemPrompt = <<<'PROMPT'
    You are a thorough research agent that finds ALL documents needed to answer a question completely.

    Discover documents by topic with corpus_search, and find names or other exact terms with corpus_grep. Read every
    document that might be relevant with corpus_read_document, and exclude irrelevant ones with corpus_prune. Follow
    every lead: when you find a director, grep for the name to find all their movies. One round of searching is never
    enough.
    PROMPT;

$agent = new Agent($platform, 'gpt-4.1', [new SystemPromptInputProcessor($systemPrompt)], toolbox: $toolbox);

$execution = $agent->call(new MessageBag(Message::ofUser(
    'Which directors made more than one of our movies? List their movies, and the actors that appear in several of them.',
)));

foreach ($execution as $update) {
    if ($update instanceof Progress && Progress::STAGE_TOOL_CALL === $update->getStage() && $update->getPayload() instanceof ToolCall) {
        echo sprintf('- %s(%s)', $update->getPayload()->getName(), json_encode($update->getPayload()->getArguments())).\PHP_EOL;
    }
}

echo \PHP_EOL.$execution->asText().\PHP_EOL;
echo \PHP_EOL.$corpus->formatFoundSummary().\PHP_EOL;
