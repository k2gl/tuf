# k2gl/tuf

[![CI](https://img.shields.io/github/actions/workflow/status/k2gl/tuf/ci.yml?branch=main&label=CI&logo=github)](https://github.com/k2gl/tuf/actions/workflows/ci.yml)
[![Latest Stable Version](https://img.shields.io/packagist/v/k2gl/tuf?logo=packagist&logoColor=white)](https://packagist.org/packages/k2gl/tuf)
[![Total Downloads](https://img.shields.io/packagist/dt/k2gl/tuf?logo=packagist&logoColor=white)](https://packagist.org/packages/k2gl/tuf)
[![PHPStan Level](https://img.shields.io/badge/PHPStan-level%209-2a5ea7?logo=php&logoColor=white)](https://phpstan.org)
[![License](https://img.shields.io/packagist/l/k2gl/tuf?color=yellowgreen)](https://packagist.org/packages/k2gl/tuf)

A fail-closed TUF (The Update Framework) client for PHP. Starting from an embedded
`root.json` trust anchor, it refreshes signed metadata in the order the spec mandates and
downloads targets, every byte verified against threshold-signed metadata or it throws.

The motivating use case is fetching Sigstore's `trusted_root.json` securely, but
the client is a complete, general TUF implementation with no Sigstore specifics
baked in.

## What it guarantees

Refreshing and downloading enforce, in order and fail-closed, the TUF client
workflow:

1. **Root** — each new root is signed by the threshold of keys of *both* the
   currently trusted root and the new one, and its version increases by exactly
   one (key-compromise and rollback protection).
2. **Timestamp** — signed by the root's timestamp role; neither its version nor
   the snapshot version it points at may roll back.
3. **Snapshot** — matches the length and hashes the timestamp recorded, is signed
   by the root's snapshot role, matches the version the timestamp points at, and
   never rolls back or drops any targets metadata.
4. **Targets** — match the length and hashes the snapshot recorded, signed by the
   delegating role, version matching the snapshot.
5. **Target files** — verified against the length and hashes in the trusted
   targets metadata before the bytes are handed back.

Anything missing, expired, mis-versioned, or insufficiently signed throws. There
is no "best effort" path.

## Install

```bash
composer require k2gl/tuf
```

Requires PHP 8.1+ and `ext-json`. For signature verification, enable the
extension matching the repository's key schemes:

- `ext-sodium` for `ed25519` keys;
- `ext-openssl` for `ecdsa-sha2-nistp256` and `rsassa-pss-sha256` keys.

Any other scheme, an unloadable key, or a malformed signature simply does not
count toward a threshold (fail-closed).

## Usage

You supply the initial `root.json` (the trust anchor — ship it with your
application) and the repository URLs. The updater does the rest.

```php
use K2gl\Tuf\Updater;
use K2gl\Tuf\HttpFetcher;
use K2gl\Tuf\Exception\TufException;

$updater = new Updater(
    trustedRoot:     file_get_contents(__DIR__ . '/root.json'),
    metadataBaseUrl: 'https://tuf-repo-cdn.sigstore.dev',
    targetBaseUrl:   'https://tuf-repo-cdn.sigstore.dev/targets',
    fetcher:         new HttpFetcher(),
);

try {
    $updater->refresh();

    $info = $updater->getTargetInfo('trusted_root.json');

    if ($info === null) {
        throw new RuntimeException('Target is not listed in trusted metadata.');
    }
    $trustedRootJson = $updater->downloadTarget($info); // verified bytes
} catch (TufException $e) {
    // Trust could not be established — fail closed.
    throw $e;
}
```

`getTargetInfo()` walks delegations depth-first (honouring terminating
delegations), fetching delegated targets metadata as needed, and returns `null`
when no trusted role vouches for the path. `downloadTarget()` re-verifies the
content's length and hashes before returning it.

## Keeping it offline (bring your own fetcher)

The network is reached only through the `Fetcher` interface, so the trust logic
itself is pure. Point the client at a local mirror, an HTTP client you already
use, or a fully in-memory source by implementing one method:

```php
use K2gl\Tuf\Fetcher;
use K2gl\Tuf\Exception\DownloadException;

final class MirrorFetcher implements Fetcher
{
    public function fetch(string $url, int $maxLength): string
    {
        // Return at most $maxLength bytes, or throw DownloadException
        // (including for "not found", which ends the root version chain).
    }
}
```

## The trust anchor

The security of the whole chain rests on the initial `root.json` you embed: it is
the one piece that is trusted a priori. Ship it with your application and update
it deliberately. Its own expiry is intentionally not enforced on load — the
refresh immediately walks the root version chain to the latest — but every other
piece of metadata must be current.

## Preserving rollback protection across restarts

Reuse the same `Updater` for successive refreshes. To carry version history
across processes, save the verified root, timestamp and snapshot together after
each successful refresh. Start with your embedded root only on first use.

```php
// On subsequent runs, read the last trusted state from protected local storage.
$updater = Updater::fromTrustedState(
    trustedState: $savedState,
    metadataBaseUrl: $metadataUrl,
    targetBaseUrl: $targetsUrl,
    fetcher: $fetcher,
);
$updater->refresh();
$stateToPersist = $updater->getTrustedStateBytes();
```

The application owns storage. Protect each repository's state like the embedded
root and [replace it atomically](docs/managing-trusted-root.md). Stop on a read,
validation or write failure. Reverting to a previous file also reverts its
version history. Restored versions constrain the next update even after the
saved metadata expires. Always call `refresh()` before querying targets.

## Persisting a rotated root

`getTrustedRootBytes()` exports the latest verified root for applications
that manage root rotation separately. A new client initialized with just
that root starts without timestamp, snapshot or targets version history.
When migrating from a root-only file, initialize once with the latest trusted
root and save full state after the first successful update.

## Lower-level API

For advanced or fully offline use, `TrustedMetadataSet` is the verification core
without any I/O: construct it with a trusted root and feed it metadata bytes
(`updateRoot()`, `updateTimestamp()`, `updateSnapshot()`, `updateTargets()`,
`updateDelegatedTargets()`) in workflow order. It applies exactly the checks
listed above and exposes the verified `Root`, `Timestamp`, `Snapshot` and
`Targets` value objects from `K2gl\Tuf\Metadata`.

## Exceptions

Everything thrown implements `K2gl\Tuf\Exception\TufException`:

- `UnsignedMetadataException` — a role's signature threshold was not met.
- `BadVersionException` — a version rollback or a version that disagrees with its
  referring metadata.
- `ExpiredMetadataException` — metadata is past its expiry.
- `LengthOrHashMismatchException` — a downloaded file does not match the trusted
  length or hashes.
- `DownloadException` — a file could not be fetched.
- `RepositoryException` — metadata is malformed or otherwise inconsistent.

## Further reading

- [Managing verified root rotation](docs/managing-trusted-root.md)

## License

MIT — see [LICENSE](LICENSE). An independent, clean-room implementation of the
TUF specification.
