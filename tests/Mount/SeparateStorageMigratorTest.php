<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\Mount;

use OC\Files\ObjectStore\PrimaryObjectStoreConfig;
use OC\Files\Storage\Wrapper\Jail;
use OCA\GroupFolders\Folder\FolderDefinition;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Mount\FolderStorageManager;
use OCA\GroupFolders\Mount\SeparateStorageMigrator;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class SeparateStorageMigratorTest extends TestCase {
	private const FILES = [
		'files' => ['a.txt', 'files/nested.txt', 'sub/deep/b.txt'],
		'trash' => ['c.txt.d123'],
		'versions' => ['42/123'],
	];

	private IDBConnection $connection;
	private FolderManager $folderManager;
	private FolderStorageManager $folderStorageManager;
	private SeparateStorageMigrator $migrator;
	private int $folderId;
	private ?string $blockingFile = null;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		if (Server::get(IConfig::class)->getSystemValue('dbsharding', []) !== []) {
			$this->markTestSkipped('Not supported with sharding');
		}

		$this->connection = Server::get(IDBConnection::class);
		$this->folderManager = Server::get(FolderManager::class);
		$this->folderStorageManager = Server::get(FolderStorageManager::class);
		$this->migrator = Server::get(SeparateStorageMigrator::class);
		$this->folderId = $this->createRootJailFolder();
	}

	#[\Override]
	protected function tearDown(): void {
		if ($this->blockingFile !== null) {
			unlink($this->blockingFile);
		}
		if (isset($this->folderId)) {
			$this->folderStorageManager->deleteStoragesForFolder($this->getFolder());
			$this->folderManager->removeFolder($this->folderId);

			$query = $this->connection->getQueryBuilder();
			$query->delete('mounts')->where($query->expr()->eq('user_id', $query->createNamedParameter('migrator-test')));
			$query->executeStatement();
		}

		parent::tearDown();
	}

	private function createRootJailFolder(): int {
		$query = $this->connection->getQueryBuilder();
		$query->insert('group_folders')->values([
			'mount_point' => $query->createNamedParameter('migrate'),
			'quota' => $query->createNamedParameter(FolderManager::SPACE_DEFAULT, IQueryBuilder::PARAM_INT),
		]);
		$query->executeStatement();
		$folderId = $query->getLastInsertId();

		$ids = $this->folderStorageManager->initRootAndStorageForFolder($folderId, false, []);
		$query = $this->connection->getQueryBuilder();
		$query->update('group_folders')
			->set('storage_id', $query->createNamedParameter($ids['storage_id'], IQueryBuilder::PARAM_INT))
			->set('root_id', $query->createNamedParameter($ids['root_id'], IQueryBuilder::PARAM_INT))
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
		$query->executeStatement();

		$this->connection->insertIgnoreConflict('mounts', [
			'storage_id' => $ids['storage_id'],
			'root_id' => $ids['root_id'],
			'user_id' => 'migrator-test',
			'mount_point' => '/migrator-test/files/migrate/',
			'mount_point_hash' => hash('xxh128', '/migrator-test/files/migrate/'),
		]);

		return $folderId;
	}

	private function addFiles(): void {
		foreach (self::FILES as $type => $paths) {
			$storage = $this->getStorage($type);
			$this->assertInstanceOf(Jail::class, $storage);
			$scanner = $storage->getUnjailedStorage()->getScanner();
			foreach ($paths as $path) {
				$parent = '';
				foreach (array_slice(explode('/', $path), 0, -1) as $name) {
					$parent = ltrim($parent . '/' . $name, '/');
					if ($storage->file_exists($parent) === false) {
						$storage->mkdir($parent);
						$scanner->scanFile($storage->getUnjailedPath($parent));
					}
				}
				$storage->file_put_contents($path, "$type $path");
				$scanner->scanFile($storage->getUnjailedPath($path));
			}
		}
	}

	private function getFolder(): FolderDefinition {
		$folder = $this->folderManager->getFolder($this->folderId);
		$this->assertNotNull($folder);

		return $folder;
	}

	/**
	 * @param 'files'|'trash'|'versions' $type
	 */
	private function getStorage(string $type): IStorage {
		return $this->folderStorageManager->getBaseStorageForFolder($this->folderId, $this->getFolder()->useSeparateStorage(), type: $type);
	}

	/**
	 * @return array<string, int>
	 */
	private function getFileIds(): array {
		$ids = [];
		foreach (self::FILES as $type => $paths) {
			$cache = $this->getStorage($type)->getCache();
			$ids[$type] = (int)$cache->getId('');
			foreach ($paths as $path) {
				$ids[$type . '/' . $path] = (int)$cache->getId($path);
			}
		}

		return $ids;
	}

	private function assertContents(): void {
		foreach (self::FILES as $type => $paths) {
			$storage = $this->getStorage($type);
			foreach ($paths as $path) {
				$this->assertSame("$type $path", $storage->file_get_contents($path));
			}
		}
	}

	private function getMountStorageId(): int {
		$query = $this->connection->getQueryBuilder();
		$query->select('storage_id')->from('mounts')->where($query->expr()->eq('user_id', $query->createNamedParameter('migrator-test')));
		/** @var int|string $storageId */
		$storageId = $query->executeQuery()->fetchOne();

		return (int)$storageId;
	}

	public function testMigrateKeepsFiles(): void {
		$this->addFiles();
		$before = $this->getFolder();
		$fileIds = $this->getFileIds();
		$this->assertNotContains(-1, $fileIds);
		$this->assertNull($this->migrator->getBlocker($before));

		$this->migrator->migrate($before);

		$after = $this->getFolder();
		$this->assertTrue($after->useSeparateStorage());
		$this->assertSame($before->rootId, $after->rootId);
		$this->assertNotSame($before->storageId, $after->storageId);
		$this->assertSame($after->storageId, $this->getStorage('files')->getCache()->getNumericStorageId());
		$this->assertSame($after->storageId, $this->getMountStorageId());
		$this->assertSame($fileIds, $this->getFileIds());
		$this->assertContents();
	}

	public function testMigrateWithoutTrashAndVersions(): void {
		$this->migrator->migrate($this->getFolder());

		foreach (['files', 'trash', 'versions'] as $type) {
			$storage = $this->getStorage($type);
			$this->assertTrue($storage->is_dir(''));
			$this->assertNotSame(-1, $storage->getCache()->getId(''));
		}
	}

	public function testMigratedFolderCanNotBeMigratedAgain(): void {
		$this->migrator->migrate($this->getFolder());

		$this->assertNotNull($this->migrator->getBlocker($this->getFolder()));
		$this->expectException(\RuntimeException::class);
		$this->migrator->migrate($this->getFolder());
	}

	public function testFailureLeavesFolderUnchanged(): void {
		if (Server::get(PrimaryObjectStoreConfig::class)->hasObjectStore()) {
			$this->markTestSkipped('Only applies to local storage');
		}

		$this->addFiles();
		$before = $this->getFolder();
		$fileIds = $this->getFileIds();

		// makes moving the directories fail, after all database changes have been made
		$this->blockingFile = Server::get(IConfig::class)->getSystemValueString('datadirectory') . '/__groupfolders/' . $this->folderId . '.migration';
		file_put_contents($this->blockingFile, '');

		try {
			$this->migrator->migrate($before);
			$this->fail('The migration should have failed');
		} catch (\RuntimeException) {
		}

		$after = $this->getFolder();
		$this->assertFalse($after->useSeparateStorage());
		$this->assertSame($before->storageId, $after->storageId);
		$this->assertSame($before->storageId, $this->getMountStorageId());
		$this->assertSame($fileIds, $this->getFileIds());
		$this->assertContents();
	}

	public function testEncryptedFilesAreNotMigrated(): void {
		$this->addFiles();
		$cache = $this->getStorage('versions')->getCache();
		$cache->update($cache->getId('42/123'), ['encrypted' => 1]);

		$this->assertNotNull($this->migrator->getBlocker($this->getFolder()));
	}

	public function testFoldersAreNotMigratedWithEncryptionEnabled(): void {
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->setValueString('groupfolders', 'enable_encryption', 'true');
		try {
			$this->assertNotNull($this->migrator->getBlocker($this->getFolder()));
		} finally {
			$appConfig->deleteKey('groupfolders', 'enable_encryption');
		}
	}
}
