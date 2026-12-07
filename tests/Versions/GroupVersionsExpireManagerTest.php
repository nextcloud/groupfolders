<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\Versions;

use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Folder\FolderWithMappingsAndCache;
use OCA\GroupFolders\Trash\TrashManager;
use OCA\GroupFolders\Versions\ExpireManager;
use OCA\GroupFolders\Versions\GroupVersionsExpireManager;
use OCA\GroupFolders\Versions\VersionsBackend;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Folder;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * @psalm-import-type TrashItemData from TrashManager
 */
class GroupVersionsExpireManagerTest extends TestCase {
	private const FOLDER_ID = 42;

	private VersionsBackend&MockObject $versionsBackend;
	private TrashManager&MockObject $trashManager;
	private GroupVersionsExpireManager $expireManager;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->versionsBackend = $this->createMock(VersionsBackend::class);
		$this->trashManager = $this->createMock(TrashManager::class);

		$versionsFolder = $this->createMock(Folder::class);
		$versionsFolder->method('getStorage')->willThrowException(new \Exception('no storage in this test'));
		$this->versionsBackend->method('getVersionsFolder')->willReturn($versionsFolder);

		$this->expireManager = new GroupVersionsExpireManager(
			$this->createMock(FolderManager::class),
			$this->createMock(ExpireManager::class),
			$this->versionsBackend,
			$this->createMock(ITimeFactory::class),
			$this->createMock(IEventDispatcher::class),
			$this->createMock(LoggerInterface::class),
			$this->trashManager,
		);
	}

	private function folder(): FolderWithMappingsAndCache {
		return new FolderWithMappingsAndCache(
			self::FOLDER_ID, 'gf', -3, false, false, 1, 1, [], [], [], $this->createMock(ICacheEntry::class),
		);
	}

	/**
	 * @return TrashItemData
	 */
	private function trashItem(?int $fileId): array {
		return [
			'trash_id' => 1,
			'name' => 'file.txt',
			'deleted_time' => 1700000000,
			'original_location' => 'file.txt',
			'folder_id' => self::FOLDER_ID,
			'file_id' => $fileId,
			'deleted_by' => 'user',
		];
	}

	public function testKeepsVersionsOfTrashedFileAndDeletesVersionsOfRemovedFile(): void {
		// 101 is in the trash of the folder, 102 is gone: neither is in the cache of the folder mount.
		$this->versionsBackend->method('getAllVersionedFiles')->willReturn([101 => null, 102 => null]);
		$this->trashManager->expects($this->once())
			->method('listTrashForFolders')
			->with([self::FOLDER_ID])
			->willReturn([$this->trashItem(101), $this->trashItem(null)]);

		$this->versionsBackend->expects($this->once())
			->method('deleteAllVersionsForFile')
			->with($this->anything(), 102, $this->anything());

		$this->expireManager->expireFolder($this->folder());
	}

	public function testDoesNotReadTheTrashWhenNoSourceFileIsMissing(): void {
		$this->versionsBackend->method('getAllVersionedFiles')->willReturn([]);
		$this->trashManager->expects($this->never())->method('listTrashForFolders');
		$this->versionsBackend->expects($this->never())->method('deleteAllVersionsForFile');

		$this->expireManager->expireFolder($this->folder());
	}
}
