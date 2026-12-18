# Managing verified root rotation

Ship an initial root obtained through a trusted distribution channel. Configure
the updater with that root and the repository's metadata and target locations.
Call `refresh()` before resolving a target, and use `downloadTarget()` to obtain
its verified contents.

For a long-running application or repeated offline verification, retain the latest
trusted root returned by `getTrustedRootBytes()` after a successful refresh.
Store it in an application-controlled location with restricted write access. When
updating the persisted root, write to a temporary file in the same directory and
atomically rename it after the write succeeds. Coordinate updates when several
processes share the file.

On the next run, load the persisted root. Keep the previous trusted file if a
refresh or write fails. A root fetched directly from an arbitrary URL has no
established chain of trust until the updater verifies the rotation.

See [persisting a rotated root](../README.md#persisting-a-rotated-root) and the
[fetcher interface](../README.md#keeping-it-offline-bring-your-own-fetcher) for
integrating the updater with local mirrors or a custom HTTP client.
