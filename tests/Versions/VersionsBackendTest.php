<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\Versions;

use OCA\GroupFolders\Folder\FolderDefinition;
use OCA\GroupFolders\Mount\GroupFolderStorage;
use OCA\GroupFolders\Mount\GroupMountPoint;
use OCA\GroupFolders\Mount\MountProvider;
use OCA\GroupFolders\Versions\GroupVersionEntity;
use OCA\GroupFolders\Versions\GroupVersionsMapper;
use OCA\GroupFolders\Versions\VersionsBackend;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IMimeTypeLoader;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\IStorage;
use OCP\Files\Storage\IStorageFactory;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class VersionsBackendTest extends TestCase {
	private GroupVersionsMapper&MockObject $groupVersionsMapper;
	private IMimeTypeLoader&MockObject $mimeTypeLoader;
	private IRootFolder&MockObject $rootFolder;
	private IMountManager&MockObject $mountManager;
	private VersionsBackend $backend;

	private Folder&MockObject $versionsFolder;
	private Folder&MockObject $fileVersionsFolder;
	private IMountPoint&MockObject $mountPoint;
	private IUser&MockObject $user;
	private GroupMountPoint&MockObject $groupMountPoint;

	protected function setUp(): void {
		parent::setUp();

		$this->groupVersionsMapper = $this->createMock(GroupVersionsMapper::class);
		$this->mimeTypeLoader = $this->createMock(IMimeTypeLoader::class);
		$this->mimeTypeLoader->method('getId')->willReturn(7);
		$this->mimeTypeLoader->method('getMimetypeById')->willReturn('text/plain');
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->mountManager = $this->createMock(IMountManager::class);

		$this->backend = new VersionsBackend(
			$this->rootFolder,
			$this->createMock(MountProvider::class),
			$this->createMock(LoggerInterface::class),
			$this->groupVersionsMapper,
			$this->mimeTypeLoader,
			$this->createMock(IUserSession::class),
			$this->mountManager,
			$this->createMock(IStorageFactory::class),
			$this->createMock(IEventDispatcher::class),
		);

		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('alice');

		$folderDefinition = new FolderDefinition(
			id: 1,
			mountPoint: 'tf',
			quota: -3,
			acl: true,
			aclDefaultNoPermission: false,
			storageId: 11,
			rootId: 22,
			options: [],
		);

		$mountPointPath = '/alice/files_versions/groupfolders/1';
		$this->mountPoint = $this->createMock(IMountPoint::class);
		$this->mountPoint->method('getMountPoint')->willReturn($mountPointPath);
		$this->mountManager->method('find')->with($mountPointPath)->willReturn($this->mountPoint);

		$this->versionsFolder = $this->createMock(Folder::class);
		$this->fileVersionsFolder = $this->createMock(Folder::class);
		$this->versionsFolder->method('get')->with('1001')->willReturn($this->fileVersionsFolder);
		$this->rootFolder->method('get')->with($mountPointPath)->willReturn($this->versionsFolder);

		$this->groupMountPoint = $this->createMock(GroupMountPoint::class);
		$this->groupMountPoint->method('getFolder')->willReturn($folderDefinition);
		$this->groupMountPoint->method('getInternalPath')->willReturnCallback(fn (string $path): string => $path);
	}

	private function entity(int $timestamp, int $size = 100): GroupVersionEntity {
		$entity = new GroupVersionEntity();
		$entity->setFileId(1001);
		$entity->setTimestamp($timestamp);
		$entity->setSize($size);
		$entity->setMimetype(7);
		$entity->setDecodedMetadata([]);
		return $entity;
	}

	private function fileInfo(int $mtime): File&MockObject {
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(fn (string $class): bool => $class === GroupFolderStorage::class);

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(1001);
		$file->method('getMtime')->willReturn($mtime);
		$file->method('getSize')->willReturn(100);
		$file->method('getMimetype')->willReturn('text/plain');
		$file->method('getName')->willReturn('doc.txt');
		$file->method('getPath')->willReturn('/tf/doc.txt');
		$file->method('getMountPoint')->willReturn($this->groupMountPoint);
		$file->method('getStorage')->willReturn($storage);
		return $file;
	}

	private function versionFile(int $timestamp): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(2000 + $timestamp);
		$file->method('getName')->willReturn((string)$timestamp);
		$file->method('getSize')->willReturn(50);
		return $file;
	}

	public function testVersionsOnDiskWithoutDbRowGetReconciled(): void {
		$now = 1_700_000_000;
		$file = $this->fileInfo($now);

		$orphan1 = $this->versionFile($now - 1000);
		$orphan2 = $this->versionFile($now - 2000);
		$this->fileVersionsFolder->method('getDirectoryListing')->willReturn([$orphan1, $orphan2]);
		$this->fileVersionsFolder->method('get')->willReturnMap([
			[(string)($now - 1000), $orphan1],
			[(string)($now - 2000), $orphan2],
		]);

		// First call: only the current version has a row; after reconciliation
		// the orphans have rows too.
		$this->groupVersionsMapper->method('findAllVersionsForFileId')
			->with(1001)
			->willReturnOnConsecutiveCalls(
				[$this->entity($now)],
				[$this->entity($now), $this->entity($now - 1000), $this->entity($now - 2000)],
			);

		$insertedTimestamps = [];
		$this->groupVersionsMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(function (GroupVersionEntity $entity) use (&$insertedTimestamps) {
				$insertedTimestamps[] = $entity->getTimestamp();
				return $entity;
			});

		$versions = $this->backend->getVersionsForFile($this->user, $file);

		sort($insertedTimestamps);
		$this->assertSame([$now - 2000, $now - 1000], $insertedTimestamps);
		$this->assertCount(3, $versions);
	}

	public function testLegacyRenameSkipsOccupiedTimestamps(): void {
		$now = 1_700_000_000;
		$file = $this->fileInfo($now);

		// a snapshot named exactly the file mtime (artifact of a legacy bug)
		// while another snapshot already occupies the previous second
		$colliding = $this->createMock(File::class);
		$colliding->method('getId')->willReturn(3001);
		$colliding->method('getName')->willReturn((string)$now);
		$colliding->method('getSize')->willReturn(50);

		$parent = $this->createMock(Folder::class);
		$parent->method('getPath')->willReturn('/versions/1001');
		$parent->method('nodeExists')->willReturnCallback(
			fn (string $name): bool => $name === (string)($now - 1),
		);
		$colliding->method('getParent')->willReturn($parent);
		$colliding->expects($this->once())
			->method('move')
			->with('/versions/1001/' . ($now - 2));

		$occupied = $this->versionFile($now - 1);
		$this->fileVersionsFolder->method('getDirectoryListing')->willReturn([$colliding, $occupied]);
		$this->fileVersionsFolder->method('get')->willReturnMap([
			[(string)($now - 1), $occupied],
			[(string)($now - 2), $colliding],
		]);

		$this->groupVersionsMapper->method('findAllVersionsForFileId')
			->with(1001)
			->willReturnOnConsecutiveCalls(
				[$this->entity($now), $this->entity($now - 1)],
				[$this->entity($now), $this->entity($now - 1), $this->entity($now - 2)],
			);

		$insertedTimestamps = [];
		$this->groupVersionsMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (GroupVersionEntity $entity) use (&$insertedTimestamps) {
				$insertedTimestamps[] = $entity->getTimestamp();
				return $entity;
			});

		$versions = $this->backend->getVersionsForFile($this->user, $file);

		$this->assertSame([$now - 2], $insertedTimestamps);
		$this->assertCount(3, $versions);
	}

	public function testNothingInsertedWhenDbAndDiskAreInSync(): void {
		$now = 1_700_000_000;
		$file = $this->fileInfo($now);

		$v1 = $this->versionFile($now - 1000);
		$this->fileVersionsFolder->method('getDirectoryListing')->willReturn([$v1]);
		$this->fileVersionsFolder->method('get')->willReturnMap([
			[(string)($now - 1000), $v1],
		]);

		$this->groupVersionsMapper->method('findAllVersionsForFileId')
			->with(1001)
			->willReturn([$this->entity($now), $this->entity($now - 1000)]);

		$this->groupVersionsMapper->expects($this->never())->method('insert');

		$versions = $this->backend->getVersionsForFile($this->user, $file);
		$this->assertCount(2, $versions);
	}
}
