<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 Robin Appelman <robin@icewind.nl>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Mount;

use Exception;
use OC\Files\Cache\Cache;
use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\ObjectStore\PrimaryObjectStoreConfig;
use OC\Files\Storage\Local;
use OC\Files\Storage\Storage;
use OC\Files\Storage\Wrapper\Jail;
use OCA\GroupFolders\ACL\ACLManagerFactory;
use OCA\GroupFolders\ACL\ACLStorageWrapper;
use OCA\GroupFolders\AppInfo\Application;
use OCA\GroupFolders\Folder\FolderDefinition;
use OCA\GroupFolders\Versions\GroupVersionsMapper;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUser;

class FolderStorageManager {
	private readonly bool $enableEncryption;
	/** @var array<string, Folder> */
	private array $cachedFolders = [];
	/** @var array<int, Local> */
	private array $separateLocalStorages = [];

	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly IAppConfig $appConfig,
		private readonly ACLManagerFactory $aclManagerFactory,
		private readonly IConfig $config,
		private readonly PrimaryObjectStoreConfig $primaryObjectStoreConfig,
		private readonly GroupVersionsMapper $groupVersionsMapper,
	) {
		$this->enableEncryption = $this->appConfig->getValueString(Application::APP_ID, 'enable_encryption', 'false') === 'true';
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array{storage_id: int, root_id: int}
	 */
	public function initRootAndStorageForFolder(int $folderId, bool $separateStorage, array $options): array {
		$storage = $this->getBaseStorageForFolder($folderId, $separateStorage, init: true, options: $options);
		$cache = $storage->getCache();
		$id = $cache->getId('');
		if ($id === -1) {
			$storage->getScanner()->scan('');
			$id = $cache->getId('');
			if ($id === -1) {
				throw new \Exception('Group folder root is not in cache even after scanning for folder ' . $folderId);
			}
		}
		return [
			'storage_id' => $cache->getNumericStorageId(),
			'root_id' => $id,
		];
	}

	/**
	 * @param 'files'|'trash'|'versions'|'' $type
	 * @param array<string, mixed> $options
	 */
	public function getBaseStorageForFolder(
		int $folderId,
		bool $separateStorage,
		?FolderDefinition $folder = null,
		?IUser $user = null,
		bool $inShare = false,
		string $type = 'files',
		bool $init = false,
		array $options = [],
	): IStorage {
		if ($separateStorage) {
			return $this->getBaseStorageForFolderSeparate($folderId, $folder, $user, $inShare, $type, $init, $options);
		}

		return $this->getBaseStorageForFolderRootJail($folderId, $folder, $user, $inShare, $type);
	}

	/**
	 * @param 'files'|'trash'|'versions'|'' $type
	 * @param array<string, mixed> $options
	 */
	private function getBaseStorageForFolderSeparate(
		int $folderId,
		?FolderDefinition $folder = null,
		?IUser $user = null,
		bool $inShare = false,
		string $type = 'files',
		bool $init = false,
		array $options = [],
	): IStorage {
		if ($this->primaryObjectStoreConfig->hasObjectStore()) {
			$bucket = $options['bucket'] ?? null;
			if ($bucket !== null && !is_string($bucket)) {
				throw new Exception('bucket is not a string.');
			}
			/** @var Storage $storage */
			$storage = $this->getBaseStorageForFolderSeparateStorageObject($folderId, $init, $bucket);
		} else {
			/** @var Storage $storage */
			$storage = $this->getBaseStorageForFolderSeparateStorageLocal($folderId, $init);
		}

		if ($folder?->acl && $user) {
			$aclManager = $this->aclManagerFactory->getACLManager($user);
			$storage = new ACLStorageWrapper([
				'storage' => $storage,
				'acl_manager' => $aclManager,
				'in_share' => $inShare,
				'folder_id' => $folderId,
				// already loaded with the folder; avoids a storages lookup per folder
				'storage_id' => $folder->storageId,
			]);
		}

		if ($this->enableEncryption) {
			return new GroupFolderEncryptionJail([
				'storage' => $storage,
				'root' => $type,
			]);
		}

		return new Jail([
			'storage' => $storage,
			'root' => $type,
		]);
	}

	private function getBaseStorageForFolderSeparateStorageLocal(
		int $folderId,
		bool $init = false,
	): IStorage {
		if (isset($this->separateLocalStorages[$folderId])) {
			return $this->separateLocalStorages[$folderId];
		}

		$dataDirectory = $this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data');
		$rootPath = $dataDirectory . '/__groupfolders/' . $folderId;
		if ($init) {
			$result = mkdir($rootPath . '/files', recursive:  true);
			$result = $result && mkdir($rootPath . '/trash');
			$result = $result && mkdir($rootPath . '/versions');

			if (!$result) {
				throw new \Exception('Failed to create base directories for group folder ' . $folderId);
			}
		}

		// moves between the files, trash and versions storages are only renames when they share this instance
		$storage = $this->separateLocalStorages[$folderId] = new Local([
			'datadir' => $rootPath,
		]);

		if ($init) {
			$storage->getScanner()->scan('');
		}

		return $storage;
	}

	private function getBaseStorageForFolderSeparateStorageObject(
		int $folderId,
		bool $init = false,
		?string $bucket = null,
	): IStorage {
		$objectStoreConfig = $this->primaryObjectStoreConfig->getObjectStoreConfiguration($this->getObjectStorageKey($folderId));

		$bucketKey = 'object_store_bucket_' . $folderId;
		$savedBucket = $this->appConfig->getValueString(Application::APP_ID, $bucketKey);
		if ($savedBucket) {
			$objectStoreConfig['arguments']['bucket'] = $savedBucket;
		} elseif ($objectStoreConfig['arguments']['multibucket'] || $bucket !== null) {
			$objectStoreConfig['arguments']['bucket'] = $this->getObjectStorageBucket($folderId, $objectStoreConfig, $bucket);
		}

		$objectStore = $this->primaryObjectStoreConfig->buildObjectStore($objectStoreConfig);
		$arguments = array_merge($objectStoreConfig['arguments'], [
			'objectstore' => $objectStore,
		]);
		$arguments['storageid'] = 'object::groupfolder:' . $folderId . '.' . $objectStore->getStorageId();

		$storage = new ObjectStoreStorage($arguments);

		if ($init) {
			$result = $storage->mkdir('files');
			$result = $result && $storage->mkdir('trash');
			$result = $result && $storage->mkdir('versions');

			if (!$result) {
				throw new \Exception('Failed to create base directories for group folder ' . $folderId);
			}
		}

		return $storage;
	}

	/**
	 * @param 'files'|'trash'|'versions'|'' $type
	 */
	private function getBaseStorageForFolderRootJail(
		int $folderId,
		?FolderDefinition $folder = null,
		?IUser $user = null,
		bool $inShare = false,
		string $type = 'files',
	): IStorage {
		if (isset($this->cachedFolders['root'])) {
			$parentFolder = $this->cachedFolders['root'];
		} else {
			try {
				/** @var Folder $parentFolder */
				$parentFolder = $this->rootFolder->get('__groupfolders');
			} catch (NotFoundException) {
				$parentFolder = $this->rootFolder->newFolder('__groupfolders');
			}
			$this->cachedFolders['root'] = $parentFolder;
		}

		if ($type !== 'files') {
			if (isset($this->cachedFolders[$type])) {
				$parentFolder = $this->cachedFolders[$type];
			} else {
				try {
					/** @var Folder $parentFolder */
					$parentFolder = $parentFolder->get($type);
				} catch (NotFoundException) {
					$parentFolder = $parentFolder->newFolder($type);
				}
				$this->cachedFolders[$type] = $parentFolder;
			}
		}

		try {
			/** @var Folder $storageFolder */
			$storageFolder = $parentFolder->get((string)$folderId);
		} catch (NotFoundException) {
			$storageFolder = $parentFolder->newFolder((string)$folderId);
		}
		/** @var Storage $rootStorage */
		$rootStorage = $storageFolder->getStorage();
		$rootPath = $storageFolder->getInternalPath();

		// apply acl before jail, trash doesn't get the ACL wrapper as it does its own ACL filtering
		if ($folder && $folder->acl && $user && $type !== 'trash') {
			$aclManager = $this->aclManagerFactory->getACLManager($user);
			$rootStorage = new ACLStorageWrapper([
				'storage' => $rootStorage,
				'acl_manager' => $aclManager,
				'in_share' => $inShare,
				'folder_id' => $folderId,
				// already loaded; the same id MountProvider uses for rule lookups (incl. legacy root-jail)
				'storage_id' => $folder->storageId,
			]);
		}

		if ($this->enableEncryption) {
			return new GroupFolderEncryptionJail([
				'storage' => $rootStorage,
				'root' => $rootPath,
			]);
		}

		return new Jail([
			'storage' => $rootStorage,
			'root' => $rootPath,
		]);
	}

	public function deleteStoragesForFolder(FolderDefinition $folder): void {
		$versionedFileIds = [];
		$storages = [];
		foreach (['files', 'trash', 'versions', ''] as $type) {
			$storage = $this->getBaseStorageForFolder($folder->id, $folder->useSeparateStorage(), $folder, null, false, $type);
			/** @var Cache $cache */
			$cache = $storage->getCache();
			if ($type === 'files' || $type === 'trash') {
				$versionedFileIds = array_merge($versionedFileIds, $this->getFileIdsInCache($cache));
			} elseif ($type === 'versions') {
				$versionedFileIds = array_merge($versionedFileIds, $this->getVersionedFileIds($cache));
			}
			$storages[] = [$storage, $cache];
		}

		foreach ($storages as [$storage, $cache]) {
			$cache->clear();
			$storage->rmdir('');
		}
		$this->deleteVersionEntities($versionedFileIds);
	}

	/**
	 * Delete the rows of `group_folders_versions` belonging to the files of a
	 * folder that is being deleted.
	 *
	 * The rows are keyed by the file id of the versioned file and have no other
	 * reference to the folder they belong to, while the expiry only walks the
	 * versions of existing folders, so without this the rows would stay behind
	 * forever.
	 *
	 * @param int[] $fileIds
	 */
	private function deleteVersionEntities(array $fileIds): void {
		$fileIds = array_unique(array_filter($fileIds));
		if ($fileIds !== []) {
			$this->groupVersionsMapper->deleteVersionsForFileIds(array_values($fileIds));
		}
	}

	/**
	 * All file ids currently cached inside a storage jail of the folder.
	 *
	 * This covers the rows of files that only have metadata for their current
	 * version, which happens when the file was never overwritten and no
	 * physical version file exists yet. The cache is walked through the jail
	 * rather than by numeric storage id because legacy root-jail folders share
	 * one backing storage across folders.
	 *
	 * @return int[]
	 */
	private function getFileIdsInCache(ICache $cache): array {
		$rootEntry = $cache->get('');
		if (!$rootEntry) {
			return [];
		}

		$fileIds = [];
		$folderIds = [(int)$rootEntry->getId()];
		while ($folderIds !== []) {
			$folderId = (int)array_pop($folderIds);
			foreach ($cache->getFolderContentsById($folderId) as $child) {
				if ($child->getMimeType() === ICacheEntry::DIRECTORY_MIMETYPE) {
					$folderIds[] = (int)$child->getId();
				} else {
					$fileIds[] = (int)$child->getId();
				}
			}
		}

		return $fileIds;
	}

	/**
	 * The file ids of all files with physical version files, which are the
	 * names of the top-level entries of the versions storage.
	 *
	 * This covers the rows of files whose filecache entry is already gone,
	 * e.g. when moving the file to the trash did not keep its id.
	 *
	 * @return int[]
	 */
	private function getVersionedFileIds(ICache $cache): array {
		$rootEntry = $cache->get('');
		if (!$rootEntry) {
			return [];
		}

		$fileIds = [];
		foreach ($cache->getFolderContentsById((int)$rootEntry->getId()) as $child) {
			$fileId = (int)$child->getName();
			if ($fileId > 0) {
				$fileIds[] = $fileId;
			}
		}

		return $fileIds;
	}

	private function getObjectStorageKey(int $folderId): string {
		$configs = $this->primaryObjectStoreConfig->getObjectStoreConfigs();
		if ($this->primaryObjectStoreConfig->hasMultipleObjectStorages()) {
			$configKey = 'object_store_key_' . $folderId;
			$storageConfigKey = $this->appConfig->getValueString(Application::APP_ID, $configKey);
			if (!$storageConfigKey) {
				$storageConfigKey = isset($configs['groupfolders']) ? $this->primaryObjectStoreConfig->resolveAlias('groupfolders') : $this->primaryObjectStoreConfig->resolveAlias('default');
				$this->appConfig->setValueString(Application::APP_ID, $configKey, $storageConfigKey);
			}
			return $storageConfigKey;
		}

		return 'default';
	}

	/**
	 * @param array<string, mixed> $objectStoreConfig
	 */
	private function getObjectStorageBucket(int $folderId, array $objectStoreConfig, ?string $overwriteBucket = null): string {
		$bucketKey = 'object_store_bucket_' . $folderId;
		$bucket = $this->appConfig->getValueString(Application::APP_ID, $bucketKey);
		if (!$bucket) {
			if ($overwriteBucket !== null) {
				$bucket = $overwriteBucket;
			} else {
				$arguments = $objectStoreConfig['arguments'];
				if (!is_array($arguments)) {
					throw new Exception('arguments is not an array.');
				}

				$bucketBase = $arguments['bucket'];
				if ($bucketBase !== null && !is_string($bucketBase)) {
					throw new Exception('bucket is not a string.');
				}
				$bucketBase ??= '';

				$bucket = $bucketBase . $this->calculateBucketNum((string)$folderId, $arguments);
			}

			$this->appConfig->setValueString(Application::APP_ID, $bucketKey, $bucket);
		}

		return $bucket;
	}

	/**
	 * logic taken from OC\Files\ObjectStore\Mapper which we can't use because it requires an IUser
	 * @param array<mixed, mixed> $arguments
	 */
	private function calculateBucketNum(string $key, array $arguments): string {
		$numBuckets = $arguments['num_buckets'];
		if ($numBuckets !== null && !is_int($numBuckets)) {
			throw new Exception('num_buckets is not an integer.');
		}
		$numBuckets ??= 64;

		// Get the bucket config and shift if provided.
		// Allow us to prevent writing in old filled buckets
		$minBucket = $arguments['min_bucket'];
		if ($minBucket !== null && !is_int($minBucket)) {
			throw new Exception('min_bucket is not an integer.');
		}
		$minBucket ??= 0;

		$hash = md5($key);
		$num = hexdec(substr($hash, 0, 4));

		return (string)(($num % ($numBuckets - $minBucket)) + $minBucket);
	}
}
