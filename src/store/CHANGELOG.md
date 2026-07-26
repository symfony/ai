CHANGELOG
=========

1.0
---

 * Add the `platform_options` option to `Retriever::retrieve()`, forwarded to the vectorizer instead of the store
 * [BC BREAK] Add an `$options` argument to `StoreInterface::add()`, and add `StoreOptions::HTTP_OPTIONS`, which the Neo4j, Typesense, SurrealDb, Cloudflare, OpenSearch, ClickHouse, AzureSearch and Supabase stores apply to the HTTP requests of `add()`, `remove()`, `clear()`, `find()` and `query()`
 * Add `Document\Transformer\RegexSplitTransformer` to split documents on a regex pattern
 * Add the `limit` option to cap the number of documents returned by `StoreInterface::query()`, and pass it from `ai:store:retrieve`
 * [BC BREAK] Rename the `maxItems` option of `InMemory\Store::query()` to `limit`
 * [BC BREAK] Rename the `topK` option read by `EventListener\RerankerListener` to `limit`, as well as the `topK` arguments of its constructor and of `Reranker\RerankerInterface::rerank()`
 * Add the `overFetchFactor` argument to `CombinedStore` to fetch more documents from the sub-stores of a hybrid query than its `limit`
 * [BC BREAK] Rename the `maxItems` argument of `Distance\DistanceCalculator::calculate()` to `limit`
 * Add the `overFetchFactor` argument to `EventListener\RerankerListener`, registered on `PreQueryEvent` as well it fetches that many times the `limit` from the store before reranking
 * [BC BREAK] Rename `Document\EmbeddableDocumentInterface` to `Document\DocumentInterface`
 * Add `--option` to the `ai:store:setup` and `ai:store:drop` commands to pass runtime options to the store
 * [BC BREAK] Remove the setup options argument of `Command\SetupStoreCommand`, use `--option` instead
 * Add `Bridge\Doctrine\OrmStore`, keeping vectors in an `#[Embedding]` field of a Doctrine entity, embedding entities in batches or on flush, and returning entities when queried, on PostgreSQL/pgvector, SQLite/sqlite-vec and MariaDB 11.7
 * Accept any `IndexerInterface` in `Indexer\ConfiguredSourceIndexer`, not only a `SourceIndexer`
 * Add interactive selection of the store, indexer or retriever to the `ai:store:*` commands, proposing the closest matches for unknown names
 * Ask for confirmation in `ai:store:drop` and `ai:store:clear` when running interactively without `--force`
 * Add `Bridge\Doctrine\Mirror\MirrorListener` and `Bridge\Doctrine\Mirror\EntityRetriever`, mirroring entities with `#[Embedding]` on the class into any store and loading them for the hits
 * [BC BREAK] Add `find` method to `StoreInterface`, returning a document by id
 * Add `Query\SimilarQuery` to search for the documents nearest to a document of the store
 * Add `SimilarQueryTrait` to answer a `SimilarQuery` with a vector query on the vector of the document
 * Let `Exception\UnsupportedQueryTypeException` implement `Exception\ExceptionInterface`, like all exceptions of the component
 * [BC BREAK] Throw exceptions of the component instead of those of the HTTP client in the AzureSearch, ClickHouse, Elasticsearch, ManticoreSearch, Meilisearch, Milvus, Neo4j, OpenSearch, Pinecone, Qdrant, SurrealDb, Typesense and Weaviate stores

0.14
----

 * `Indexer\SourceIndexer` now passes its options to the loader as well as to the document processor
 * [BC BREAK] Accept and return `Platform\Vector\VectorInterface` in `Query\VectorQuery` and `Query\HybridQuery` instead of the final `Platform\Vector\Vector` class
 * [BC BREAK] Type stores, retrievers, rerankers and vectorizers against the new `Document\VectorDocumentInterface` instead of the final `Document\VectorDocument` class
 * [BC BREAK] Add `count` method to `StoreInterface`, which now extends `\Countable`



0.11
----

 * [BC BREAK] Add `StoreInterface::clear()` method to remove all documents from a store while keeping table, index or collection intact
 * Add `ai:store:clear` command to remove all documents from a store
 * Add `DirectoryLoader` that scans a directory and delegates each file to a per-extension sub-loader, with optional recursion
 * `Vectorizer` now always sends a single batched `Platform::invoke()` call when vectorizing multiple strings or documents, instead of consulting the model catalog and falling back to one call per item

0.9
---

 * Add `maxDepth` constructor parameter to `RstToctreeLoader` to limit toctree recursion depth

0.8
---

 * [BC BREAK] Change `public array $calls` to `private array $calls` in `TraceableStore` - use `getCalls()` instead

0.7
---

 * Add `TraceableStore` profiler decorator moved from AI Bundle
 * Add `RstLoader` and `RstToctreeLoader` for loading RST files and following toctree directives
 * Add pre-query event dispatching for query enhancement before vectorization
 * Add platform-based `Reranker` for cross-encoder reranking via `PlatformInterface`
 * Add `CombinedStore` combining vector and text stores with Reciprocal Rank Fusion (RRF)
 * [BC BREAK] Add `?EventDispatcherInterface $eventDispatcher` as 3rd constructor parameter of `Retriever` (before `$logger`)
 * Add automatic text content preservation in `Vectorizer` metadata
 * Add batch processing in `DistanceCalculator` for local vector stores

0.6
---

 * Add `SummaryGeneratorTransformer` for generating LLM-based summaries of documents

0.4
---

 * Add `CsvLoader` for loading documents from CSV files
 * Add `StoreInterface::remove()` method
 * Add `SourceIndexer` for indexing from sources (file paths, URLs, etc.) using a `LoaderInterface`
 * Add `DocumentIndexer` for indexing documents directly without a loader
 * Add `ConfiguredSourceIndexer` decorator for pre-configuring default sources on `SourceIndexer`
 * [BC BREAK] Remove `Indexer` class - use `SourceIndexer` or `DocumentIndexer` instead
 * [BC BREAK] Change `IndexerInterface::index()` signature - input parameter is no longer nullable
 * [BC BREAK] Remove `Uuid` as possible type for `TextDocument::id` and `VectorDocument::id`, use `string` or `int` instead
 * [BC BREAK] `Symfony\AI\Store\Document\EmbeddableDocumentInterface::getId()` now returns `string|int` instead of `mixed`
 * [BC BREAK] Reduce visibility of `VectorDocument` and `RssItem` properties to `private` and add getters
 * Add `MarkdownLoader`
 * Add `JsonFileLoader`
 * Add `ResetInterface` support to in-memory store

0.3
---

 * Add support for more types (`int`, `string`) on `VectorDocument` and `TextDocument`
 * [BC BREAK] Store Bridges don't auto-cast the document `$id` property to `uuid` anymore

0.2
---

 * [BC BREAK] Change `StoreInterface::add()` from variadic to accept array and `VectorDocument`

0.1
---

 * Add the component
