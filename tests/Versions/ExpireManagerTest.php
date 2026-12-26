<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\Versions;

use OCA\Files_Versions\Expiration;
use OCA\GroupFolders\Versions\ExpireManager;
use OCA\GroupFolders\Versions\GroupVersion;
use OCP\Files\FileInfo;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ExpireManagerTest extends TestCase {
	private Expiration&MockObject $expiration;
	private ExpireManager $expireManager;

	protected function setUp(): void {
		parent::setUp();
		$this->expiration = $this->createMock(Expiration::class);
		$this->expireManager = new ExpireManager($this->expiration);
	}

	private function createVersion(int $revisionId, int $timestamp, int $fileId = 42, bool $current = false, ?string $label = null): GroupVersion&MockObject {
		$sourceFile = $this->createMock(FileInfo::class);
		$sourceFile->method('getId')->willReturn($fileId);

		$version = $this->createMock(GroupVersion::class);
		$version->method('getRevisionId')->willReturn($revisionId);
		$version->method('getTimestamp')->willReturn($timestamp);
		$version->method('getSourceFile')->willReturn($sourceFile);
		$version->method('isCurrentVersion')->willReturn($current);
		$version->method('getMetadataValue')->willReturnCallback(fn (string $key) => $key === 'label' ? $label : null);

		return $version;
	}

	public function testExpiredVersionsAreReturnedWhenAutoExpireIsNotEmpty(): void {
		$now = 1_700_000_000;
		$expiredBefore = $now - 30 * 86400;

		$this->expiration->method('shouldAutoExpire')->willReturn(true);
		$this->expiration->method('isExpired')
			->willReturnCallback(fn (int $timestamp): bool => $timestamp < $expiredBefore);

		$current = $this->createVersion(5, $now, current: true);
		// Two versions inside the first auto-expire interval: the second one is
		// close enough to the newest to be marked for auto-expiry.
		$v1 = $this->createVersion(4, $now - 1);
		$v2 = $this->createVersion(3, $now - 2);
		// Old versions, expired by the max-age rule but not by auto-expiry.
		$v3 = $this->createVersion(2, $now - 40 * 86400);
		$v4 = $this->createVersion(1, $now - 50 * 86400);

		$expired = $this->expireManager->getExpiredVersion([$current, $v1, $v2, $v3, $v4], $now, false);
		$expiredIds = array_map(fn (GroupVersion $v) => $v->getRevisionId(), $expired);
		sort($expiredIds);

		$this->assertSame([1, 2, 3], $expiredIds);
	}

	public function testLabeledAndCurrentVersionsAreNeverExpired(): void {
		$now = 1_700_000_000;
		$expiredBefore = $now - 30 * 86400;

		$this->expiration->method('shouldAutoExpire')->willReturn(true);
		$this->expiration->method('isExpired')
			->willReturnCallback(fn (int $timestamp): bool => $timestamp < $expiredBefore);

		$current = $this->createVersion(5, $now, current: true);
		$v1 = $this->createVersion(4, $now - 1);
		$v2 = $this->createVersion(3, $now - 2);
		// Expired by age but labeled: must be kept.
		$v3 = $this->createVersion(2, $now - 40 * 86400, label: 'important');
		$v4 = $this->createVersion(1, $now - 50 * 86400);

		$expired = $this->expireManager->getExpiredVersion([$current, $v1, $v2, $v3, $v4], $now, false);
		$expiredIds = array_map(fn (GroupVersion $v) => $v->getRevisionId(), $expired);
		sort($expiredIds);

		$this->assertSame([1, 3], $expiredIds);
	}

	public function testNoAutoExpireStillExpiresOldVersions(): void {
		$now = 1_700_000_000;
		$expiredBefore = $now - 30 * 86400;

		$this->expiration->method('shouldAutoExpire')->willReturn(false);
		$this->expiration->method('isExpired')
			->willReturnCallback(fn (int $timestamp): bool => $timestamp < $expiredBefore);

		$current = $this->createVersion(3, $now, current: true);
		$v1 = $this->createVersion(2, $now - 40 * 86400);
		$v2 = $this->createVersion(1, $now - 10 * 86400);

		$expired = $this->expireManager->getExpiredVersion([$current, $v1, $v2], $now, false);
		$expiredIds = array_map(fn (GroupVersion $v) => $v->getRevisionId(), $expired);

		$this->assertSame([2], $expiredIds);
	}
}
