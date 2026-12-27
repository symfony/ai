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
$dispatcher = new EventDispatcher();

// Before the retrieval: add related terms to a vague query. Spelling corrections or synonyms work the same way.
$dispatcher->addListener(PreQueryEvent::class, static function (PreQueryEvent $event): void {
    $event->setQuery($event->getQuery().' crime family mafia organized crime');
});

// After the retrieval: rerank the documents against the expanded query
$reranker = new Reranker($platform, 'cross-encoder/ms-marco-MiniLM-L6-v2', logger());
$rerankerListener = new RerankerListener($reranker, limit: 5, overFetchFactor: 4);
$dispatcher->addListener(PreQueryEvent::class, $rerankerListener);
$dispatcher->addListener(PostQueryEvent::class, $rerankerListener);

$retrievers = [
    'Original query' => new Retriever($combinedStore, $vectorizer, logger: logger()),
    'Expanded query with reranking' => new Retriever($combinedStore, $vectorizer, $dispatcher, logger: logger()),
];

foreach ($retrievers as $name => $retriever) {
    echo $name.':'.\PHP_EOL;
    foreach ($retriever->retrieve('gangster', ['limit' => 5]) as $document) {
        echo sprintf('  %s (%.4f)', $document->getMetadata()['title'], $document->getScore()).\PHP_EOL;
    }
}
