CHANGELOG
=========

1.0
---

 * Declare the reading tools as read-only, and the tools that overwrite or delete files as destructive with `Effect`, and `filesystem_append` and `filesystem_mkdir` as having none of them
 * Let `PathSecurityException` and `OperationNotPermittedException` extend the `RuntimeException` of the Agent component

0.4
---

 * Add the bridge
