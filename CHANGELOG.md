# Changelog

## Unreleased

- Reject expired top-level and delegated targets metadata.
- Preserve rollback checks across successive refreshes on the same `Updater`.
- Carry rollback checks across restarts with `Updater::getTrustedStateBytes()`
  and `Updater::fromTrustedState()`. Applications that persist only the root
  should migrate to saving the full state after each successful refresh.

Thanks to Dickson Wu (SEAL & CertiK) for reporting both issues and co-authoring
the regression tests for repeated refresh and targets expiry.

## 1.2.0

- **Expose the trusted root's raw bytes.** `TrustedMetadataSet::rootBytes()` and
  `Updater::getTrustedRootBytes()` return the currently trusted root exactly as
  verified, including after any rotation performed during `refresh()`. Lets a
  caller persist the latest root locally (spec 5.3.11) instead of always
  starting the next refresh from an old embedded one.

## 1.1.0

- **RSASSA-PSS signature verification.** The `rsassa-pss-sha256` key scheme is now
  verified (EMSA-PSS-VERIFY per RFC 8017 — SHA-256, MGF1-SHA256, 32-byte salt, the
  parameters securesystemslib signs with), using `ext-openssl` only, so the package
  keeps its zero-dependency footprint. Such signatures previously did not count
  toward a threshold.

## 1.0.0

First public release: a minimal, fail-closed TUF (The Update Framework) client.

- **`Updater`** — runs the full TUF client workflow against a repository: walks
  the root version chain, then verifies timestamp, snapshot and targets metadata,
  and resolves and downloads individual targets (with delegation traversal),
  verifying every byte against threshold-signed metadata. Throws on any failure.
- **`TrustedMetadataSet`** — the I/O-free verification core: holds the trusted
  root, timestamp, snapshot and targets, and applies the specification's checks
  (threshold signatures, rollback/version, expiry, length/hashes) in order as new
  metadata is fed in.
- **Metadata model** (`K2gl\Tuf\Metadata`) — typed, validated value objects for
  `Root`, `Timestamp`, `Snapshot`, `Targets`, plus `Key`, `Role`,
  `DelegatedRole`, `Delegations`, `MetaFile` and `TargetFile`, with canonical-JSON
  signature verification.
- **`Fetcher`** interface with a default `HttpFetcher`, isolating all network
  access so the client can be pointed at any source or run fully offline.
- Signature schemes: `ed25519` (via `ext-sodium`) and `ecdsa-sha2-nistp256` (via
  `ext-openssl`). `rsassa-pss-sha256` is not verified and never counts toward a
  threshold (fail-closed).
- Every error implements `K2gl\Tuf\Exception\TufException`:
  `UnsignedMetadataException`, `BadVersionException`, `ExpiredMetadataException`,
  `LengthOrHashMismatchException`, `DownloadException` and `RepositoryException`.
