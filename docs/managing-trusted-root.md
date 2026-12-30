# Managing verified root rotation

Ship an initial root obtained through a trusted distribution channel. Configure
the updater with that root and the repository's metadata and target locations.
Call `refresh()` before resolving a target, and use `downloadTarget()` to obtain
its verified contents.

After each successful refresh, persist the bytes from `getTrustedStateBytes()`
before using targets. These contain the latest trusted root, timestamp and
snapshot, including versions of delegated roles listed in the snapshot.

Keep one state file per repository in a private application directory. Use a
single writer or lock the entire read, refresh and replace operation. Write
the complete state to a temporary file in that directory, check the byte
count, flush the file, and atomically rename it over the previous file. Keep
the previous file and abort if refreshing or writing fails.

Pass the saved bytes to `Updater::fromTrustedState()` on the next run. The stored
root is a trust anchor. Protect the file against replacement, deletion and
restoration of older copies. Treat missing state after initialization or a
failed import as an error requiring recovery from trusted storage.

See [preserving rollback protection](../README.md#preserving-rollback-protection-across-restarts) and the
[fetcher interface](../README.md#keeping-it-offline-bring-your-own-fetcher) for
integrating the updater with local mirrors or a custom HTTP client.
