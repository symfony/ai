CHANGELOG
=========

1.0
---

 * Support `where`/`params` filtering for HybridQuery
 * [BC BREAK] Store a generated `search_tsv` column for text and hybrid queries, create a matching GIN index on that column, and reserve `search_tsv` as the vector field name; existing stores must upgrade their schema before text or hybrid queries
 * Allow passing a DSN instead of a `\PDO` instance to `Store`, with the `connectionOptions` argument for the credentials; the connection is opened on the first query
 * [BC BREAK] Replace the `vector_size`, `vector_type`, `index_method` and `index_opclass` options of `Store::setup()` by the `dimensions`, `vectorType`, `indexMethod` and `indexOpclass` arguments of `Store` and `StoreFactory`
 * [BC BREAK] Rename the `Distance` enum to `Metric`, and the `distance` argument of `Store` and `StoreFactory` to `metric`
 * Add `find` method
 * Add support for `SimilarQuery`, reading the vector of the document in the same SQL query as its neighbors

0.14
----

 * Add `count` method

0.11
----

 * [BC BREAK] Quote table and column name
   > Quoting an identifier also makes it case-sensitive, whereas unquoted names are always folded to lower case. For example, the identifiers FOO, foo, and "foo" are considered the same by PostgreSQL, but "Foo" and "FOO" are different from these three and each other. (The folding of unquoted names to lower case in PostgreSQL is incompatible with the SQL standard, which says that unquoted names should be folded to upper case. Thus, foo should be equivalent to "FOO" not "foo" according to the standard. If you want to write portable applications you are advised to always quote a particular name or never quote it.)

0.9
---
 * Introduce `StoreFactory`
 * Introduce a `lang` argument to configure the lang used in embeddings

0.1
---

 * Add the bridge
