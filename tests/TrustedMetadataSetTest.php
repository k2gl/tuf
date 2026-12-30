<?php

declare(strict_types=1);

namespace K2gl\Tuf\Tests;

use K2gl\Tuf\Exception\BadVersionException;
use K2gl\Tuf\Exception\ExpiredMetadataException;
use K2gl\Tuf\Exception\LengthOrHashMismatchException;
use K2gl\Tuf\Exception\UnsignedMetadataException;
use K2gl\Tuf\Tests\Support\Meta;
use K2gl\Tuf\Tests\Support\RepoBuilder;
use K2gl\Tuf\Tests\Support\SigningKey;
use K2gl\Tuf\TrustedMetadataSet;
use PHPUnit\Framework\TestCase;
use LogicException;

use function K2gl\PHPUnitFluentAssertions\fact;

final class TrustedMetadataSetTest extends TestCase
{
    public function testHappyPathLoadsAllRoles(): void
    {
        $repo = new RepoBuilder;
        $set = new TrustedMetadataSet($repo->rootDoc());
        $set->updateTimestamp($repo->timestampDoc());
        $set->updateSnapshot($repo->snapshotDoc());
        $targets = $set->updateTargets($repo->targetsDoc());

        fact($targets->target('trusted_root.json'))->notNull();
        fact($set->targets())->is($targets);
    }

    public function testUpdateRootAcceptsNextVersion(): void
    {
        $repo = new RepoBuilder;
        $set = new TrustedMetadataSet($repo->rootDoc());

        $repo->rootVersion = 2;
        $root = $set->updateRoot($repo->rootDoc());

        fact($root->version)->is(2);
        fact($set->root()->version)->is(2);
    }

    public function testRootBytesTracksTheCurrentlyTrustedRoot(): void
    {
        $repo = new RepoBuilder;
        $rootV1 = $repo->rootDoc();
        $set = new TrustedMetadataSet($rootV1);

        fact($set->rootBytes())->is($rootV1);

        $repo->rootVersion = 2;
        $rootV2 = $repo->rootDoc();
        $set->updateRoot($rootV2);

        fact($set->rootBytes())->is($rootV2);
    }

    public function testUpdateRootRejectsNonConsecutiveVersion(): void
    {
        // arrange
        $repo = new RepoBuilder;
        $set = new TrustedMetadataSet($repo->rootDoc());
        $repo->rootVersion = 3;

        // act + assert
        fact(static fn () => $set->updateRoot($repo->rootDoc()))->throws(BadVersionException::class);
    }

    public function testUpdateRootRequiresBothOldAndNewKeys(): void
    {
        $repo = new RepoBuilder;
        $set = new TrustedMetadataSet($repo->rootDoc());

        $oldRootKey = $repo->rootKey;
        $repo->rootKey = SigningKey::generate(); // rotate the root key
        $repo->rootVersion = 2;

        // Signed only by the new key: the old root's threshold is not met.
        fact(fn () => $set->updateRoot($repo->rootDoc([$repo->rootKey])))->throws(UnsignedMetadataException::class);

        // Signed only by the old key: the new root's threshold is not met.
        fact(fn () => $set->updateRoot($repo->rootDoc([$oldRootKey])))->throws(UnsignedMetadataException::class);

        // Signed by both: accepted.
        $root = $set->updateRoot($repo->rootDoc([$oldRootKey, $repo->rootKey]));
        fact($root->version)->is(2);
    }

    public function testCannotUpdateRootAfterTimestamp(): void
    {
        // arrange
        $repo = new RepoBuilder;
        $set = new TrustedMetadataSet($repo->rootDoc());
        $set->updateTimestamp($repo->timestampDoc());
        $repo->rootVersion = 2;

        // act + assert
        fact(static fn () => $set->updateRoot($repo->rootDoc()))->throws(LogicException::class);
    }

    public function testExpiredRootRejectedAtTimestampUpdate(): void
    {
        // arrange
        $repo = new RepoBuilder;
        $repo->rootExpires = '2000-01-01T00:00:00Z';
        $set = new TrustedMetadataSet($repo->rootDoc()); // initial root: expiry not checked

        // act + assert
        fact(static fn () => $set->updateTimestamp($repo->timestampDoc()))->throws(ExpiredMetadataException::class);
    }

    public function testTimestampVersionRollbackRejected(): void
    {
        // arrange
        $repo = new RepoBuilder;
        $set = new TrustedMetadataSet($repo->rootDoc());
        $repo->timestampVersion = 2;
        $set->updateTimestamp($repo->timestampDoc());
        $repo->timestampVersion = 1;

        // act + assert
        fact(static fn () => $set->updateTimestamp($repo->timestampDoc()))->throws(BadVersionException::class);
    }

    public function testTimestampSnapshotRollbackRejected(): void
    {
        // arrange
        $repo = new RepoBuilder;
        $set = new TrustedMetadataSet($repo->rootDoc());
        $repo->snapshotVersion = 2;
        $repo->timestampVersion = 1;
        $set->updateTimestamp($repo->timestampDoc());
        $repo->snapshotVersion = 1;
        $repo->timestampVersion = 2;

        // act + assert
        fact(static fn () => $set->updateTimestamp($repo->timestampDoc()))->throws(BadVersionException::class);
    }

    public function testSnapshotLengthOrHashMismatchRejected(): void
    {
        // arrange
        $repo = new RepoBuilder;
        $set = new TrustedMetadataSet($repo->rootDoc());
        $set->updateTimestamp($repo->timestampDoc());

        // act + assert
        // Different bytes than the timestamp committed to.
        fact(static fn () => $set->updateSnapshot($repo->snapshotDoc() . ' '))->throws(LengthOrHashMismatchException::class);
    }

    public function testSnapshotVersionMustMatchTimestamp(): void
    {
        $repo = new RepoBuilder;
        $set = new TrustedMetadataSet($repo->rootDoc());

        $snapshot = $repo->snapshotDoc();
        $timestamp = Meta::document([
            '_type' => 'timestamp',
            'spec_version' => '1.0.0',
            'version' => 1,
            'expires' => '2099-01-01T00:00:00Z',
            'meta' => [
                'snapshot.json' => [
                    'version' => 99, // disagrees with the snapshot's own version (1)
                    'length' => \strlen($snapshot),
                    'hashes' => ['sha256' => Meta::sha256($snapshot)],
                ],
            ],
        ], $repo->timestampKey);
        $set->updateTimestamp($timestamp);

        // act + assert
        fact(static fn () => $set->updateSnapshot($snapshot))->throws(BadVersionException::class);
    }

    public function testSnapshotTargetsRollbackRejected(): void
    {
        // arrange
        $repo = new RepoBuilder;
        $set = new TrustedMetadataSet($repo->rootDoc());

        // Timestamp constrains only the snapshot version (no length/hashes), so
        // two different snapshots of that version can both be offered.
        $set->updateTimestamp(Meta::document([
            '_type' => 'timestamp',
            'spec_version' => '1.0.0',
            'version' => 1,
            'expires' => '2099-01-01T00:00:00Z',
            'meta' => ['snapshot.json' => ['version' => 5]],
        ], $repo->timestampKey));

        $set->updateSnapshot($this->snapshotWithTargetsVersion($repo, 5, 2)); // trusted: targets v2

        // act + assert
        // A second snapshot of the same version that rolls targets back to v1.
        fact(fn () => $set->updateSnapshot($this->snapshotWithTargetsVersion($repo, 5, 1)))->throws(BadVersionException::class);
    }

    private function snapshotWithTargetsVersion(RepoBuilder $repo, int $snapshotVersion, int $targetsVersion): string
    {
        return Meta::document([
            '_type' => 'snapshot',
            'spec_version' => '1.0.0',
            'version' => $snapshotVersion,
            'expires' => '2099-01-01T00:00:00Z',
            'meta' => ['targets.json' => ['version' => $targetsVersion]],
        ], $repo->snapshotKey);
    }

    public function testExpiredTimestampRejectedAtSnapshotUpdate(): void
    {
        // arrange
        $repo = new RepoBuilder;
        $repo->timestampExpires = '2000-01-01T00:00:00Z';
        $set = new TrustedMetadataSet($repo->rootDoc());
        $set->updateTimestamp($repo->timestampDoc()); // loading an expired timestamp is allowed

        // act + assert
        fact(static fn () => $set->updateSnapshot($repo->snapshotDoc()))->throws(ExpiredMetadataException::class);
    }

    public function testExpiredSnapshotRejectedAtTargetsUpdate(): void
    {
        // arrange
        $repo = new RepoBuilder;
        $repo->snapshotExpires = '2000-01-01T00:00:00Z';
        $set = new TrustedMetadataSet($repo->rootDoc());
        $set->updateTimestamp($repo->timestampDoc());
        $set->updateSnapshot($repo->snapshotDoc()); // loading an expired snapshot is allowed

        // act + assert
        fact(static fn () => $set->updateTargets($repo->targetsDoc()))->throws(ExpiredMetadataException::class);
    }

    public function testDelegatedTargetsMustHaveTheirOwnUnexpiredMetadata(): void
    {
        $repo = new RepoBuilder;
        $key = SigningKey::generate();
        $set = new TrustedMetadataSet($repo->rootDoc());
        $set->updateTimestamp(Meta::document([
            '_type' => 'timestamp',
            'spec_version' => '1.0.0',
            'version' => 1,
            'expires' => $repo->timestampExpires,
            'meta' => ['snapshot.json' => ['version' => 1]],
        ], $repo->timestampKey));
        $set->updateSnapshot(Meta::document([
            '_type' => 'snapshot',
            'spec_version' => '1.0.0',
            'version' => 1,
            'expires' => $repo->snapshotExpires,
            'meta' => ['targets.json' => ['version' => 1], 'packages.json' => ['version' => 1]],
        ], $repo->snapshotKey));
        $set->updateTargets(Meta::document([
            '_type' => 'targets',
            'spec_version' => '1.0.0',
            'version' => 1,
            'expires' => $repo->targetsExpires,
            'targets' => $repo->targets,
            'delegations' => [
                'keys' => [$key->keyid => $key->keyObject()],
                'roles' => [[
                    'name' => 'packages',
                    'keyids' => [$key->keyid],
                    'threshold' => 1,
                    'paths' => ['packages/*'],
                    'terminating' => false,
                ]],
            ],
        ], $repo->targetsKey));
        $repo->targetsExpires = '2000-01-01T00:00:00Z';
        $expired = $repo->targetsDoc($key);

        fact(static fn () => $set->updateDelegatedTargets($expired, 'packages', 'targets'))->throws(ExpiredMetadataException::class);
        fact($set->targets('packages'))->null();
    }

    public function testTargetsVersionMustMatchSnapshot(): void
    {
        $repo = new RepoBuilder;
        $set = new TrustedMetadataSet($repo->rootDoc());

        $targets = $repo->targetsDoc();
        $snapshot = Meta::document([
            '_type' => 'snapshot',
            'spec_version' => '1.0.0',
            'version' => 1,
            'expires' => '2099-01-01T00:00:00Z',
            'meta' => [
                'targets.json' => [
                    'version' => 99, // disagrees with the targets' own version (1)
                    'length' => \strlen($targets),
                    'hashes' => ['sha256' => Meta::sha256($targets)],
                ],
            ],
        ], $repo->snapshotKey);
        $timestamp = Meta::document([
            '_type' => 'timestamp',
            'spec_version' => '1.0.0',
            'version' => 1,
            'expires' => '2099-01-01T00:00:00Z',
            'meta' => [
                'snapshot.json' => [
                    'version' => 1,
                    'length' => \strlen($snapshot),
                    'hashes' => ['sha256' => Meta::sha256($snapshot)],
                ],
            ],
        ], $repo->timestampKey);

        $set->updateTimestamp($timestamp);
        $set->updateSnapshot($snapshot);

        // act + assert
        fact(static fn () => $set->updateTargets($targets))->throws(BadVersionException::class);
    }

    public function testKeyRotationInvalidatesOldTimestampKey(): void
    {
        $repo = new RepoBuilder;
        $set = new TrustedMetadataSet($repo->rootDoc());

        $oldTimestampKey = $repo->timestampKey;
        $repo->timestampKey = SigningKey::generate(); // root v2 rotates the timestamp key
        $repo->rootVersion = 2;
        $set->updateRoot($repo->rootDoc([$repo->rootKey]));

        // The old timestamp key is no longer trusted.
        fact(fn () => $set->updateTimestamp($repo->timestampDoc($oldTimestampKey)))->throws(UnsignedMetadataException::class);

        // The new timestamp key works.
        $timestamp = $set->updateTimestamp($repo->timestampDoc());
        fact($timestamp->version)->is(1);
    }
}
