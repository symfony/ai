Cohere
======

Cohere offers chat, embedding, reranking and speech-to-text models. This page explains how to create
embeddings for documents and for search queries.

Setup
-----

Install the bridge:

.. code-block:: terminal

    $ composer require symfony/ai-cohere-platform

Cohere requires an API key, which you can create in the `Cohere dashboard`_.

Embeddings
----------

Cohere creates different embeddings for the documents you store and for the queries you search with.
Use the ``input_type`` option to tell Cohere what the text is used for::

    use Symfony\AI\Platform\Bridge\Cohere\Factory;
    use Symfony\AI\Platform\Bridge\Cohere\InputType;

    $platform = Factory::createPlatform($_ENV['COHERE_API_KEY'], $httpClient);

    // input_type defaults to InputType::SearchDocument
    $documentVectors = $platform->invoke('embed-v4.0', 'The Eiffel Tower is 330 meters tall.')->asVectors();

    $queryVectors = $platform->invoke('embed-v4.0', 'How tall is the Eiffel Tower?', [
        'input_type' => InputType::SearchQuery,
    ])->asVectors();

The option accepts a case of the :class:`Symfony\\AI\\Platform\\Bridge\\Cohere\\InputType` enum or its
string value. With the string value, you can set the option in the model name::

    $queryVectors = $platform->invoke('embed-v4.0?input_type=search_query', 'How tall is the Eiffel Tower?')
        ->asVectors();

Using Separate Vectorizers for Indexing and Retrieving
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

In a Symfony application, configure one vectorizer for the indexer and one for the retriever. Both
must use the same model and the same store:

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        vectorizer:
            documents:
                platform: 'ai.platform.cohere'
                model: 'embed-v4.0'
            queries:
                platform: 'ai.platform.cohere'
                model: 'embed-v4.0?input_type=search_query'

        indexer:
            articles:
                vectorizer: 'ai.vectorizer.documents'
                store: 'ai.store.chromadb.articles'

        retriever:
            articles:
                vectorizer: 'ai.vectorizer.queries'
                store: 'ai.store.chromadb.articles'

Examples
--------

See the `Cohere examples`_ for embeddings, chat, reranking and speech-to-text.

.. _`Cohere dashboard`: https://dashboard.cohere.com/api-keys
.. _`Cohere examples`: https://github.com/symfony/ai/tree/main/examples/cohere
