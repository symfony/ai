Store Bridges
=============

Every store bridge is a separate Composer package that implements
:class:`Symfony\\AI\\Store\\StoreInterface`, and almost all of them additionally implement
:class:`Symfony\\AI\\Store\\ManagedStoreInterface` to create and drop their infrastructure.

This page lists all available bridges with their package name, a minimal standalone setup and the
matching ``AiBundle`` configuration. Bridges with additional setup requirements have a dedicated
page linked from their section.

.. note::

    The ``InMemory`` and ``Symfony Cache`` stores load all data into the memory of the PHP process
    during queries, so they can only be used when the dataset fits into the PHP memory limit.
    They are meant for development and testing.

.. note::

    Stores with an ``http_client`` option use the framework ``http_client`` service by default,
    and accept another service ID. When the address of the store is configured too (``endpoint``,
    ``dsn`` for ClickHouse, ``account_id`` for Cloudflare or ``url`` for Supabase), the store scopes
    the client to it and adds the API key. Otherwise, configure the base URI and the API key on the
    client itself. SurrealDB always needs its ``username`` and ``password``, because it uses them to
    sign in.

Local Stores
------------

InMemory
~~~~~~~~

Stores vectors in a PHP array. Data is not persisted and is lost when the PHP process ends. Ships
with the ``symfony/ai-store`` package, no additional dependency is required::

    use Symfony\AI\Store\InMemory\Store;

    $store = new Store();

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            memory:
                my_store:
                    strategy: 'cosine'

Symfony Cache
~~~~~~~~~~~~~

Stores vectors using a PSR-6 cache adapter. Persistence depends on the adapter that is used.

.. code-block:: terminal

    $ composer require symfony/ai-cache-store

::

    use Symfony\AI\Store\Bridge\Cache\Store;
    use Symfony\Component\Cache\Adapter\FilesystemAdapter;

    $store = new Store(new FilesystemAdapter());

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            cache:
                my_store:
                    service: 'cache.app'
                    cache_key: '_vectors'
                    strategy: 'cosine'

Both stores support configurable distance strategies, batched distance calculation and metadata
filtering - see :doc:`local` for the details.

Vektor
~~~~~~

File-based vector storage using `Vektor`_. The index is the storage directory itself.

.. code-block:: terminal

    $ composer require symfony/ai-vektor-store

::

    use Symfony\AI\Store\Bridge\Vektor\Store;

    $store = new Store('/path/to/var/share', dimensions: 1536);

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            vektor:
                my_store:
                    storage_path: '%kernel.project_dir%/var/share'
                    dimensions: 1536

.. note::

    Vektor supports neither removing documents in bulk nor listing them, so ``clear()`` recreates
    the storage directory.

SQL Databases
-------------

Postgres
~~~~~~~~

Vector storage using `pgvector`_, the PostgreSQL extension for vector similarity search.

.. code-block:: terminal

    $ composer require symfony/ai-postgres-store

**Requirements:** ``pgvector`` extension 0.5.0 or later (0.7.0 for ``halfvec`` and ``Metric::L1``),
PHP ``ext-pdo``

The table and index are created by ``setup()``::

    use Symfony\AI\Store\Bridge\Postgres\Metric;
    use Symfony\AI\Store\Bridge\Postgres\Store;
    use Symfony\AI\Store\Bridge\Postgres\StoreFactory;

    // the connection is opened on the first query
    $store = new Store('pgsql:host=localhost;dbname=mydb', 'documents', metric: Metric::Cosine, connectionOptions: [
        'db_username' => $user,
        'db_password' => $password,
    ]);

    // or from a PDO instance
    $pdo = new \PDO('pgsql:host=localhost;dbname=mydb', $user, $password);
    $store = StoreFactory::createStoreFromPdo($pdo, 'documents', vectorFieldName: 'embedding', metric: Metric::Cosine);

    // or from a Doctrine DBAL connection
    $store = StoreFactory::createStoreFromDbal($connection, 'documents', vectorFieldName: 'embedding', metric: Metric::Cosine);

**Available metrics:** ``Metric::Cosine``, ``Metric::InnerProduct``, ``Metric::L1``, ``Metric::L2`` (default)

``setup()`` creates a column with 1536 dimensions, change it with the ``dimensions`` argument.

The index is an HNSW index with the operator class of the metric (e.g. ``vector_cosine_ops``
for ``Metric::Cosine``). Queries can only use an index built for their metric. The
``indexMethod`` and ``indexOpclass`` arguments override them. The ``vectorType`` argument
accepts ``vector`` (default) and ``halfvec``, which can index up to 2,000 and 4,000 dimensions.

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            postgres:
                my_store:
                    dsn: '%env(DATABASE_URL)%'
                    # or a Doctrine DBAL connection service instead of a dsn:
                    # dbal_connection: 'doctrine.dbal.default_connection'
                    table_name: 'documents'
                    vector_field: 'embedding'
                    metric: 'cosine'
                    dimensions: 1536              # default: 1536
                    vector_type: 'vector'         # vector (default) or halfvec
                    index_method: 'hnsw'          # default: hnsw
                    # index_opclass: 'vector_cosine_ops' # default: the one of the metric

This store also supports hybrid vector and full-text search via
:class:`Symfony\\AI\\Store\\Query\\HybridQuery`, which uses the configured ``lang`` for the
text search configuration. ``TextQuery`` and ``HybridQuery`` accept the same parameterized
``where`` / ``params`` metadata filters as ``VectorQuery``, applied before ``ORDER BY`` / ``LIMIT``.

Full-Text Search
................

``setup()`` creates a stored generated column named ``search_tsv`` and a GIN index
on it, alongside the vector index. PostgreSQL computes this column from the
document's text using the store's configured ``lang``:

.. code-block:: sql

    to_tsvector('<lang>', COALESCE(metadata->>'_text', ''))

``TextQuery`` and ``HybridQuery`` reuse the stored value instead of parsing each
document's text on every search. The GIN index speeds up keyword matching in
``TextQuery`` and keyword-only hybrid queries (``semanticRatio = 0.0``). Mixed
hybrid queries still score all candidates, including those without matching
keywords; they benefit from the stored value without changing how results are ranked.

PostgreSQL updates ``search_tsv`` automatically when the document changes. Writes
still provide only the ID, metadata and embedding. The name ``search_tsv`` is
reserved and cannot be used as the vector field name.

Upgrading an Existing Table
...........................

Run ``setup()`` or apply an equivalent schema update before running text or hybrid
queries on an existing table. These queries read ``search_tsv`` and fail if the
column is missing. For existing tables, ``setup()`` adds it with:

.. code-block:: sql

    ALTER TABLE "<table>"
    ADD COLUMN IF NOT EXISTS "search_tsv" tsvector
    GENERATED ALWAYS AS (to_tsvector('<lang>', COALESCE(metadata->>'_text', ''))) STORED;

.. warning::

    Adding the stored column computes its value for every existing row and takes
    an ``ACCESS EXCLUSIVE`` lock, which blocks other access to the table. Plan this
    update for a suitable maintenance window. ``setup()`` does not replace live
    tables in the background.

If ``search_tsv`` already exists, ``setup()`` leaves it unchanged, including its
language. To change the language later, explicitly rebuild the column and its
GIN index; changing ``lang`` and calling ``setup()`` is not enough.

The index is named ``<table>_search_tsv_gin``. If that would exceed PostgreSQL's
63-byte identifier limit, the table name is replaced with a shortened SHA-256
hash of its full name.

The queries read ``search_tsv``, so an expression index on ``to_tsvector(...)``
created by hand is not used anymore. ``setup()`` does not remove it. Once the new
index is in place, you can remove it separately to avoid maintaining both indexes
on every write.

MariaDB
~~~~~~~

Vector storage using MariaDB's native ``VECTOR`` column type.

.. code-block:: terminal

    $ composer require symfony/ai-maria-db-store

**Requirements:** MariaDB 11.7+ (11.8+ for ``Metric::Distance``), PHP ``ext-pdo``

::

    use Symfony\AI\Store\Bridge\MariaDb\Metric;
    use Symfony\AI\Store\Bridge\MariaDb\Store;

    // the connection is opened on the first query
    $store = new Store('mysql:host=localhost;dbname=mydb', 'documents', 'embedding_idx', 'embedding', Metric::Cosine, connectionOptions: [
        'db_username' => $user,
        'db_password' => $password,
    ]);

    // or from a PDO instance
    $store = Store::fromPdo($pdo, 'documents', indexName: 'embedding_idx', vectorFieldName: 'embedding', metric: Metric::Cosine);

    // or from a Doctrine DBAL connection
    $store = Store::fromDbal($connection, 'documents', indexName: 'embedding_idx', vectorFieldName: 'embedding');

**Available metrics:** ``Metric::Cosine``, ``Metric::Euclidean`` (default), ``Metric::Distance``

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            mariadb:
                my_store:
                    # name of a Doctrine DBAL connection
                    connection: 'default'
                    table_name: 'documents'
                    index_name: 'embedding_idx'
                    vector_field_name: 'embedding'
                    metric: 'cosine'
                    dimensions: 1536              # default: 1536

SQLite
~~~~~~

Vector storage in a SQLite database, either with in-PHP distance calculation or with native vector
search through the `sqlite-vec`_ extension.

.. code-block:: terminal

    $ composer require symfony/ai-sqlite-store

**Requirements:** PHP ``ext-pdo_sqlite``

::

    use Symfony\AI\Store\Bridge\Sqlite\StoreFactory;

    $store = StoreFactory::create('sqlite:/path/to/store.db', 'documents');

    // or with the sqlite-vec extension for native vector search, if it is built into SQLite
    $store = StoreFactory::createVecStore('sqlite:/path/to/store.db', 'documents');

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            sqlite:
                my_store:
                    dsn: 'sqlite:%kernel.project_dir%/var/store.db'
                    # or the name of a Doctrine DBAL connection instead of a dsn:
                    # connection: 'default'
                    table_name: 'documents'
                    # cosine (default), angular, euclidean, manhattan or chebyshev
                    strategy: 'cosine'

                    # or with the sqlite-vec extension:
                    # vec: true
                    # metric: 'cosine' # or 'L2'
                    # dimensions: 1536

See :doc:`sqlite` for the differences between both stores and the ``sqlite-vec`` setup.

Doctrine
~~~~~~~~

Vector storage in a field of a Doctrine entity, on PostgreSQL with `pgvector`_, on MariaDB 11.7 or
newer or on SQLite with `sqlite-vec`_. Queries return the entities.

.. code-block:: terminal

    $ composer require symfony/ai-doctrine-store

::

    use Symfony\AI\Store\Bridge\Doctrine\Dbal\Metric;
    use Symfony\AI\Store\Bridge\Doctrine\OrmStore;

    $store = new OrmStore($entityManager, Article::class, Metric::Cosine);

**Available metrics:** ``Metric::Cosine`` (default), ``Metric::Euclidean``,
``Metric::InnerProduct`` (PostgreSQL only)

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            doctrine:
                articles:
                    entity: 'App\Entity\Article'
                    metric: 'cosine'

The store writes vectors only to existing entities. See :doc:`doctrine` for the entity mapping,
the column setup, embedding entities and how the write methods work.

Supabase
~~~~~~~~

Vector storage using `Supabase`_ with the ``pgvector`` extension through the REST API.

.. code-block:: terminal

    $ composer require symfony/ai-supabase-store

.. note::

    Unlike the Postgres store, Supabase requires manual setup of the database schema, because it
    does not allow arbitrary SQL execution through the REST API.

::

    use Symfony\AI\Store\Bridge\Supabase\StoreFactory;

    $store = StoreFactory::create(
        endpoint: 'https://your-project.supabase.co',
        apiKey: 'your-anon-key',
        table: 'documents',
        vectorFieldName: 'embedding',
        dimensions: 768,
        functionName: 'match_documents',
    );

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            supabase:
                my_store:
                    url: 'https://your-project.supabase.co'
                    api_key: '%env(SUPABASE_API_KEY)%'
                    # or a pre-scoped HTTP client service instead of url and api_key:
                    # http_client: 'app.supabase_client'
                    table: 'documents'
                    vector_field: 'embedding'
                    dimensions: 768
                    function_name: 'match_documents'

See :doc:`supabase` for the SQL that creates the table and the ``match_documents`` function.

Search Engines
--------------

Elasticsearch
~~~~~~~~~~~~~

Vector storage using the ``dense_vector`` field type of `Elasticsearch`_.

.. code-block:: terminal

    $ composer require symfony/ai-elasticsearch-store

The index is created by ``setup()``::

    use Symfony\AI\Store\Bridge\Elasticsearch\StoreFactory;

    $store = StoreFactory::create(
        'my_documents',
        'https://localhost:9200',
        vectorsField: '_vectors',
        dimensions: 1536,
        metric: 'cosine',
    );

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            elasticsearch:
                my_store:
                    endpoint: '%env(ELASTICSEARCH_URL)%'
                    # or a pre-scoped HTTP client service instead of an endpoint:
                    # http_client: 'app.elasticsearch_client'
                    index_name: 'my_documents'
                    vectors_field: '_vectors'
                    dimensions: 1536
                    metric: 'cosine'

OpenSearch
~~~~~~~~~~

Vector storage using the k-NN plugin of `OpenSearch`_.

.. code-block:: terminal

    $ composer require symfony/ai-open-search-store

The index is created by ``setup()``::

    use Symfony\AI\Store\Bridge\OpenSearch\StoreFactory;

    $store = StoreFactory::create(
        'my_documents',
        'https://localhost:9200',
        vectorsField: '_vectors',
        dimensions: 1536,
        metric: 'cosinesimil',
    );

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            opensearch:
                my_store:
                    endpoint: '%env(OPENSEARCH_URL)%'
                    # or a pre-scoped HTTP client service instead of an endpoint:
                    # http_client: 'app.opensearch_client'
                    index_name: 'my_documents'
                    vectors_field: '_vectors'
                    dimensions: 1536
                    metric: 'cosinesimil'

ManticoreSearch
~~~~~~~~~~~~~~~

Vector storage using `ManticoreSearch`_ with HNSW-based similarity search.

.. code-block:: terminal

    $ composer require symfony/ai-manticore-search-store

The table is created by ``setup()``::

    use Symfony\AI\Store\Bridge\ManticoreSearch\StoreFactory;

    $store = StoreFactory::create(
        'documents',
        'http://localhost:9308',
        field: '_vectors',
        type: 'hnsw',
        metric: 'cosine',
        dimensions: 1536,
        quantization: '8bit',
    );

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            manticoresearch:
                my_store:
                    endpoint: '%env(MANTICORESEARCH_URL)%'
                    # or a pre-scoped HTTP client service instead of an endpoint:
                    # http_client: 'app.manticoresearch_client'
                    table: 'documents'
                    field: '_vectors'
                    type: 'hnsw'
                    metric: 'cosine'
                    dimensions: 1536
                    quantization: '8bit'

Meilisearch
~~~~~~~~~~~

Vector storage using the vector search of `Meilisearch`_.

.. code-block:: terminal

    $ composer require symfony/ai-meilisearch-store

The index and its embedder settings are created by ``setup()``::

    use Symfony\AI\Store\Bridge\Meilisearch\StoreFactory;

    $store = StoreFactory::create(
        'documents',
        'http://localhost:7700',
        'your-api-key',
        embedder: 'default',
        vectorFieldName: '_vectors',
        dimensions: 1536,
        semanticRatio: 1.0,
    );

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            meilisearch:
                my_store:
                    endpoint: '%env(MEILISEARCH_URL)%'
                    api_key: '%env(MEILISEARCH_API_KEY)%'
                    index_name: 'documents'
                    embedder: 'default'
                    vector_field: '_vectors'
                    dimensions: 1536
                    semantic_ratio: 1.0

Typesense
~~~~~~~~~

Vector storage using the vector search of `Typesense`_.

.. code-block:: terminal

    $ composer require symfony/ai-typesense-store

The collection is created by ``setup()``::

    use Symfony\AI\Store\Bridge\Typesense\StoreFactory;

    $store = StoreFactory::create(
        'documents',
        'http://localhost:8108',
        'your-api-key',
        vectorFieldName: '_vectors',
        dimensions: 1536,
    );

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            typesense:
                my_store:
                    endpoint: '%env(TYPESENSE_URL)%'
                    api_key: '%env(TYPESENSE_API_KEY)%'
                    collection: 'documents'
                    vector_field: '_vectors'
                    dimensions: 1536

Vector Databases
----------------

Qdrant
~~~~~~

Vector storage using `Qdrant`_.

.. code-block:: terminal

    $ composer require symfony/ai-qdrant-store

The collection is created by ``setup()``::

    use Symfony\AI\Store\Bridge\Qdrant\StoreFactory;

    $store = StoreFactory::create(
        'my_documents',
        'http://localhost:6333',
        'your-api-key',
        dimensions: 1536,
        metric: 'Cosine',
    );

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            qdrant:
                my_store:
                    endpoint: '%env(QDRANT_URL)%'
                    api_key: '%env(QDRANT_API_KEY)%'
                    collection_name: 'my_documents'
                    dimensions: 1536
                    metric: 'Cosine'
                    async: false

Milvus
~~~~~~

Vector storage using `Milvus`_.

.. code-block:: terminal

    $ composer require symfony/ai-milvus-store

The collection is created by ``setup()``::

    use Symfony\AI\Store\Bridge\Milvus\StoreFactory;

    $store = StoreFactory::create(
        'my_database',
        'my_documents',
        'http://localhost:19530',
        'your-api-key',
        vectorFieldName: '_vectors',
        dimensions: 1536,
        metric: 'COSINE',
    );

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            milvus:
                my_store:
                    endpoint: '%env(MILVUS_URL)%'
                    api_key: '%env(MILVUS_API_KEY)%'
                    # or a pre-scoped HTTP client service instead of endpoint and api_key:
                    # http_client: 'app.milvus_client'
                    database: 'my_database'
                    collection: 'my_documents'
                    vector_field: '_vectors'
                    dimensions: 1536
                    metric: 'COSINE'

.. tip::

    Pass ``['forceDatabaseCreation' => true]`` to ``setup()`` to create the database as well.
    With the AI Bundle, run ``ai:store:setup <store> --option forceDatabaseCreation=true``.

Weaviate
~~~~~~~~

Vector storage using `Weaviate`_.

.. code-block:: terminal

    $ composer require symfony/ai-weaviate-store

The collection is created by ``setup()``::

    use Symfony\AI\Store\Bridge\Weaviate\StoreFactory;

    $store = StoreFactory::create('Document', 'http://localhost:8080', 'your-api-key');

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            weaviate:
                my_store:
                    endpoint: '%env(WEAVIATE_URL)%'
                    api_key: '%env(WEAVIATE_API_KEY)%'
                    collection: 'Document'

ChromaDB
~~~~~~~~

Vector storage using `Chroma`_.

.. code-block:: terminal

    $ composer require symfony/ai-chroma-db-store codewithkyrian/chromadb-php

**Additional dependency:** ``codewithkyrian/chromadb-php``

The collection is created by ``setup()``::

    use Codewithkyrian\ChromaDB\Factory;
    use Symfony\AI\Store\Bridge\ChromaDb\Store;

    $client = (new Factory())->withHost('localhost')->withPort(8000)->connect();
    $store = new Store($client, 'my_documents');

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            chromadb:
                my_store:
                    # service id of a Codewithkyrian\ChromaDB\Client
                    client: 'Codewithkyrian\ChromaDB\Client'
                    collection: 'my_documents'
                    # optional service implementing Codewithkyrian\ChromaDB\Embeddings\EmbeddingFunction,
                    # required to query the store with a TextQuery, which ChromaDB embeds client-side
                    embedding_function: 'app.chromadb.embedding_function'

Pinecone
~~~~~~~~

Vector storage using `Pinecone`_.

.. code-block:: terminal

    $ composer require symfony/ai-pinecone-store

::

    use Symfony\AI\Store\Bridge\Pinecone\Store;
    use Symfony\Component\HttpClient\HttpClient;

    $store = new Store(HttpClient::create(), 'your-api-key', 'my-index', namespace: 'default', limit: 3);

The store looks up the host of the index through the Pinecone control plane. To skip the lookup,
pass the ``indexHost`` argument.

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            pinecone:
                my_store:
                    api_key: '%env(PINECONE_API_KEY)%'
                    http_client: 'http_client'  # default: http_client
                    index_name: 'my-index'
                    namespace: 'default'
                    limit: 3
                    dimensions: 1536              # default: 1536
                    metric: cosine              # cosine, euclidean or dotproduct
                    cloud: aws
                    region: us-east-1

The ``ai:store:setup`` command creates a serverless index with these values. When you leave
them out, ``metric``, ``cloud`` and ``region`` default to ``cosine``, ``aws`` and ``us-west-2``.

MongoDB Atlas
~~~~~~~~~~~~~

Vector storage using `Atlas Vector Search`_.

.. code-block:: terminal

    $ composer require symfony/ai-mongo-db-store mongodb/mongodb

**Additional dependency:** ``mongodb/mongodb``, PHP ``ext-mongodb``

::

    use MongoDB\Client;
    use Symfony\AI\Store\Bridge\MongoDb\Store;

    $store = new Store(
        new Client('mongodb+srv://user:password@cluster.mongodb.net'),
        'my_database',
        'documents',
        'vector_index',
        vectorFieldName: 'vector',
        dimensions: 1536,
    );

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            mongodb:
                my_store:
                    # service id of a MongoDB\Client
                    client: 'MongoDB\Client'
                    database: 'my_database'
                    collection: 'documents'
                    index_name: 'vector_index'
                    vector_field: 'vector'
                    bulk_write: false
                    dimensions: 1536
                    metric: 'euclidean' # or 'cosine', 'dotProduct'

.. note::

    This bridge requires a MongoDB Atlas cluster or the ``mongodb-atlas-local`` Docker image.
    Self-hosted MongoDB deployments do not support Atlas Vector Search.

See :doc:`mongodb` for the vector search index definition and its setup options.

Cloud Services
--------------

Azure AI Search
~~~~~~~~~~~~~~~

Vector storage using `Azure AI Search`_.

.. code-block:: terminal

    $ composer require symfony/ai-azure-search-store

::

    use Symfony\AI\Store\Bridge\AzureSearch\StoreFactory;

    $store = StoreFactory::create(
        'my-index',
        'vector',
        'https://my-search.search.windows.net',
        'your-admin-api-key',
        '2023-11-01',
    );

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            azuresearch:
                my_store:
                    endpoint: '%env(AZURE_SEARCH_ENDPOINT)%'
                    api_key: '%env(AZURE_SEARCH_API_KEY)%'
                    api_version: '2023-11-01'
                    index_name: 'my-index'
                    vector_field: 'vector'

Queries return 5 results unless the ``limit`` option is passed. They use the HNSW
index of the vector field, so results are approximate; pass the ``exhaustive``
option to compare the vector with every document of the index instead, for
example to measure the recall of the approximate search::

    $results = $store->query(new VectorQuery($vector), ['limit' => 20]);
    $exact = $store->query(new VectorQuery($vector), ['limit' => 20, 'exhaustive' => true]);

.. note::

    Like Supabase, this store does not implement
    :class:`Symfony\\AI\\Store\\ManagedStoreInterface`: the index has to be created upfront,
    ``ai:store:setup`` does not work for it.

Cloudflare Vectorize
~~~~~~~~~~~~~~~~~~~~

Vector storage using `Cloudflare Vectorize`_.

.. code-block:: terminal

    $ composer require symfony/ai-cloudflare-store

The index is created by ``setup()``::

    use Symfony\AI\Store\Bridge\Cloudflare\StoreFactory;

    $store = StoreFactory::create(
        'my-index',
        'your-account-id',
        'your-api-token',
        dimensions: 1536,
        metric: 'cosine',
    );

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            cloudflare:
                my_store:
                    account_id: '%env(CLOUDFLARE_ACCOUNT_ID)%'
                    api_key: '%env(CLOUDFLARE_API_KEY)%'
                    index_name: 'my-index'
                    dimensions: 1536
                    metric: 'cosine'

.. note::

    The store returns the values and all metadata of the matches, so Vectorize
    accepts a ``limit`` of 50 at most, and of 49 for a ``SimilarQuery``, which
    also fetches the document itself. A larger ``limit`` throws an exception.
    Without ``limit``, Vectorize returns 5 matches.

S3 Vectors
~~~~~~~~~~

Vector storage using `S3 Vectors`_.

.. code-block:: terminal

    $ composer require symfony/ai-s3vectors-store

::

    use AsyncAws\S3Vectors\S3VectorsClient;
    use Symfony\AI\Store\Bridge\S3Vectors\Store;

    $store = new Store(new S3VectorsClient(), 'my-bucket', 'my-index', limit: 3);

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            s3vectors:
                my_store:
                    vector_bucket_name: 'my-bucket'
                    index_name: 'my-index'
                    limit: 3
                    configuration:
                        region: 'us-east-1'
                    dimensions: 1536              # default: 1536
                    metric: cosine              # cosine (default) or euclidean

See :doc:`s3-vectors` for the AWS credentials setup.

Other
-----

ClickHouse
~~~~~~~~~~

Vector storage using `ClickHouse`_.

.. code-block:: terminal

    $ composer require symfony/ai-click-house-store

The table is created by ``setup()``. Credentials can be passed as part of the DSN::

    use Symfony\AI\Store\Bridge\ClickHouse\StoreFactory;

    $store = StoreFactory::create(
        databaseName: 'default',
        tableName: 'documents',
        dsn: 'http://default:password@localhost:8123',
    );

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            clickhouse:
                my_store:
                    dsn: '%env(CLICKHOUSE_URL)%'
                    # or a pre-scoped HTTP client service instead of a dsn:
                    # http_client: 'app.clickhouse_client'
                    database: 'default'
                    table: 'documents'

.. note::

    Adding a document again keeps its previous versions, and nothing tells them apart, so ``find()`` may
    return any of them. Remove the document first to replace it.

Neo4j
~~~~~

Vector storage using the vector index of `Neo4j`_.

.. code-block:: terminal

    $ composer require symfony/ai-neo4j-store

The vector index is created by ``setup()``::

    use Symfony\AI\Store\Bridge\Neo4j\StoreFactory;

    $store = StoreFactory::create(
        'neo4j',
        'document_embeddings',
        'Document',
        'http://localhost:7474',
        'neo4j',
        'your-password',
        embeddingsField: 'embeddings',
        dimensions: 1536,
        metric: 'cosine',
    );

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            neo4j:
                my_store:
                    endpoint: '%env(NEO4J_URL)%'
                    username: '%env(NEO4J_USERNAME)%'
                    password: '%env(NEO4J_PASSWORD)%'
                    # or a pre-scoped HTTP client service instead of endpoint and credentials:
                    # http_client: 'app.neo4j_client'
                    database: 'neo4j'
                    vector_index_name: 'document_embeddings'
                    node_name: 'Document'
                    vector_field: 'embeddings'
                    dimensions: 1536
                    metric: 'cosine'

Redis Stack
~~~~~~~~~~~

Vector storage using the vector similarity search of `Redis`_.

.. code-block:: terminal

    $ composer require symfony/ai-redis-store

**Requirements:** Redis Stack (or the RediSearch module), PHP ``ext-redis``

The index is created by ``setup()``::

    use Symfony\AI\Store\Bridge\Redis\Metric;
    use Symfony\AI\Store\Bridge\Redis\Store;

    $redis = new \Redis();
    $redis->connect('127.0.0.1', 6379);

    $store = new Store($redis, 'my_index', keyPrefix: 'vector:', metric: Metric::Cosine);

**Available metrics:** ``Metric::Cosine`` (default), ``Metric::L2``, ``Metric::Ip``

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            redis:
                my_store:
                    connection_parameters:
                        host: '127.0.0.1'
                        port: 6379
                    # or a \Redis service instead of connection_parameters:
                    # client: 'app.redis'
                    index_name: 'my_index'
                    key_prefix: 'vector:'
                    metric: 'COSINE'
                    dimensions: 1536              # default: 1536

SurrealDB
~~~~~~~~~

Vector storage using the vector index of `SurrealDB`_.

.. code-block:: terminal

    $ composer require symfony/ai-surreal-db-store

The table and index are created by ``setup()``::

    use Symfony\AI\Store\Bridge\SurrealDb\StoreFactory;

    $store = StoreFactory::create(
        'my_namespace',
        'my_database',
        'root',
        'root',
        'http://localhost:8000',
        table: 'vectors',
        vectorFieldName: '_vectors',
        metric: 'cosine',
        dimensions: 1536,
    );

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        store:
            surrealdb:
                my_store:
                    endpoint: '%env(SURREALDB_URL)%'
                    username: '%env(SURREALDB_USER)%'
                    password: '%env(SURREALDB_PASSWORD)%'
                    namespace: 'my_namespace'
                    database: 'my_database'
                    table: 'vectors'
                    vector_field: '_vectors'
                    metric: 'cosine'
                    dimensions: 1536

.. tip::

    SurrealDB 3 doesn't create the namespace and database on first use. Pass
    ``['forceDatabaseCreation' => true]`` to ``setup()`` to create them as well. With the
    AI Bundle, run ``ai:store:setup <store> --option forceDatabaseCreation=true``.

.. caution::

    ``setup()`` creates an ``HNSW`` index. On SurrealDB 2, an ``MTREE`` index created
    by an earlier version returns no results, without an error. Recreate it as an
    ``HNSW`` index, see ``UPGRADE.md``.

.. toctree::
    :maxdepth: 1
    :hidden:

    local
    doctrine
    sqlite
    supabase
    mongodb
    s3-vectors

.. _`Vektor`: https://github.com/centamiv/vektor
.. _`pgvector`: https://github.com/pgvector/pgvector
.. _`sqlite-vec`: https://github.com/asg017/sqlite-vec
.. _`Supabase`: https://supabase.com/
.. _`Elasticsearch`: https://www.elastic.co/elasticsearch
.. _`OpenSearch`: https://opensearch.org/
.. _`ManticoreSearch`: https://manticoresearch.com/
.. _`Meilisearch`: https://www.meilisearch.com/
.. _`Typesense`: https://typesense.org/
.. _`Qdrant`: https://qdrant.tech/
.. _`Milvus`: https://milvus.io/
.. _`Weaviate`: https://weaviate.io/
.. _`Chroma`: https://www.trychroma.com/
.. _`Pinecone`: https://www.pinecone.io/
.. _`Atlas Vector Search`: https://www.mongodb.com/products/platform/atlas-vector-search
.. _`Azure AI Search`: https://azure.microsoft.com/products/ai-services/ai-search
.. _`Cloudflare Vectorize`: https://developers.cloudflare.com/vectorize/
.. _`S3 Vectors`: https://docs.aws.amazon.com/AmazonS3/latest/userguide/s3-vectors.html
.. _`ClickHouse`: https://clickhouse.com/
.. _`Neo4j`: https://neo4j.com/
.. _`Redis`: https://redis.io/docs/latest/develop/interact/search-and-query/advanced-concepts/vectors/
.. _`SurrealDB`: https://surrealdb.com/
