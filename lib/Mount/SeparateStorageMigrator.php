<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Mount;

use OC\Files\Cache\Cache;
use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\ObjectStore\PrimaryObjectStoreConfig;
use OC\Files\Storage\Local;
use OC\Files\Storage\Wrapper\Jail;
use OCA\GroupFolders\AppInfo\Application;
use OCA\GroupFolders\Folder\FolderDefinition;
use OCP\Constants;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Config\IMountProviderCollection;
use OCP\Files\FileInfo;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use RuntimeException;
use Throwable;

/**
 * Moves group folders that are stored inside the root storage to their own storage, keeping all file ids.
 *
 * Nothing may access the folder while it is being migrated.
 */
class SeparateStorageMigrator {
	/** Path of each part of a folder inside the root storage, followed by the folder id */
	private const ROOT_PATHS = [
		'files' => '__groupfolders/',
		'trash' => '__groupfolders/trash/',
		'versions' => '__groupfolders/versions/',
	];

	public function __construct(
		private readonly IDBConnection $connection,
		private readonly IConfig $config,
		private readonly IAppConfig $appConfig,
		private readonly FolderStorageManager $folderStorageManager,
		private readonly PrimaryObjectStoreConfig $primaryObjectStoreConfig,
		private readonly IMountProviderCollection $mountProviderCollection,
	) {
	}

	/**
	 * @return string|null the reason why the folder can't be migrated
	 */
	public function getBlocker(FolderDefinition $folder): ?string {
		if ($folder->useSeparateStorage()) {
			return 'it already uses a separate storage';
		}
		if ($this->config->getSystemValue('dbsharding', []) !== []) {
			return 'database sharding is not supported';
		}
		if ($this->appConfig->getValueString(Application::APP_ID, 'enable_encryption', 'false') === 'true') {
			return 'encryption is enabled for group folders';
		}

		$rootCache = $this->getCache($this->getRootStorage());
		if ($folder->storageId !== $rootCache->getNumericStorageId()
			|| $folder->rootId !== $rootCache->getId(self::ROOT_PATHS['files'] . $folder->id)) {
			return 'its root folder is not in the file cache of the root storage';
		}
		foreach (self::ROOT_PATHS as $path) {
			if ($this->countEntries($rootCache, $path . $folder->id, true) > 0) {
				return 'it contains encrypted files';
			}
		}

		if ($this->primaryObjectStoreConfig->hasObjectStore()) {
			return null;
		}

		$layout = $this->getLocalLayout($folder->id);
		// an interrupted migration is reverted before the folder is migrated again
		return $layout->isPending() ? null : $layout->getBlocker();
	}

	/**
	 * Get the number of files and folders that have to be moved, including the trash and versions.
	 */
	public function getEntryCount(FolderDefinition $folder): int {
		$rootCache = $this->getCache($this->getRootStorage());
		$count = 0;
		foreach (self::ROOT_PATHS as $path) {
			$count += $this->countEntries($rootCache, $path . $folder->id);
		}

		return $count;
	}

	/**
	 * Clean up after a migration of the folder that got killed.
	 *
	 * @return bool whether there was an interrupted migration
	 */
	public function recover(FolderDefinition $folder): bool {
		if ($this->primaryObjectStoreConfig->hasObjectStore()) {
			return false;
		}

		$layout = $this->getLocalLayout($folder->id);
		if (!$layout->isPending()) {
			return false;
		}

		if ($folder->useSeparateStorage()) {
			$layout->finish();
		} else {
			$layout->revert();
		}

		return true;
	}

	/**
	 * @throws Throwable if the migration failed, the folder is left unchanged in that case
	 */
	public function migrate(FolderDefinition $folder): void {
		$this->recover($folder);

		$blocker = $this->getBlocker($folder);
		if ($blocker !== null) {
			throw new RuntimeException('Group folder ' . $folder->id . ' can not be migrated: ' . $blocker);
		}

		$rootStorage = $this->getRootStorage();
		$isObjectStore = $this->primaryObjectStoreConfig->hasObjectStore();
		$layout = $isObjectStore ? null : $this->getLocalLayout($folder->id);
		$pinnedKeys = $isObjectStore ? $this->pinObjectStore($folder->id) : [];

		$inTransaction = false;
		try {
			$targetStorage = $this->getTargetStorage($folder->id);
			$this->assertSharesObjects($rootStorage, $targetStorage);
			$rootCache = $this->getCache($rootStorage);
			$targetCache = $this->getCache($targetStorage);

			$this->connection->beginTransaction();
			$inTransaction = true;

			$this->moveCacheEntries($folder, $rootCache, $targetCache, $layout);
			$this->updateReferences($folder, $targetCache->getNumericStorageId());

			// done last to keep the time during which the disk and the database don't match as short as possible
			$layout?->apply();

			$this->connection->commit();
			$inTransaction = false;
		} catch (Throwable $e) {
			try {
				if ($inTransaction) {
					$this->connection->rollBack();
				}
			} finally {
				$layout?->revert();
				foreach ($pinnedKeys as $key) {
					$this->appConfig->deleteKey(Application::APP_ID, $key);
				}
			}
			throw $e;
		}

		$layout?->finish();
	}

	private function moveCacheEntries(FolderDefinition $folder, Cache $rootCache, Cache $targetCache, ?LocalLayoutMigration $layout): void {
		foreach (array_keys(self::ROOT_PATHS) as $type) {
			if ($targetCache->inCache($type)) {
				throw new RuntimeException('The separate storage of group folder ' . $folder->id . ' is not empty');
			}
		}

		$this->createDirectoryEntry($targetCache, '', 0);
		foreach (self::ROOT_PATHS as $type => $path) {
			$sourcePath = $path . $folder->id;
			if (!$rootCache->inCache($sourcePath)) {
				// an unknown size makes sure that files which were never scanned are picked up later
				$this->createDirectoryEntry($targetCache, $type, $layout?->hasDirectory($type) === true ? -1 : 0);
				continue;
			}

			$expected = $this->countEntries($rootCache, $sourcePath);
			$targetCache->moveFromCache($rootCache, $sourcePath, $type);
			$moved = $this->countEntries($targetCache, $type);
			if ($moved !== $expected) {
				throw new RuntimeException("Expected to move $expected $type entries of group folder {$folder->id}, but moved $moved");
			}
		}

		if ($targetCache->getId('files') !== $folder->rootId) {
			throw new RuntimeException('The root id of group folder ' . $folder->id . ' changed');
		}

		$targetCache->calculateFolderSize('');
	}

	private function createDirectoryEntry(Cache $cache, string $path, int $size): void {
		$time = time();
		$cache->put($path, [
			'mimetype' => FileInfo::MIMETYPE_FOLDER,
			'size' => $size,
			'mtime' => $time,
			'storage_mtime' => $time,
			'permissions' => Constants::PERMISSION_ALL,
			'etag' => uniqid(),
		]);
	}

	private function updateReferences(FolderDefinition $folder, int $storageId): void {
		$query = $this->connection->getQueryBuilder();
		$query->update('group_folders')
			->set('storage_id', $query->createNamedParameter($storageId, IQueryBuilder::PARAM_INT))
			->set('options', $query->createNamedParameter(json_encode(['separate-storage' => true] + $folder->options, JSON_THROW_ON_ERROR)))
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folder->id, IQueryBuilder::PARAM_INT)));
		$query->executeStatement();

		$query = $this->connection->getQueryBuilder();
		$query->update('mounts')
			->set('storage_id', $query->createNamedParameter($storageId, IQueryBuilder::PARAM_INT))
			->where($query->expr()->eq('storage_id', $query->createNamedParameter($folder->storageId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('root_id', $query->createNamedParameter($folder->rootId, IQueryBuilder::PARAM_INT)));
		$query->executeStatement();
	}

	/**
	 * Make the separate storage use the bucket that already contains the objects of the folder.
	 *
	 * @return list<string> the config keys that have been set
	 */
	private function pinObjectStore(int $folderId): array {
		$values = [];
		if ($this->primaryObjectStoreConfig->hasMultipleObjectStorages()) {
			$values['object_store_key_' . $folderId] = $this->primaryObjectStoreConfig->resolveAlias('root');
		}

		$bucket = $this->primaryObjectStoreConfig->getObjectStoreConfigForRoot()['arguments']['bucket'] ?? null;
		if (is_string($bucket) && $bucket !== '') {
			$values['object_store_bucket_' . $folderId] = $bucket;
		}

		$pinnedKeys = [];
		foreach ($values as $key => $value) {
			if ($this->appConfig->getValueString(Application::APP_ID, $key) === '') {
				$this->appConfig->setValueString(Application::APP_ID, $key, $value);
				$pinnedKeys[] = $key;
			}
		}

		return $pinnedKeys;
	}

	private function assertSharesObjects(IStorage $rootStorage, IStorage $targetStorage): void {
		if (!$rootStorage instanceof ObjectStoreStorage && !$targetStorage instanceof ObjectStoreStorage) {
			return;
		}

		if (!$rootStorage instanceof ObjectStoreStorage
			|| !$targetStorage instanceof ObjectStoreStorage
			|| $rootStorage->getObjectStore()->getStorageId() !== $targetStorage->getObjectStore()->getStorageId()
			|| $rootStorage->getURN(1) !== $targetStorage->getURN(1)) {
			throw new RuntimeException('The separate storage does not use the same object store as the root storage');
		}
	}

	private function countEntries(Cache $cache, string $path, bool $onlyEncrypted = false): int {
		$query = $this->connection->getQueryBuilder();
		$query->select($query->func()->count('fileid'))
			->from('filecache')
			->where($query->expr()->eq('storage', $query->createNamedParameter($cache->getNumericStorageId(), IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->orX(
				$query->expr()->eq('path_hash', $query->createNamedParameter(md5($path))),
				$query->expr()->like('path', $query->createNamedParameter($this->connection->escapeLikeParameter($path) . '/%')),
			));
		if ($onlyEncrypted) {
			$query->andWhere($query->expr()->gt('encrypted', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		}

		$result = $query->executeQuery();
		/** @var int|string $count */
		$count = $result->fetchOne();
		$result->closeCursor();

		return (int)$count;
	}

	private function getLocalLayout(int $folderId): LocalLayoutMigration {
		$dataDirectory = $this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data');

		return new LocalLayoutMigration($dataDirectory . '/__groupfolders', $folderId);
	}

	private function getRootStorage(): IStorage {
		foreach ($this->mountProviderCollection->getRootMounts() as $mount) {
			$storage = $mount->getStorage();
			if ($mount->getMountPoint() === '/' && $storage !== null) {
				return $this->unwrap($storage);
			}
		}

		throw new RuntimeException('Failed to get the root storage');
	}

	private function getTargetStorage(int $folderId): IStorage {
		return $this->unwrap($this->folderStorageManager->getBaseStorageForFolder($folderId, true, type: ''));
	}

	private function unwrap(IStorage $storage): IStorage {
		while ($storage instanceof \OC\Files\Storage\Wrapper\Wrapper) {
			$storage = $storage instanceof Jail ? $storage->getUnjailedStorage() : $storage->getWrapperStorage();
		}

		if (!$storage instanceof Local && !$storage instanceof ObjectStoreStorage) {
			throw new RuntimeException('Unsupported primary storage ' . $storage::class);
		}

		return $storage;
	}

	private function getCache(IStorage $storage): Cache {
		$cache = $storage->getCache();
		if (!$cache instanceof Cache) {
			throw new RuntimeException('Unsupported cache ' . $cache::class);
		}

		return $cache;
	}
}
