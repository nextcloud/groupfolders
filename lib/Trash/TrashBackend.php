<?php

declare (strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Trash;

use OC\Encryption\Exceptions\DecryptionFailedException;
use OC\Files\Node\NonExistingFile;
use OC\Files\Node\NonExistingFolder;
use OC\Files\Storage\Wrapper\Jail;
use OC\Files\View;
use OCA\Files_Trashbin\Events\BeforeNodeRestoredEvent;
use OCA\Files_Trashbin\Events\NodeRestoredEvent;
use OCA\Files_Trashbin\Expiration;
use OCA\Files_Trashbin\Trash\ITrashBackend;
use OCA\Files_Trashbin\Trash\ITrashItem;
use OCA\GroupFolders\ACL\ACLManagerFactory;
use OCA\GroupFolders\Folder\FolderDefinition;
use OCA\GroupFolders\Folder\FolderDefinitionWithPermissions;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Folder\FolderWithMappingsAndCache;
use OCA\GroupFolders\Mount\GroupFolderStorage;
use OCA\GroupFolders\Mount\MountProvider;
use OCA\GroupFolders\Versions\VersionsBackend;
use OCP\Constants;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Exceptions\AbortedEventException;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\Files\Storage\IStorageFactory;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * @psalm-import-type TrashItemData from TrashManager
 */
class TrashBackend implements ITrashBackend {
	private ?VersionsBackend $versionsBackend = null;

	public function __construct(
		private readonly FolderManager $folderManager,
		private readonly TrashManager $trashManager,
		private readonly ACLManagerFactory $aclManagerFactory,
		private readonly IRootFolder $rootFolder,
		private readonly LoggerInterface $logger,
		private readonly IUserManager $userManager,
		private readonly IUserSession $userSession,
		private readonly MountProvider $mountProvider,
		private readonly IMountManager $mountManager,
		private readonly IStorageFactory $storageFactory,
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	public function setVersionsBackend(VersionsBackend $versionsBackend): void {
		$this->versionsBackend = $versionsBackend;
	}

	/**
	 * @return list<ITrashItem>
	 */
	public function listTrashRoot(IUser $user): array {
		$folders = $this->folderManager->getFoldersForUser($user);

		return $this->getTrashForFolders($user, $folders);
	}

	public function getTrashRootItem(IUser $user, string $name): ?ITrashItem {
		$folders = $this->folderManager->getFoldersForUser($user);

		return $this->getTrashItemForFolders($user, $folders, $name);
	}

	/**
	 * @return list<ITrashItem>
	 */
	public function listTrashFolder(ITrashItem $folder): array {
		if (!$folder instanceof GroupTrashItem) {
			return [];
		}

		$user = $folder->getUser();
		$folderNode = $this->getNodeForTrashItem($user, $folder);
		if (!$folderNode instanceof Folder) {
			return [];
		}

		$content = $folderNode->getDirectoryListing();
		$folderId = $folder->getId();
		if ($folderId === null) {
			throw new RuntimeException('Failed to get id of folder.');
		}
		$this->aclManagerFactory->getACLManager($user)->preloadRulesForFolder($folder->getGroupFolderStorageId(), $folderId);

		return array_values(array_filter(array_map(function (Node $node) use ($folder, $user): ?GroupTrashItem {
			$item = new GroupTrashItem(
				$this,
				$folder->getInternalOriginalLocation() . '/' . $node->getName(),
				$folder->getDeletedTime(),
				$folder->getTrashPath() . '/' . $node->getName(),
				$node,
				$user,
				$folder->getGroupFolderMountPoint(),
				$folder->getDeletedBy(),
				$folder->folder,
			);

			if (!$this->userHasAccessToItem($item)) {
				return null;
			}

			return $item;
		}, $content)));
	}

	/**
	 * @throws NotPermittedException
	 */
	public function restoreItem(ITrashItem $item): void {
		if (!($item instanceof GroupTrashItem)) {
			throw new \LogicException('Trying to restore normal trash item in group folder trash backend');
		}

		$user = $item->getUser();
		$userFolder = $this->rootFolder->getUserFolder($user->getUID());
		$folderId = $item->folder->id;
		$node = $this->getNodeForTrashItem($user, $item);
		if ($node === null) {
			throw new NotFoundException();
		}

		if (!$this->userHasAccessToItem($item, Constants::PERMISSION_UPDATE)) {
			throw new NotPermittedException();
		}

		$folderPermissions = $this->folderManager->getFolderPermissionsForUser($item->getUser(), $folderId);
		if (($folderPermissions & Constants::PERMISSION_UPDATE) !== Constants::PERMISSION_UPDATE) {
			throw new NotPermittedException();
		}

		$trashStorage = $node->getStorage();
		/** @var Folder $targetFolder */
		$targetFolder = $userFolder->get($item->getGroupFolderMountPoint());
		$originalLocation = $item->getInternalOriginalLocation();

		if ($originalLocation === '') {
			$originalLocation = $item->getInternalPath();
		}

		$parent = dirname($originalLocation);
		if ($parent === '.') {
			$parent = '';
		}

		if ($parent !== '' && !$targetFolder->nodeExists($parent)) {
			$originalLocation = basename($originalLocation);
		}

		if ($targetFolder->nodeExists($originalLocation)) {
			$info = pathinfo($originalLocation);
			$i = 1;

			do {
				$target = $info['dirname'] ?? '';
				if ($target === '.') {
					$target = '';
				}

				$target .= $info['filename'];
				$target .= ' (' . $i . ')';

				if (isset($info['extension'])) {
					$target .= '.' . $info['extension'];
				}

				$originalLocation = $target;
				$i++;
			} while ($targetFolder->nodeExists($originalLocation));
		}

		$targetLocation = $targetFolder->getInternalPath() . '/' . $originalLocation;
		$targetStorage = $targetFolder->getStorage();
		$trashLocation = $node->getInternalPath();

		// Follow files_trashbin's behaviour, if the event listeners abort the restore, leave the item
		// in the trash without an error.
		$run = true; // legacy pass-by-ref variable
		$targetPath = $targetFolder->getPath() . '/' . $originalLocation;
		$view = Server::get(View::class);
		$targetNode = $node instanceof Folder
			? new NonExistingFolder($this->rootFolder, $view, $targetPath)
			: new NonExistingFile($this->rootFolder, $view, $targetPath);
		if (class_exists(BeforeNodeRestoredEvent::class)) {
			try {
				$this->eventDispatcher->dispatchTyped(new BeforeNodeRestoredEvent($node, $targetNode, $run));
			} catch (AbortedEventException) {
				return;
			}
		}

		try {
			$targetStorage->moveFromStorage($trashStorage, $trashLocation, $targetLocation);
			$targetStorage->getUpdater()->renameFromStorage($trashStorage, $trashLocation, $targetLocation);
		} catch (DecryptionFailedException) {
			// Before https://github.com/nextcloud/groupfolders/pull/3425 the key would be in the wrong place, leading to the decryption failure.
			// for those we fall back to the old restore behavior
			[$unwrappedTargetStorage, $unwrappedTargetLocation] = $this->unwrapJails($targetStorage, $targetLocation);
			[$unwrappedTrashStorage, $unwrappedTrashLocation] = $this->unwrapJails($trashStorage, $trashLocation);
			$unwrappedTargetStorage->moveFromStorage($unwrappedTrashStorage, $unwrappedTrashLocation, $unwrappedTargetLocation);
			$unwrappedTargetStorage->getUpdater()->renameFromStorage($unwrappedTrashStorage, $unwrappedTrashLocation, $unwrappedTargetLocation);
		}
		$this->trashManager->removeItem($folderId, $item->getName(), $item->getDeletedTime());
		\OCP\Util::emitHook(
			'\OCA\Files_Trashbin\Trashbin',
			'post_restore',
			[
				'filePath' => '/' . $item->getGroupFolderMountPoint() . '/' . $originalLocation,
				'trashPath' => $item->getPath(),
			],
		);

		// Typed event as dispatched by the server trashbin. The hook above is kept for existing listeners.
		if (class_exists(NodeRestoredEvent::class)) {
			// The item is restored at this point, so a failing lookup must not fail the request. As the server
			// trashbin does, fall back to a node for the path:
			// https://github.com/nextcloud/server/blob/66aea576d62e82af829f1992c1eeed80a9c7cdfd/apps/files_trashbin/lib/Trashbin.php#L1234-L1246
			try {
				$targetNode = $targetFolder->get($originalLocation);
			} catch (NotFoundException|NotPermittedException) {
				// $targetNode is a NonExistingFolder or NonExistingFile
			}
			$this->eventDispatcher->dispatchTyped(new NodeRestoredEvent($node, $targetNode));
		}
	}

	/**
	 * @return array{IStorage, string}
	 */
	private function unwrapJails(IStorage $storage, string $internalPath): array {
		$unJailedInternalPath = $internalPath;
		$unJailedStorage = $storage;
		while ($unJailedStorage->instanceOfStorage(Jail::class)) {
			$unJailedStorage = $unJailedStorage->getWrapperStorage();
			if ($unJailedStorage instanceof Jail) {
				$unJailedInternalPath = $unJailedStorage->getUnjailedPath($unJailedInternalPath);
			}
		}
		return [$unJailedStorage, $unJailedInternalPath];
	}

	/**
	 * An item that is already gone from storage is not a failure to delete: its cache
	 * entry and trash record still have to be cleaned up, otherwise an interrupted
	 * delete leaves the item stuck in the trashbin forever.
	 */
	private function unlinkTrashNode(Node $node): bool {
		$storage = $node->getStorage();
		$internalPath = $node->getInternalPath();

		return $storage->unlink($internalPath) !== false || !$storage->file_exists($internalPath);
	}

	/**
	 * @throws \LogicException
	 * @throws \Exception
	 */
	public function removeItem(ITrashItem $item): void {
		if (!($item instanceof GroupTrashItem)) {
			throw new \LogicException('Trying to remove normal trash item in group folder trash backend');
		}

		$user = $item->getUser();
		$folderId = $item->folder->id;
		$node = $this->getNodeForTrashItem($user, $item);
		if ($node === null) {
			throw new NotFoundException();
		}

		if (!$this->userHasAccessToItem($item, Constants::PERMISSION_DELETE)) {
			throw new NotPermittedException();
		}

		$folderPermissions = $this->folderManager->getFolderPermissionsForUser($item->getUser(), $folderId);
		if (($folderPermissions & Constants::PERMISSION_DELETE) !== Constants::PERMISSION_DELETE) {
			throw new NotPermittedException();
		}

		if (!$this->unlinkTrashNode($node)) {
			throw new \Exception('Failed to remove item from trashbin');
		}

		$node->getStorage()->getCache()->remove($node->getInternalPath());
		if ($item->isRootItem()) {
			$this->trashManager->removeItem($folderId, $item->getName(), $item->getDeletedTime());
		}
	}

	public function moveToTrash(IStorage $storage, string $internalPath): bool {
		if ($storage->instanceOfStorage(GroupFolderStorage::class) && $storage->isDeletable($internalPath)) {
			/** @var GroupFolderStorage $storage */
			$name = basename($internalPath);
			$fileEntry = $storage->getCache()->get($internalPath);
			if ($fileEntry === false) {
				throw new RuntimeException('Failed to get cache entry.');
			}

			$folder = $storage->getFolder();
			$folderId = $storage->getFolderId();

			$trashFolder = $this->setupTrashFolder($folder, $storage->getUser());
			$trashStorage = $trashFolder->getStorage();

			$originalLocation = $internalPath;
			if ($storage->instanceOfStorage(ISharedStorage::class)) {
				/** @var Jail $jail */
				$jail = $storage->getWrapperStorage();
				$originalLocation = $jail->getUnjailedPath($originalLocation);
			}

			$deletedBy = $this->userSession->getUser();

			// Insert the trash record before moving the file so that the
			// on-disk name already matches the confirmed deleted_time.
			// The unique constraint on (folder_id, name, deleted_time) uses
			// second granularity, so concurrent deletes of same-named files
			// can collide.  Retry with an incremented timestamp on conflict.
			//
			// Start at a second that is free for this name: not used by an existing trash row and not taken by a
			// file in the trash folder. Without this, every same-named delete within one second caused a unique
			// constraint violation, which on PostgreSQL also aborts a surrounding transaction (SQLSTATE 25P02), and
			// after the last retry the file was moved without a trash row, to a name a later delete could overwrite.
			$taken = array_fill_keys(array_column($this->trashManager->listTrashItemForFolders([$folderId], $name), 'deleted_time'), true);
			$time = time();
			$isFree = fn (int $candidate): bool => !isset($taken[$candidate])
				&& !$trashStorage->file_exists($trashFolder->getInternalPath() . '/' . $name . '.d' . $candidate);
			while (!$isFree($time)) {
				$time++;
			}
			$inserted = false;
			for ($retry = 0; $retry < 10; $retry++) {
				try {
					$this->trashManager->addTrashItem($folderId, $name, $time, $originalLocation, $fileEntry->getId(), $deletedBy?->getUID() ?? '');
					$inserted = true;
					break;
				} catch (\OCP\DB\Exception $e) {
					if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
						// a concurrent delete took this second; try the next free one
						do {
							$time++;
						} while (!$isFree($time));
					} else {
						throw $e;
					}
				}
			}
			if (!$inserted) {
				// Never move without a trash row: the file could not be restored and a later delete could overwrite it.
				throw new RuntimeException('Could not reserve a trash entry for ' . $name . ' in group folder ' . $folderId);
			}

			$trashName = $name . '.d' . $time;
			$targetInternalPath = $trashFolder->getInternalPath() . '/' . $trashName;
			if ($trashStorage->file_exists($targetInternalPath)) {
				// should not happen after the checks above; never overwrite an existing trash file
				$this->trashManager->removeItem($folderId, $name, $time);
				throw new RuntimeException('Trash target already exists for ' . $name . ' in group folder ' . $folderId);
			}
			try {
				$result = $trashStorage->moveFromStorage($storage, $internalPath, $targetInternalPath);
			} catch (\Exception $e) {
				// Move threw — clean up the DB record to avoid an orphaned trash entry
				$this->trashManager->removeItem($folderId, $name, $time);
				throw $e;
			}
			if ($result) {
				// some storage backends (object/encryption) can either already move the cache item or cause the target to be scanned
				// so we only conditionally do the cache move here
				if (!$trashStorage->getCache()->inCache($targetInternalPath)) {
					// doesn't exist in target yet, do the move
					$trashStorage->getCache()->moveFromCache($storage->getCache(), $internalPath, $targetInternalPath);
				} elseif ($storage->getCache()->inCache($internalPath)) {
					// exists in both source and target, cleanup source
					$storage->getCache()->remove($internalPath);
				}
			} else {
				// Move failed — clean up the DB record to avoid an orphaned trash entry
				$this->trashManager->removeItem($folderId, $name, $time);
				throw new \Exception('Failed to move group folder item to trash');
			}

			return true;
		}

		return false;
	}

	private function userHasAccessToItem(
		GroupTrashItem $item,
		int $permission = Constants::PERMISSION_READ,
		string $pathInsideItem = '',
	): bool {
		try {
			$aclManager = $this->aclManagerFactory->getACLManager($item->getUser());
			$trashPath = $this->getUnJailedPath($item->getTrashNode()) . $pathInsideItem;
			// Without rules on the trash path (the usual case: a deleted file keeps only its own rules), the original
			// location decides. Otherwise the base permission alone counts on the trash path, which is 0 for regular
			// users in a folder with acl_default_no_permission, so they could never see or restore what they deleted.
			$trashRules = $aclManager->getRelevantRulesForPath($item->getGroupTrashFolderStorageId(), [ltrim($trashPath, '/')]);
			$hasTrashRules = array_filter($trashRules, static fn (array $rules): bool => $rules !== []) !== [];
			$activePermissions = $hasTrashRules
				? $aclManager->getACLPermissionsForPath($item->folder->id, $item->getGroupTrashFolderStorageId(), $trashPath)
				: Constants::PERMISSION_ALL;
			$originalPath = $item->folder->rootCacheEntry->getPath() . '/' . $item->getInternalOriginalLocation() . $pathInsideItem;
			$originalLocationPermissions = $aclManager->getACLPermissionsForPath($item->folder->id, $item->getGroupFolderStorageId(), $originalPath);
		} catch (\Exception $e) {
			$this->logger->warning("Failed to get permissions for {$item->getPath()}", ['exception' => $e]);
			return false;
		}

		return (bool)($activePermissions & $permission & $originalLocationPermissions);
	}

	private function getNodeForTrashItem(IUser $user, ITrashItem $trashItem): ?Node {
		if (!($trashItem instanceof GroupTrashItem)) {
			throw new \LogicException('Trying to remove normal trash item in group folder trash backend');
		}

		$folderId = $trashItem->folder->id;
		$path = $trashItem->getFullInternalPath();
		$folders = $this->folderManager->getFoldersForUser($user, $folderId);
		foreach ($folders as $groupFolder) {
			if ($groupFolder->id === $folderId) {
				$trashRoot = $this->setupTrashFolder($groupFolder, $user);
				try {
					$node = $trashRoot->get($path);
					if (!$this->userHasAccessToItem($trashItem)) {
						return null;
					}

					return $node;
				} catch (NotFoundException) {
					return null;
				}
			}
		}

		return null;
	}

	private function setupTrashFolder(FolderDefinition $folder, ?IUser $user = null): Folder {
		$folderId = $folder->id;

		$uid = $user ? $user->getUID() : 'dummy';

		$mountPoint = '/' . $uid . '/files_trashbin/groupfolders/' . $folderId;
		$mount = $this->mountManager->find($mountPoint);
		if ($mount === null) {
			throw new \RuntimeException('Failed to get mount for mountpoint.');
		}

		if ($mount->getMountPoint() !== $mountPoint) {
			$trashMount = $this->mountProvider->getTrashMount(
				$folder,
				$mountPoint,
				$this->storageFactory,
				$user,
			);
			$this->mountManager->addMount($trashMount);
		}

		$folder = $this->rootFolder->get('/' . $uid . '/files_trashbin/groupfolders/' . $folderId);
		if (!$folder instanceof Folder) {
			throw new RuntimeException('Trash folder was not a folder.');
		}

		return $folder;
	}

	private function getUnJailedPath(Node $node): string {
		$storage = $node->getStorage();
		$path = $node->getInternalPath();
		while ($storage->instanceOfStorage(Jail::class)) {
			/** @var Jail $storage */
			$path = $storage->getUnjailedPath($path);
			$storage = $storage->getUnjailedStorage();
		}

		return $path;
	}

	/**
	 * @param array<string, TrashItemData> $indexedRows
	 */
	private function nodeToTrashItem(Node $item, IUser $user, FolderDefinitionWithPermissions $folder, array $indexedRows): GroupTrashItem {
		$pathParts = pathinfo($item->getName());
		$timestamp = (int)substr($pathParts['extension'] ?? '', 1);
		$name = $pathParts['filename'];
		$key = $folder->id . '/' . $name . '/' . $timestamp;

		$originalLocation = $indexedRows[$key]['original_location'] ?? '';
		$deletedBy = $indexedRows[$key]['deleted_by'] ?? '';

		return new GroupTrashItem(
			$this,
			$originalLocation,
			$timestamp,
			'/' . $folder->id . '/' . $item->getName(),
			$item,
			$user,
			$folder->mountPoint,
			$this->userManager->get($deletedBy),
			$folder,
		);
	}

	/**
	 * @param list<FolderDefinitionWithPermissions> $folders
	 * @return list<ITrashItem>
	 */
	private function getTrashForFolders(IUser $user, array $folders): array {
		$folderIds = array_map(fn (FolderDefinitionWithPermissions $folder): int => $folder->id, $folders);
		$indexedRows = $this->trashManager->listTrashForFolders($folderIds);

		$items = [];
		foreach ($folders as $folder) {
			// note that we explicitly don't pass the user here, was we need to get all trash items,
			// not only the trash items we have access to (so we can get their original paths)
			// we apply acl filtering later to get the correct permissions again
			$trashFolder = $this->setupTrashFolder($folder);
			$content = $trashFolder->getDirectoryListing();

			$itemsForFolder = array_map(function (Node $item) use ($user, $folder, $indexedRows): GroupTrashItem {
				return $this->nodeToTrashItem($item, $user, $folder, $indexedRows);
			}, $content);
			$originalLocations = array_map(fn (GroupTrashItem $item): string => $item->getOriginalLocation(), $itemsForFolder);
			$itemsByOriginalLocation = array_combine($originalLocations, $itemsForFolder);

			// perform per-item ACL checks if the user doesn't have manage permissions
			if ($folder->acl) {
				$userCanManageAcl = $this->folderManager->canManageACL($folder->id, $user, true);
				if (!$userCanManageAcl) {
					$this->aclManagerFactory->getACLManager($user)->preloadRulesForFolder($folder->storageId, $trashFolder->getId());

					$itemsForFolder = array_filter($itemsForFolder, function (GroupTrashItem $item) use ($itemsByOriginalLocation): bool {
						// if we for any reason lost track of the original location, hide the item for non-managers as a fail-safe
						if ($item->getInternalOriginalLocation() === '') {
							return false;
						}

						if (!$this->userHasAccessToItem($item)) {
							return false;
						}

						// if a parent of the original location has also been deleted, we also need to check it based on the now-deleted parent path
						foreach ($this->getDeletedParentOriginalPaths($item->getOriginalLocation(), $itemsByOriginalLocation) as $parentItem) {
							$pathInsideParentItem = dirname(substr($item->getInternalOriginalLocation(), strlen($parentItem->getInternalOriginalLocation())));
							if (!$this->userHasAccessToItem($parentItem, Constants::PERMISSION_READ, $pathInsideParentItem)) {
								return false;
							}
						}

						return true;
					});
				}
			}
			$items[] = $itemsForFolder;
		}

		return array_values(array_merge(...$items));
	}

	/**
	 * @param array<string, TrashItemData> $indexedRows
	 * @return array<string, GroupTrashItem>
	 */
	private function getTrashItemsByOriginalLocation(IUser $user, FolderDefinitionWithPermissions $folder, array $indexedRows, Folder $trashFolder): array {
		$itemsForFolder = array_filter(array_map(function (array $item) use ($user, $folder, $indexedRows, $trashFolder): ?GroupTrashItem {
			if ($item['folder_id'] !== $folder->id) {
				return null;
			}

			try {
				$node = $trashFolder->get($item['name'] . '.d' . $item['deleted_time']);
				return $this->nodeToTrashItem($node, $user, $folder, $indexedRows);
			} catch (NotFoundException) {
				return null;
			}
		}, $indexedRows));

		$originalLocations = array_map(fn (GroupTrashItem $item): string => $item->getOriginalLocation(), $itemsForFolder);
		return array_combine($originalLocations, $itemsForFolder);
	}

	/**
	 * @param list<FolderDefinitionWithPermissions> $folders
	 */
	private function getTrashItemForFolders(IUser $user, array $folders, string $name): ?GroupTrashItem {
		$folderIds = array_map(fn (FolderDefinitionWithPermissions $folder): int => $folder->id, $folders);
		$strippedName = pathinfo($name, PATHINFO_FILENAME);
		$indexedRows = $this->trashManager->listTrashItemForFolders($folderIds, $strippedName);
		$originalPaths = array_map(fn (array $row) => $row['original_location'], $indexedRows);
		$indexedRows = array_merge(
			$indexedRows,
			$this->trashManager->getOriginalParentsForFolders($folderIds, $originalPaths),
		);

		foreach ($folders as $folder) {
			// note that we explicitly don't pass the user here, was we need to get all trash items,
			// not only the trash items we have access to (so we can get their original paths)
			// we apply acl filtering later to get the correct permissions again
			$trashFolder = $this->setupTrashFolder($folder);
			try {
				$item = $trashFolder->get($name);
			} catch (NotFoundException) {
				continue;
			}

			$trashItem = $this->nodeToTrashItem($item, $user, $folder, $indexedRows);

			$itemsByOriginalLocation = $this->getTrashItemsByOriginalLocation($user, $folder, $indexedRows, $trashFolder);

			// perform per-item ACL checks if the user doesn't have manage permissions
			if ($folder->acl) {
				$userCanManageAcl = $this->folderManager->canManageACL($folder->id, $user, true);
				if (!$userCanManageAcl) {
					$this->aclManagerFactory->getACLManager($user)->preloadRulesForFolder($folder->storageId, $trashFolder->getId());
					// if we for any reason lost track of the original location, hide the item for non-managers as a fail-safe
					if ($trashItem->getInternalOriginalLocation() === '') {
						continue;
					}

					if (!$this->userHasAccessToItem($trashItem)) {
						continue;
					}

					// if a parent of the original location has also been deleted, we also need to check it based on the now-deleted parent path
					foreach ($this->getDeletedParentOriginalPaths($trashItem->getOriginalLocation(), $itemsByOriginalLocation) as $parentItem) {
						$pathInsideParentItem = dirname(substr($trashItem->getInternalOriginalLocation(), strlen($parentItem->getInternalOriginalLocation())));
						if (!$this->userHasAccessToItem($parentItem, Constants::PERMISSION_READ, $pathInsideParentItem)) {
							continue 2;
						}
					}
				}
			}
			return $trashItem;
		}

		return null;
	}

	/**
	 * @param array<string, GroupTrashItem> $trashItemsByOriginalPath
	 * @return list<GroupTrashItem>
	 */
	private function getDeletedParentOriginalPaths(string $path, array $trashItemsByOriginalPath): array {
		$parentItems = [];
		while ($path !== '') {
			$path = dirname($path);

			if ($path === '.' || $path === '/') {
				break;
			} elseif (isset($trashItemsByOriginalPath[$path])) {
				$parentItems[] = $trashItemsByOriginalPath[$path];
			}
		}

		return $parentItems;
	}

	public function getTrashNodeById(IUser $user, int $fileId): ?Node {
		$folders = $this->folderManager->getFoldersForUser($user);
		$folderIds = array_map(fn (FolderDefinition $folder) => $folder->id, $folders);

		$infos = $this->trashManager->getTrashItemForFileId($fileId);
		$key = $infos['folder_id'] . '/' . $infos['name'] . '/' . $infos['deleted_time'];
		$indexedRows = array_merge(
			[$key => $infos],
			$this->trashManager->getOriginalParentsForFolders($folderIds, [$infos['original_location']]),
		);

		try {
			foreach ($folders as $folder) {
				$trashFolder = $this->setupTrashFolder($folder, $user);
				if ($path = $trashFolder->getStorage()->getCache()->getPathById($fileId)) {
					$node = $trashFolder->get($path);
					$trashItem = $this->nodeToTrashItem($node, $user, $folder, $indexedRows);
					if (!$this->userHasAccessToItem($trashItem)) {
						continue;
					}

					$itemsByOriginalLocation = $this->getTrashItemsByOriginalLocation($user, $folder, $indexedRows, $trashFolder);

					// if a parent of the original location has also been deleted, we also need to check it based on the now-deleted parent path
					foreach ($this->getDeletedParentOriginalPaths($trashItem->getOriginalLocation(), $itemsByOriginalLocation) as $parentItem) {
						$pathInsideParentItem = dirname(substr($trashItem->getInternalOriginalLocation(), strlen($parentItem->getInternalOriginalLocation())));
						if (!$this->userHasAccessToItem($parentItem, Constants::PERMISSION_READ, $pathInsideParentItem)) {
							continue 2;
						}
					}

					return $node;
				}
			}
			return null;
		} catch (NotFoundException) {
			return null;
		}
	}

	public function cleanTrashFolder(FolderDefinitionWithPermissions $folder): void {
		$trashFolder = $this->setupTrashFolder($folder);

		foreach ($trashFolder->getDirectoryListing() as $node) {
			$node->delete();
		}

		$this->trashManager->emptyTrashbin($folder->id);
	}

	/**
	 * @return array{int, int|float}
	 */
	public function expire(Expiration $expiration): array {
		$size = 0;
		$count = 0;

		$folders = $this->folderManager->getAllFoldersWithSize();
		$folders = array_map(fn (FolderWithMappingsAndCache $folder): FolderDefinitionWithPermissions => FolderDefinitionWithPermissions::fromFolder($folder, $folder->rootCacheEntry, Constants::PERMISSION_ALL), $folders);
		foreach ($folders as $folder) {
			$folderId = $folder->id;
			$trashItems = $this->trashManager->listTrashForFolders([$folderId]);

			// calculate size of trash items
			$sizeInTrash = 0;
			$trashFolder = $this->setupTrashFolder($folder);
			$nodes = []; // cache
			foreach ($trashItems as $groupTrashItem) {
				$nodeName = $groupTrashItem['name'] . '.d' . $groupTrashItem['deleted_time'];
				try {
					$nodes[$nodeName] = $node = $trashFolder->get($nodeName);
				} catch (NotFoundException) {
					$this->trashManager->removeItem($folderId, $groupTrashItem['name'], $groupTrashItem['deleted_time']);
					continue;
				}

				$sizeInTrash += $node->getSize();
			}

			$folderSize = $folder->rootCacheEntry->getSize();

			foreach ($trashItems as $groupTrashItem) {
				$nodeName = $groupTrashItem['name'] . '.d' . $groupTrashItem['deleted_time'];
				if (!isset($nodes[$nodeName])) {
					continue;
				}

				$node = $nodes[$nodeName];

				if ($expiration->isExpired($groupTrashItem['deleted_time'], $folder->quota > 0 && $folder->quota < ($folderSize + $sizeInTrash))) {
					$this->logger->debug('expiring ' . $node->getPath());
					if (!$this->unlinkTrashNode($node)) {
						$this->logger->error('Failed to remove item from trashbin: ' . $node->getPath());
						continue;
					}

					// only count up after checking if removal is possible
					$count += 1;
					$size += $node->getSize();
					$folderSize -= $node->getSize();
					$node->getStorage()->getCache()->remove($node->getInternalPath());
					$this->trashManager->removeItem($folderId, $groupTrashItem['name'], $groupTrashItem['deleted_time']);
					if (!is_null($groupTrashItem['file_id']) && !is_null($this->versionsBackend)) {
						$this->versionsBackend->deleteAllVersionsForFile($folder, $groupTrashItem['file_id']);
					}
				} else {
					$this->logger->debug($node->getPath() . " isn't set to be expired yet, stopping expiry");
					break;
				}
			}
		}

		return [$count, $size];
	}

	public function updateTrashedChildren(IStorage $fromFolder, IStorage $toFolder, string $fromLocation, string $toLocation): void {
		/** @var GroupFolderStorage $fromFolder */
		/** @var GroupFolderStorage $toFolder */
		$fromFolderId = $fromFolder->getFolderId();
		$toFolderId = $toFolder->getFolderId();

		// Move the trash items to their new storage
		if ($fromFolder->getCache()->getNumericStorageId() !== $toFolder->getCache()->getNumericStorageId()) {
			$this->moveTrashItems($fromFolderId, $toFolderId, $fromLocation);
		}

		// Update entries in group_folder_trash
		$this->trashManager->updateTrashedChildren($fromFolderId, $toFolderId, $fromLocation, $toLocation);
	}

	private function moveTrashItems(int $fromFolderId, int $toFolderId, string $fromLocation): void {
		try {
			$toFolderDefinition = $this->folderManager->getFolder($toFolderId);
			if ($toFolderDefinition === null) {
				return;
			}
			$destinationFolder = $this->setupTrashFolder($toFolderDefinition);

			$fromFolderDefinition = $this->folderManager->getFolder($fromFolderId);
			if ($fromFolderDefinition === null) {
				return;
			}
			$sourceFolder = $this->setupTrashFolder($fromFolderDefinition);

			foreach ($this->trashManager->getTrashItemsFromSubfolder($fromFolderId, $fromLocation) as $item) {
				$trashPath = $item['name'] . '.d' . $item['deleted_time'];
				$trashNode = $sourceFolder->get($trashPath);
				$trashNode->move($destinationFolder->getPath() . '/' . $trashPath);
			}
		} catch (\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
		}
	}

	/**
	 * Find trash items whose `group_folders_trash` row was updated to point to a
	 * new group folder but the actual entries weren't.
	 *
	 * @return int the number of trash items that were moved
	 */
	public function repairMisplacedTrashItems(): int {
		$folders = $this->folderManager->getAllFolders();
		if ($folders === []) {
			return 0;
		}

		$trashFoldersById = [];
		foreach ($folders as $folderId => $folder) {
			try {
				$trashFoldersById[$folderId] = $this->setupTrashFolder($folder);
			} catch (\Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
			}
		}

		/** @var list<array{folderId: int, filename: string}> $missing */
		$missing = [];
		foreach ($trashFoldersById as $folderId => $trashFolder) {
			foreach ($this->trashManager->listTrashForFolders([$folderId]) as $row) {
				$filename = $row['name'] . '.d' . $row['deleted_time'];
				if (!$trashFolder->nodeExists($filename)) {
					$missing[] = ['folderId' => $folderId, 'filename' => $filename];
				}
			}
		}

		$fixed = 0;
		foreach ($trashFoldersById as $candidateFolderId => $candidateTrashFolder) {
			if ($missing === []) {
				break;
			}

			foreach ($missing as $index => $entry) {
				if ($entry['folderId'] === $candidateFolderId || !$candidateTrashFolder->nodeExists($entry['filename'])) {
					continue;
				}

				try {
					$candidateTrashFolder->get($entry['filename'])
						->move($trashFoldersById[$entry['folderId']]->getPath() . '/' . $entry['filename']);
					$fixed++;
				} catch (\Exception $e) {
					$this->logger->error($e->getMessage(), ['exception' => $e]);
				}

				unset($missing[$index]);
			}
		}

		return $fixed;
	}
}
