<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Store\Document\Filter\TextContainsFilter;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\TextDocument;
use Symfony\AI\Store\Document\Transformer\TextTrimTransformer;
use Symfony\AI\Store\Document\Vectorizer;
use Symfony\AI\Store\Indexer\DocumentIndexer;
use Symfony\AI\Store\Indexer\DocumentProcessor;
use Symfony\AI\Store\InMemory\Store as InMemoryStore;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\Component\Uid\Uuid;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client());
$store = new InMemoryStore();
$vectorizer = new Vectorizer($platform, 'text-embedding-3-small?dimensions=256', includeText: true);

// Sample documents with some unwanted content
$documents = [
    new TextDocument(
        Uuid::v4(),
        'Artificial Intelligence is transforming the way we work and live. Machine learning algorithms can now process vast amounts of data and make predictions with remarkable accuracy.',
        new Metadata(['title' => 'AI Revolution', 'category' => 'technology'])
    ),
    new TextDocument(
        Uuid::v4(),
        'Week of Symfony - This week we released several new features including improved performance and better documentation.',
        new Metadata(['title' => 'Weekly Newsletter', 'category' => 'newsletter'])
    ),
    new TextDocument(
        Uuid::v4(),
        'SPAM: Buy cheap products now! Limited time offer on all electronics. Click here to save 90% on your purchase!',
        new Metadata(['title' => 'Advertisement', 'category' => 'spam'])
    ),
    new TextDocument(
        Uuid::v4(),
        'Climate change is one of the most pressing challenges of our time. Renewable energy sources like solar and wind power are becoming increasingly important for a sustainable future.',
        new Metadata(['title' => 'Climate Action', 'category' => 'environment'])
    ),
];

// Create filters to remove unwanted content
$filters = [
    new TextContainsFilter('Week of Symfony', caseSensitive: false),
    new TextContainsFilter('SPAM:', caseSensitive: true),
];

$indexer = new DocumentIndexer(
    processor: new DocumentProcessor(
        vectorizer: $vectorizer,
        store: $store,
        filters: $filters,
        transformers: [
            new TextTrimTransformer(),
        ],
        logger: logger(),
    ),
);

$indexer->index($documents);

$vector = $vectorizer->vectorize('technology artificial intelligence');
$results = $store->query(new VectorQuery($vector));

foreach ($results as $document) {
    echo '- '.$document->getMetadata()['title'].\PHP_EOL;
}
