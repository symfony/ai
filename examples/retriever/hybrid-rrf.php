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
use Symfony\AI\Store\Indexer\DocumentIndexer;
use Symfony\AI\Store\Indexer\DocumentProcessor;
use Symfony\AI\Store\InMemory\Store as InMemoryStore;
use Symfony\AI\Store\Retriever;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('HUGGINGFACE_API_KEY'), httpClient: http_client());
$vectorizer = new Vectorizer($platform, 'BAAI/bge-small-en-v1.5', logger(), includeText: true);

$store = new InMemoryStore();
$indexer = new DocumentIndexer(new DocumentProcessor($vectorizer, $store, logger: logger()));
$indexer->index(Movies::documents());

// Reciprocal Rank Fusion merges the results of both stores by their rank, as their scores are not comparable
$combinedStore = new CombinedStore($store, $store, rrfK: 60);

$retrievers = [
    'Vector search, by meaning' => new Retriever($store, $vectorizer, logger: logger()),
    'Text search, by keywords' => new Retriever($store, logger: logger()),
    'Hybrid search, both combined' => new Retriever($combinedStore, $vectorizer, logger: logger()),
];

foreach ($retrievers as $name => $retriever) {
    echo $name.':'.\PHP_EOL;
    foreach ($retriever->retrieve('gangster', ['limit' => 5]) as $document) {
        echo sprintf('  %s (%.4f)', $document->getMetadata()['title'], $document->getScore()).\PHP_EOL;
    }
}
