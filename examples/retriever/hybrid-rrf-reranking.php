<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Fixtures\Movies;
use Symfony\AI\Platform\Bridge\HuggingFace\Factory;
use Symfony\AI\Store\CombinedStore;
use Symfony\AI\Store\Document\Vectorizer;
use Symfony\AI\Store\Event\PostQueryEvent;
use Symfony\AI\Store\Event\PreQueryEvent;
use Symfony\AI\Store\EventListener\RerankerListener;
use Symfony\AI\Store\Indexer\DocumentIndexer;
use Symfony\AI\Store\Indexer\DocumentProcessor;
use Symfony\AI\Store\InMemory\Store as InMemoryStore;
use Symfony\AI\Store\Reranker\Reranker;
use Symfony\AI\Store\Retriever;
use Symfony\Component\EventDispatcher\EventDispatcher;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('HUGGINGFACE_API_KEY'), httpClient: http_client());
$vectorizer = new Vectorizer($platform, 'BAAI/bge-small-en-v1.5', logger(), includeText: true);

$store = new InMemoryStore();
$indexer = new DocumentIndexer(new DocumentProcessor($vectorizer, $store, logger: logger()));
$indexer->index(Movies::documents());

$combinedStore = new CombinedStore($store, $store, rrfK: 60);

// The listener fetches more documents than requested, and lets a cross-encoder model pick the best of them
$reranker = new Reranker($platform, 'cross-encoder/ms-marco-MiniLM-L6-v2', logger());
$rerankerListener = new RerankerListener($reranker, limit: 5, overFetchFactor: 4);
$dispatcher = new EventDispatcher();
$dispatcher->addListener(PreQueryEvent::class, $rerankerListener);
$dispatcher->addListener(PostQueryEvent::class, $rerankerListener);

$retrievers = [
    'Hybrid search' => new Retriever($combinedStore, $vectorizer, logger: logger()),
    'Hybrid search with reranking' => new Retriever($combinedStore, $vectorizer, $dispatcher, logger: logger()),
];

foreach ($retrievers as $name => $retriever) {
    echo $name.':'.\PHP_EOL;
    foreach ($retriever->retrieve('crime family mafia', ['limit' => 5]) as $document) {
        echo sprintf('  %s (%.4f)', $document->getMetadata()['title'], $document->getScore()).\PHP_EOL;
    }
}
