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
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Store\Bridge\Meilisearch\StoreFactory;
use Symfony\AI\Store\Document\Vectorizer;
use Symfony\AI\Store\Indexer\DocumentIndexer;
use Symfony\AI\Store\Indexer\DocumentProcessor;
use Symfony\AI\Store\Query\HybridQuery;

require_once dirname(__DIR__).'/bootstrap.php';

$store = StoreFactory::create(
    indexName: 'movies_hybrid',
    endpoint: 'http://127.0.0.1:7700',
    apiKey: env('MEILISEARCH_API_KEY'),
    httpClient: http_client(),
    semanticRatio: 0.5, // default for queries that don't set their own ratio
);
$store->setup();

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client());
$vectorizer = new Vectorizer($platform, 'text-embedding-3-small', logger());
$indexer = new DocumentIndexer(new DocumentProcessor($vectorizer, $store, logger: logger()));
$documents = Movies::documents();
$indexer->index($documents);

// Meilisearch indexes documents asynchronously
while ($store->count() < count($documents)) {
    usleep(100_000);
}

$text = 'space';
$vector = $vectorizer->vectorize($text);

// The ratio weights the two searches, it doesn't blend their scores: every document keeps the score of the
// search that found it, so the top results can be the same for 0.0 and 0.5.
$ratios = [
    'Full-text search only' => 0.0,
    'Balanced' => 0.5,
    'Semantic search only' => 1.0,
];

foreach ($ratios as $name => $ratio) {
    echo $name.':'.\PHP_EOL;
    foreach ($store->query(new HybridQuery($vector, $text, $ratio), ['limit' => 5]) as $document) {
        echo sprintf('  %s (%.4f)', $document->getMetadata()['title'], $document->getScore()).\PHP_EOL;
    }
}

$store->drop();
