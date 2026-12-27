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
use Symfony\AI\Store\Document\Vectorizer;
use Symfony\AI\Store\Indexer\DocumentIndexer;
use Symfony\AI\Store\Indexer\DocumentProcessor;
use Symfony\AI\Store\InMemory\Store as InMemoryStore;
use Symfony\AI\Store\Retriever;

require_once dirname(__DIR__).'/bootstrap.php';

$store = new InMemoryStore();

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client());
$vectorizer = new Vectorizer($platform, 'text-embedding-3-small?dimensions=256', logger());

$indexer = new DocumentIndexer(new DocumentProcessor($vectorizer, $store, logger: logger()));
$indexer->index(Movies::documents());

$retriever = new Retriever($store, $vectorizer, logger: logger());

echo "Searching for movies about 'crime family mafia'\n";
echo "================================================\n\n";

$results = $retriever->retrieve('crime family mafia');

foreach ($results as $i => $document) {
    $title = $document->getMetadata()['title'];
    $director = $document->getMetadata()['director'];
    $score = $document->getScore();

    echo sprintf("%d. %s (Director: %s)\n", $i + 1, $title, $director);
    echo sprintf("   Score: %.4f\n\n", $score ?? 0);
}
