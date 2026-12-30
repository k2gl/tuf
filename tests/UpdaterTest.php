<?php

declare(strict_types=1);

namespace K2gl\Tuf\Tests;

use K2gl\Tuf\Exception\BadVersionException;
use K2gl\Tuf\Exception\ExpiredMetadataException;
use K2gl\Tuf\Exception\LengthOrHashMismatchException;
use K2gl\Tuf\Exception\RepositoryException;
use K2gl\Tuf\Exception\UnsignedMetadataException;
use K2gl\Tuf\Tests\Support\LocalFetcher;
use K2gl\Tuf\Tests\Support\Meta;
use K2gl\Tuf\Tests\Support\RepoBuilder;
use K2gl\Tuf\Tests\Support\SigningKey;
use K2gl\Tuf\Updater;
use DateTimeImmutable;
use LogicException;

use function K2gl\PHPUnitFluentAssertions\fact;

final class UpdaterTest extends \PHPUnit\Framework\TestCase
{
    private const META_URL = 'https://example.test/metadata';
    private const TARGET_URL = 'https://example.test/targets';
    private const TARGET_CONTENT = 'abc';

    public function testRefreshThenResolveAndDownloadTarget(): void
    {
        $repo = new RepoBuilder;
        $fetcher = $this->publish($repo);

        $updater = new Updater($repo->rootDoc(), self::META_URL, self::TARGET_URL, $fetcher);
        $updater->refresh();

        $info = $updater->getTargetInfo('trusted_root.json');
        fact($info)->notNull();
        fact($info->length)->is(3);

        fact($updater->downloadTarget($info))->is(self::TARGET_CONTENT);
    }

    public function testRefreshRejectsAnOlderTimestampOnTheSameUpdater(): void
    {
        $repo = new RepoBuilder;
        $repo->timestampVersion = 4;
        $fetcher = $this->publish($repo);
        $updater = new Updater($repo->rootDoc(), self::META_URL, self::TARGET_URL, $fetcher);
        $updater->refresh();

        $repo->timestampVersion = 1;
        $this->publish($repo, $fetcher);

        fact(static fn () => $updater->refresh())->throws(BadVersionException::class);
    }

    public function testRefreshRejectsTargetsExpiringAtTheStartOfTheUpdate(): void
    {
        $repo = new RepoBuilder;
        $repo->targetsExpires = '2026-01-01T00:00:00Z';
        $updater = new Updater(
            $repo->rootDoc(),
            self::META_URL,
            self::TARGET_URL,
            $this->publish($repo),
            new DateTimeImmutable($repo->targetsExpires),
        );

        fact(static fn () => $updater->refresh())->throws(ExpiredMetadataException::class);
    }

    public function testNewTimestampCannotRollBackSnapshot(): void
    {
        $repo = new RepoBuilder;
        $repo->snapshotVersion = 2;
        $fetcher = $this->publish($repo);
        $updater = new Updater($repo->rootDoc(), self::META_URL, self::TARGET_URL, $fetcher);
        $updater->refresh();

        $repo->timestampVersion++;
        $repo->snapshotVersion = 1;
        $this->publish($repo, $fetcher);

        fact(static fn () => $updater->refresh())->throws(BadVersionException::class);
    }

    public function testNewSnapshotCannotRollBackTargetsAfterAnUnchangedRefresh(): void
    {
        $repo = new RepoBuilder;
        $repo->targetsVersion = 2;
        $fetcher = $this->publish($repo);
        $updater = new Updater($repo->rootDoc(), self::META_URL, self::TARGET_URL, $fetcher);
        $updater->refresh();
        $updater->refresh();

        $repo->timestampVersion++;
        $repo->snapshotVersion++;
        $repo->targetsVersion = 1;
        $this->publish($repo, $fetcher);

        fact(static fn () => $updater->refresh())->throws(BadVersionException::class);

        $repo->targetsVersion = 3;
        $this->publish($repo, $fetcher);
        $updater->refresh();
        fact($updater->getTargetInfo('trusted_root.json'))->notNull();
    }

    public function testTimestampKeyRotationResetsVersionHistoryAndKeepsTheNewRoot(): void
    {
        $repo = new RepoBuilder;
        $repo->timestampVersion = 4;
        $fetcher = $this->publish($repo);
        $updater = new Updater($repo->rootDoc(), self::META_URL, self::TARGET_URL, $fetcher);
        $updater->refresh();

        $repo->rootVersion++;
        $repo->timestampKey = SigningKey::generate();
        $repo->timestampVersion = 1;
        $root = $repo->rootDoc();
        $fetcher->put(self::META_URL . '/2.root.json', $root);
        $this->publish($repo, $fetcher);
        $updater->refresh();

        $fetcher->put(self::META_URL . '/2.root.json', 'already consumed');
        $updater->refresh();
        fact($updater->getTrustedRootBytes())->is($root);
    }

    public function testRestartKeepsTheLastSuccessfulVersionsUntilANewerRefreshSucceeds(): void
    {
        $repo = new RepoBuilder;
        $repo->timestampVersion = 4;
        $repo->snapshotVersion = 3;
        $repo->targetsVersion = 2;
        $fetcher = $this->publish($repo);
        $updater = new Updater($repo->rootDoc(), self::META_URL, self::TARGET_URL, $fetcher);
        $updater->refresh();
        $state = $updater->getTrustedStateBytes();
        $restarted = Updater::fromTrustedState($state, self::META_URL, self::TARGET_URL, $fetcher);
        fact(static fn () => $restarted->getTargetInfo('trusted_root.json'))->throws(LogicException::class);

        $repo->timestampVersion = 3;
        $this->publish($repo, $fetcher);
        fact(static fn () => $restarted->refresh())->throws(BadVersionException::class);

        $repo->timestampVersion = 5;
        $repo->snapshotVersion = 2;
        $this->publish($repo, $fetcher);
        fact(static fn () => $restarted->refresh())->throws(BadVersionException::class);

        $repo->snapshotVersion = 4;
        $repo->targetsVersion = 1;
        $this->publish($repo, $fetcher);
        fact(static fn () => $restarted->refresh())->throws(BadVersionException::class);

        $repo->targetsVersion = 3;
        $this->publish($repo, $fetcher);
        $restarted->refresh();
        fact($restarted->getTargetInfo('trusted_root.json'))->notNull();
        fact($restarted->getTrustedStateBytes())->not($state);
    }

    public function testRestartKeepsExpiredHistoryUntilFreshMetadataArrives(): void
    {
        $repo = new RepoBuilder;
        $repo->timestampVersion = 2;
        $repo->timestampExpires = $repo->snapshotExpires = '2026-01-02T00:00:00Z';
        $fetcher = $this->publish($repo);
        $updater = new Updater(
            $repo->rootDoc(),
            self::META_URL,
            self::TARGET_URL,
            $fetcher,
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
        );
        $updater->refresh();
        $restarted = Updater::fromTrustedState(
            $updater->getTrustedStateBytes(),
            self::META_URL,
            self::TARGET_URL,
            $fetcher,
            new DateTimeImmutable('2026-01-03T00:00:00Z'),
        );
        fact(static fn () => $restarted->refresh())->throws(ExpiredMetadataException::class);

        $repo->timestampExpires = $repo->snapshotExpires = '2099-01-01T00:00:00Z';
        $repo->timestampVersion = 1;
        $this->publish($repo, $fetcher);
        fact(static fn () => $restarted->refresh())->throws(BadVersionException::class);

        $repo->timestampVersion = 3;
        $repo->snapshotVersion++;
        $this->publish($repo, $fetcher);
        $restarted->refresh();
        fact($restarted->getTargetInfo('trusted_root.json'))->notNull();
    }

    public function testRestoreRequiresCompleteVerifiedMetadata(): void
    {
        $repo = new RepoBuilder;
        $fetcher = $this->publish($repo);
        $updater = new Updater($repo->rootDoc(), self::META_URL, self::TARGET_URL, $fetcher);
        fact(static fn () => $updater->getTrustedStateBytes())->throws(LogicException::class);
        $updater->refresh();
        $state = $updater->getTrustedStateBytes();
        $restore = static fn (string $bytes) => Updater::fromTrustedState($bytes, self::META_URL, self::TARGET_URL, $fetcher);
        fact(static fn () => $restore($updater->getTrustedRootBytes()))->throws(RepositoryException::class);

        /** @var array<string, string> $saved */
        $saved = json_decode($state, true, flags: JSON_THROW_ON_ERROR);
        $saved['timestamp'] = $repo->timestampDoc(SigningKey::generate());
        fact(static fn () => $restore(json_encode($saved, JSON_THROW_ON_ERROR)))->throws(UnsignedMetadataException::class);

        $saved['timestamp'] = $repo->timestampDoc();
        $saved['snapshot'] .= ' ';
        fact(static fn () => $restore(json_encode($saved, JSON_THROW_ON_ERROR)))->throws(LengthOrHashMismatchException::class);
    }

    public function testRefreshAppliesRootRotation(): void
    {
        $repo = new RepoBuilder;
        $rootV1 = $repo->rootDoc();

        // Root v2 rotates the timestamp key; only an updater that applies v2 can
        // then accept the timestamp signed by the new key.
        $repo->timestampKey = SigningKey::generate();
        $repo->rootVersion = 2;
        $rootV2 = $repo->rootDoc([$repo->rootKey]);

        $fetcher = $this->publish($repo);
        $fetcher->put(self::META_URL . '/2.root.json', $rootV2);

        $updater = new Updater($rootV1, self::META_URL, self::TARGET_URL, $fetcher);
        $updater->refresh();

        fact($updater->getTargetInfo('trusted_root.json'))->notNull();
    }

    public function testGetTrustedRootBytesReturnsLatestRootAfterRotation(): void
    {
        $repo = new RepoBuilder;
        $rootV1 = $repo->rootDoc();

        $repo->timestampKey = SigningKey::generate();
        $repo->rootVersion = 2;
        $rootV2 = $repo->rootDoc([$repo->rootKey]);

        $fetcher = $this->publish($repo);
        $fetcher->put(self::META_URL . '/2.root.json', $rootV2);

        $updater = new Updater($rootV1, self::META_URL, self::TARGET_URL, $fetcher);
        $updater->refresh();

        fact($updater->getTrustedRootBytes())->is($rootV2);
    }

    public function testGetTrustedRootBytesBeforeRefreshThrows(): void
    {
        // arrange
        $repo = new RepoBuilder;
        $updater = new Updater($repo->rootDoc(), self::META_URL, self::TARGET_URL, $this->publish($repo));

        // act + assert
        fact(static fn () => $updater->getTrustedRootBytes())->throws(LogicException::class);
    }

    public function testGetTargetInfoReturnsNullForUnknownTarget(): void
    {
        $repo = new RepoBuilder;
        $updater = new Updater($repo->rootDoc(), self::META_URL, self::TARGET_URL, $this->publish($repo));
        $updater->refresh();

        fact($updater->getTargetInfo('does/not/exist'))->null();
    }

    public function testDownloadRejectsTamperedTarget(): void
    {
        // arrange
        $repo = new RepoBuilder;
        $fetcher = $this->publish($repo);
        // Serve different bytes of the same length under the target's content path.
        $fetcher->put(self::TARGET_URL . '/' . Meta::sha256(self::TARGET_CONTENT) . '.trusted_root.json', 'xyz');

        $updater = new Updater($repo->rootDoc(), self::META_URL, self::TARGET_URL, $fetcher);
        $updater->refresh();
        $info = $updater->getTargetInfo('trusted_root.json');
        fact($info)->notNull();

        // act + assert
        fact(static fn () => $updater->downloadTarget($info))->throws(LengthOrHashMismatchException::class);
    }

    public function testQueryBeforeRefreshThrows(): void
    {
        // arrange
        $repo = new RepoBuilder;
        $updater = new Updater($repo->rootDoc(), self::META_URL, self::TARGET_URL, $this->publish($repo));

        // act + assert
        fact(static fn () => $updater->getTargetInfo('trusted_root.json'))->throws(LogicException::class);
    }

    /** Publish a consistent-snapshot repository for the builder. */
    private function publish(RepoBuilder $repo, ?LocalFetcher $fetcher = null): LocalFetcher
    {
        $fetcher ??= new LocalFetcher;
        $fetcher->put(self::META_URL . '/timestamp.json', $repo->timestampDoc());
        $fetcher->put(self::META_URL . '/' . $repo->snapshotVersion . '.snapshot.json', $repo->snapshotDoc());
        $fetcher->put(self::META_URL . '/' . $repo->targetsVersion . '.targets.json', $repo->targetsDoc());
        $fetcher->put(
            self::TARGET_URL . '/' . Meta::sha256(self::TARGET_CONTENT) . '.trusted_root.json',
            self::TARGET_CONTENT,
        );

        return $fetcher;
    }
}
