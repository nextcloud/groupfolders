<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\Mount;

use OC\Files\Cache\CacheEntry;
use OCA\GroupFolders\Folder\FolderDefinitionWithPermissions;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Mount\FolderStorageManager;
use OCA\GroupFolders\Mount\MountProvider;
use OCA\GroupFolders\Mount\RootEntryCache;
use OCP\Constants;
use OCP\Files\Cache\ICache;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class RootEntryCacheTest extends TestCase {
	private const ROOT_ENTRY = ['fileid' => 12, 'storage' => 34];

	public function testStorageIdIsTakenFromTheRootEntry(): void {
		$inner = $this->createMock(ICache::class);
		$inner->expects($this->never())->method('getNumericStorageId');

		$cache = new RootEntryCache($inner, new CacheEntry(self::ROOT_ENTRY));

		$this->assertSame(34, $cache->getNumericStorageId());
	}

	public function testStorageIdWithoutRootEntry(): void {
		$inner = $this->createMock(ICache::class);
		$inner->expects($this->once())->method('getNumericStorageId')->willReturn(56);

		$cache = new RootEntryCache($inner);

		$this->assertSame(56, $cache->getNumericStorageId());
	}

	public function testStorageIdAfterTheRootEntryWasDropped(): void {
		$inner = $this->createMock(ICache::class);
		$inner->expects($this->once())->method('getNumericStorageId')->willReturn(34);

		$cache = new RootEntryCache($inner, new CacheEntry(self::ROOT_ENTRY));
		$cache->update(12, ['size' => 1]);

		$this->assertSame(34, $cache->getNumericStorageId());
	}

	public function testMountHasTheIdOfItsStorage(): void {
		$folderManager = Server::get(FolderManager::class);
		$folderId = $folderManager->createFolder('mount-storage-id-test');
		$folder = $folderManager->getFolder($folderId);
		$this->assertNotNull($folder);

		try {
			$mount = Server::get(MountProvider::class)->getMount(
				FolderDefinitionWithPermissions::fromFolder($folder, $folder->rootCacheEntry, Constants::PERMISSION_ALL),
				'/mount-storage-id-test/files/folder',
			);
			$storage = Server::get(FolderStorageManager::class)->getBaseStorageForFolder($folderId, $folder->useSeparateStorage(), $folder);

			$this->assertSame($storage->getCache()->getNumericStorageId(), $mount->getNumericStorageId());
			$this->assertSame($storage->getCache()->getId(''), $mount->getStorageRootId());
		} finally {
			Server::get(FolderStorageManager::class)->deleteStoragesForFolder($folder);
			$folderManager->removeFolder($folderId);
		}
	}
}
