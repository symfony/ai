CHANGELOG
=========

1.0
---

 * Add the bridge
 * Add `Mirror\MirrorListener` and `Mirror\EntityRetriever`, mirroring entities with `#[Embedding]` on the class into any store and loading them for the hits
 * Add the `where`, `params` and `paramTypes` options to `OrmStore::query()` to filter the entities with a DQL condition
 * Add the `includeText` option to `OrmStore::query()` to skip building the text of the hits
 * Accept associations in the `from` option of `#[Embedding]`, embedding the entities on both sides of an association again when it changes
