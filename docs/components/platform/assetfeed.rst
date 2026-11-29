AssetFeed
=========

AssetFeed offers an embedding model, ``assetfeed/assetfeed-embed-v1``, and a reranking model,
``assetfeed/assetfeed-rerank-v1``. The bridge supports both.

For more information, see the `AssetFeed embeddings`_ and `AssetFeed reranker`_ pages.

Setup
-----

Authentication
~~~~~~~~~~~~~~

AssetFeed requires an API key, which you can create on the `AssetFeed API keys`_ page. The key is sent as a
bearer token. See the `AssetFeed pricing`_ page for the available plans.

Usage
-----

Embedding example::

    use Symfony\AI\Platform\Bridge\AssetFeed\Factory;

    $platform = Factory::createPlatform($_ENV['ASSETFEED_API_KEY'], $httpClient);

    $result = $platform->invoke('assetfeed/assetfeed-embed-v1', 'Once upon a time, there was a country called Japan.');

    $vectors = $result->asVectors();

The model accepts up to 64 inputs per request. The following options are supported:

* ``dimensions``: the size of the returned vectors, one of ``1024``, ``512`` or ``256``
* ``input_type``: ``query`` for search queries or ``document`` for the texts you index; queries are truncated at
  512 tokens and documents at 1024 tokens

Embedding a search query::

    $result = $platform->invoke('assetfeed/assetfeed-embed-v1', 'japan history', [
        'input_type' => 'query',
        'dimensions' => 512,
    ]);

Reranking example::

    use Symfony\AI\Platform\Bridge\AssetFeed\Factory;

    $platform = Factory::createPlatform($_ENV['ASSETFEED_API_KEY'], $httpClient);

    $result = $platform->invoke('assetfeed/assetfeed-rerank-v1', [
        'query' => 'What is artificial intelligence?',
        'texts' => [
            'Artificial intelligence is the simulation of human intelligence processes by machines.',
            'The weather today is sunny with a high of 75 degrees.',
        ],
    ]);

    foreach ($result->asReranking() as $entry) {
        echo $entry->getIndex().': '.$entry->getScore().\PHP_EOL;
    }

The reranker takes up to 100 documents per request and truncates each document at 4096 tokens. Use the ``top_n``
option to limit the number of results.

Data Handling
-------------

Embeddings, reranker and OCR requests are covered by the `inference data policy`_: requests paid for with free-plan
credits may be stored for up to 24 months and used to train AssetFeed models.

Examples
--------

See the ``examples/assetfeed/`` directory for complete working examples:

* ``text-embeddings.php`` - Basic text embedding example
* ``rerank.php`` - Reranking documents by relevance to a query

.. _AssetFeed embeddings: https://assetfeed.com/models/embeddings
.. _AssetFeed reranker: https://assetfeed.com/models/reranker
.. _AssetFeed API keys: https://assetfeed.com/api-keys
.. _AssetFeed pricing: https://assetfeed.com/pricing
.. _inference data policy: https://assetfeed.com/inference-data-policy
