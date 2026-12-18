<?php

declare (strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Folder;

use OC\Files\Cache\Cache;
use OC\Files\Filesystem;
use OC\Files\Node\Node;
use OCA\Circles\CirclesManager;
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Member;
use OCA\Circles\Model\Probes\CircleProbe;
use OCA\GroupFolders\ACL\UserMapping\IUserMapping;
use OCA\GroupFolders\ACL\UserMapping\IUserMappingManager;
use OCA\GroupFolders\ACL\UserMapping\UserMapping;
use OCA\GroupFolders\AppInfo\Application;
use OCA\GroupFolders\AuditLog\Operation;
use OCA\GroupFolders\Mount\FolderStorageManager;
use OCA\GroupFolders\Mount\GroupMountPoint;
use OCA\GroupFolders\ResponseDefinitions;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AutoloadNotAllowedException;
use OCP\Constants;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\FileInfo;
use OCP\Files\IMimeTypeLoader;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use Psr\Container\ContainerExceptionInterface;
use Psr\Log\LoggerInterface;

/**
 * @phpstan-import-type GroupFoldersGroup from ResponseDefinitions
 * @phpstan-import-type GroupFoldersCircle from ResponseDefinitions
 * @phpstan-import-type GroupFoldersUser from ResponseDefinitions
 * @phpstan-import-type GroupFoldersAclManage from ResponseDefinitions
 * @phpstan-import-type GroupFoldersApplicable from ResponseDefinitions
 * @phpstan-type InternalFolderMapping = array{
 *   folder_id: int,
 *   mapping_type: 'user'|'group'|'circle',
 *   mapping_id: string,
 * }
 */
class FolderManager {
	public const SPACE_DEFAULT = -4;

	/**
	 * Per-request cache of `acl_default_no_permission`; the value only changes on
	 * folder creation, so it is safe to reuse for the whole request.
	 *
	 * @var array<int, bool>
	 */
	private array $aclDefaultNoPermissionCache = [];

	/**
	 * Per-request cache of `canManageACL`, keyed by "folderId::uid::excludeAdmins".
	 *
	 * @var array<string, bool>
	 */
	private array $canManageACLCache = [];

	/** @var array<string, bool> $isSubAdminCache */
	private array $isSubAdminCache = [];

	/**
	 * Per-request cache of {@see getTeamFolderByCircleId()}, keyed by circle id.
	 * Cleared by every method that writes `group_folders` or `group_folders_groups`.
	 *
	 * @var array<string, ?FolderDefinition>
	 */
	private array $teamFolderByCircleCache = [];

	public function __construct(
		private readonly IDBConnection $connection,
		private readonly IGroupManager $groupManager,
		private readonly IMimeTypeLoader $mimeTypeLoader,
		private readonly LoggerInterface $logger,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly IConfig $config,
		private readonly IUserMappingManager $userMappingManager,
		private readonly FolderStorageManager $folderStorageManager,
		private readonly IAppConfig $appConfig,
	) {
	}

	/**
	 * @return array<int, FolderDefinitionWithMappings>
	 * @throws Exception
	 */
	public function getAllFolders(): array {
		$applicableMap = $this->getAllApplicable();
		$folderMappings = $this->getAllFolderMappings();

		$query = $this->connection->getQueryBuilder();

		$query->select('folder_id', 'mount_point', 'quota', 'acl', 'acl_default_no_permission', 'storage_id', 'root_id', 'options', 'managed_by')
			->from('group_folders', 'f');

		/** @var list<array{folder_id: int|string, mount_point: string, quota: int|string, acl: bool, acl_default_no_permission: bool, storage_id: int|string, root_id: int|string, options: string, managed_by: string}> $rows */
		$rows = $query->executeQuery()->fetchAll();

		$folderMap = [];
		foreach ($rows as $row) {
			$folder = $this->rowToFolder($row);
			$id = $folder->id;
			$folderMap[$id] = FolderDefinitionWithMappings::fromFolder(
				$folder,
				$applicableMap[$id] ?? [],
				$this->getManageAcl($folderMappings[$id] ?? []),
			);
		}

		return $folderMap;
	}

	private function selectWithFileCache(?IQueryBuilder $query = null): IQueryBuilder {
		if (!$query) {
			$query = $this->connection->getQueryBuilder();
		}

		$query->select(
			'f.folder_id',
			'mount_point',
			'quota',
			'acl',
			'acl_default_no_permission',
			'storage_id',
			'root_id',
			'options',
			'managed_by',
			'c.fileid',
			'c.storage',
			'c.path',
			'c.name',
			'c.mimetype',
			'c.mimepart',
			'c.size',
			'c.mtime',
			'c.storage_mtime',
			'c.etag',
			'c.encrypted',
			'c.parent',
		)
			->selectAlias('c.permissions', 'permissions')
			->from('group_folders', 'f')
			->innerJoin('f', 'filecache', 'c', $query->expr()->eq('c.fileid', 'f.root_id'));
		return $query;
	}

	/**
	 * @param 'all'|'group'|'team' $folderType
	 * @param string $search Case-insensitive substring matched against the folder name. "%" and "_" are matched literally.
	 * @return array<int, FolderWithMappingsAndCache>
	 * @throws Exception
	 */
	public function getAllFoldersWithSize(
		int $offset = 0,
		?int $limit = null,
		string $orderBy = 'mount_point',
		\SortDirection $order = \SortDirection::Ascending,
		?string $mountPoint = null,
		string $folderType = 'all',
		string $search = '',
	): array {
		$query = $this->selectWithFileCache();
		$query->setFirstResult($offset);
		$query->setMaxResults($limit);
		$this->applyFolderTypeFilter($query, $folderType);
		$this->applyMountPointSearch($query, $search);
		if ($orderBy === 'groups') {
			$query
				->leftJoin('f', 'group_folders_groups', 'g', $query->expr()->eq('f.folder_id', 'g.folder_id'))
				->groupBy('f.folder_id')
				->orderBy($query->func()->count('g.applicable_id'), $order);
		} else {
			$query->orderBy($orderBy, $order);
		}

		if ($mountPoint !== null) {
			$query->andWhere($query->expr()->eq('mount_point', $query->createNamedParameter($mountPoint)));
		}

		// Fallback in case two rows are the same after ordering by the $orderBy
		if ($orderBy !== 'mount_point') {
			$query->addOrderBy('mount_point', 'ASC');
		}

		/** @var list<array{folder_id: int|string, mount_point: string, quota: int|string, acl: bool, acl_default_no_permission: bool, storage_id: int|string, root_id: int|string, options: string, managed_by: string}> $rows */
		$rows = $query->executeQuery()->fetchAll();

		$folderIds = array_map(static fn (array $row): int => (int)$row['folder_id'], $rows);
		$applicableMap = $this->getAllApplicable($folderIds);
		$folderMappings = $this->getAllFolderMappings($folderIds);

		$folderMap = [];
		foreach ($rows as $row) {
			$folder = $this->rowToFolder($row);
			$id = $folder->id;
			$folderMap[$id] = FolderWithMappingsAndCache::fromFolderWithMapping(
				FolderDefinitionWithMappings::fromFolder(
					$folder,
					$applicableMap[$id] ?? [],
					$this->getManageAcl($folderMappings[$id] ?? []),
				),
				Cache::cacheEntryFromData($row, $this->mimeTypeLoader),
			);
		}

		return $folderMap;
	}

	/**
	 * @return array<int, FolderWithMappingsAndCache>
	 * @throws Exception
	 */
	public function getAllFoldersForUserWithSize(IUser $user): array {
		$groups = $this->groupManager->getUserGroupIds($user);

		$query = $this->selectWithFileCache();
		$query->innerJoin(
			'f',
			'group_folders_groups',
			'a',
			$query->expr()->eq('f.folder_id', 'a.folder_id'),
		)
			->selectAlias('a.permissions', 'group_permissions')
			->where($query->expr()->in('a.group_id', $query->createNamedParameter($groups, IQueryBuilder::PARAM_STR_ARRAY)));

		/** @var list<array{folder_id: int|string, mount_point: string, quota: int|string, acl: bool, acl_default_no_permission: bool, storage_id: int|string, root_id: int|string, options: string, managed_by: string, group_permissions: int|string}> $rows */
		$rows = $query->executeQuery()->fetchAll();

		$folderIds = array_map(static fn (array $row): int => (int)$row['folder_id'], $rows);
		$applicableMap = $this->getAllApplicable($folderIds);
		$folderMappings = $this->getAllFolderMappings($folderIds);

		$folderMap = [];
		foreach ($rows as $row) {
			$folder = $this->rowToFolder($row);
			$id = $folder->id;
			$folderMap[$id] = FolderWithMappingsAndCache::fromFolderWithMapping(
				FolderDefinitionWithMappings::fromFolder(
					$folder,
					$applicableMap[$id] ?? [],
					$this->getManageAcl($folderMappings[$id] ?? []),
				),
				Cache::cacheEntryFromData($row, $this->mimeTypeLoader),
			);
		}

		return $folderMap;
	}

	/**
	 * @param list<int> $folderIds
	 * @return array<int, list<InternalFolderMapping>>
	 * @throws Exception
	 */
	private function getAllFolderMappings(?array $folderIds = null): array {
		if ($folderIds === []) {
			return [];
		}

		$folderMap = [];
		$processRows = function (IQueryBuilder $query) use (&$folderMap): void {
			/** @var list<InternalFolderMapping> $rows */
			$rows = $query->executeQuery()->fetchAll();
			foreach ($rows as $row) {
				$id = $row['folder_id'];

				$folderMap[$id] ??= [];
				$folderMap[$id][] = $row;
			}
		};

		$query = $this->connection->getQueryBuilder();
		$query->select('*')
			->from('group_folders_manage', 'g');

		if ($folderIds === null) {
			$processRows($query);
		} else {
			$query->where($query->expr()->in('folder_id', $query->createParameter('chunk')));

			foreach (array_chunk($folderIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
				$query->setParameter('chunk', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
				$processRows($query);
			}
		}

		return $folderMap;
	}

	/**
	 * @return list<InternalFolderMapping>
	 * @throws Exception
	 */
	private function getFolderMappings(int $id): array {
		$query = $this->connection->getQueryBuilder();
		$query->select('*')
			->from('group_folders_manage')
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		/** @var list<InternalFolderMapping> $rows */
		$rows = $query->executeQuery()->fetchAll();
		return $rows;
	}

	/**
	 * @param InternalFolderMapping[] $mappings
	 * @return list<GroupFoldersAclManage>
	 */
	private function getManageAcl(array $mappings): array {
		return array_values(array_filter(array_map(function (array $entry): ?array {
			switch ($entry['mapping_type']) {
				case 'user':
					$user = Server::get(IUserManager::class)->get($entry['mapping_id']);
					if ($user === null) {
						return null;
					}

					return [
						'type' => 'user',
						'id' => $user->getUID(),
						'displayname' => $user->getDisplayName(),
					];
				case 'group':
					$group = $this->groupManager->get($entry['mapping_id']);
					if ($group === null) {
						return null;
					}

					return [
						'type' => 'group',
						'id' => $group->getGID(),
						'displayname' => $group->getDisplayName(),
					];
				case 'circle':
					$circle = $this->getCircle($entry['mapping_id']);
					if ($circle === null) {
						return null;
					}

					return [
						'type' => 'circle',
						'id' => $circle->getSingleId(),
						'displayname' => $circle->getDisplayName(),
					];
				default:
					return null;
			}
		}, $mappings)));
	}

	public function getFolder(int $id): ?FolderWithMappingsAndCache {
		$query = $this->selectWithFileCache();

		$query->where($query->expr()->eq('f.folder_id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		$result = $query->executeQuery();
		/** @var array{folder_id: int|string, mount_point: string, quota: int|string, acl: bool, acl_default_no_permission: bool, storage_id: int|string, root_id: int|string, options: string, managed_by: string}|false $row */
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			return null;
		}

		$applicableMap = $this->getAllApplicable([$id])[$id] ?? [];
		$folderMappings = $this->getFolderMappings($id);

		$folder = $this->rowToFolder($row);
		return FolderWithMappingsAndCache::fromFolderWithMapping(
			FolderDefinitionWithMappings::fromFolder(
				$folder,
				$applicableMap,
				$this->getManageAcl($folderMappings),
			),
			Cache::cacheEntryFromData($row, $this->mimeTypeLoader),
		);
	}

	/**
	 * Return just the ACL for the folder.
	 *
	 * @throws Exception
	 */
	public function getFolderAclEnabled(int $id): bool {
		$query = $this->connection->getQueryBuilder();
		$query->select('acl')
			->from('group_folders', 'f')
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$result = $query->executeQuery();
		/** @var array{acl: int|string} $row */
		$row = $result->fetch();
		$result->closeCursor();

		return $row['acl'] === 1;
	}

	public function getFolderByPath(string $path): int {
		/** @var Node $node */
		$node = Server::get(IRootFolder::class)->get($path);
		/** @var GroupMountPoint $mountPoint */
		$mountPoint = $node->getMountPoint();

		return $mountPoint->getFolderId();
	}

	/**
	 * @param list<int> $folderIds
	 * @return array<int, array<string, GroupFoldersApplicable>>
	 * @throws Exception
	 */
	private function getAllApplicable(?array $folderIds = null): array {
		if ($folderIds === []) {
			return [];
		}

		$queryHelper = $this->getCirclesManager()?->getQueryHelper();

		$applicableMap = [];
		$processQuery = function (IQueryBuilder $query) use ($queryHelper, &$applicableMap): void {
			/** @var list<array{folder_id: int|string, group_id: ?string, circle_id: ?string, permissions: int|string}> $rows */
			$rows = $query->executeQuery()->fetchAll();

			$groupDisplayNameCache = [];

			foreach ($rows as $row) {
				$id = (int)$row['folder_id'];
				$applicableMap[$id] ??= [];

				if (!$row['circle_id']) {
					$entityId = (string)$row['group_id'];

					$displayName = $groupDisplayNameCache[$entityId] ??= $this->groupManager->get($entityId)?->getDisplayName() ?? $entityId;

					$entry = [
						'displayName' => $displayName,
						'permissions' => (int)$row['permissions'],
						'type' => 'group',
					];
				} else {
					$entityId = (string)$row['circle_id'];
					try {
						$circle = $queryHelper?->extractCircle($row);
					} catch (CircleNotFoundException) {
						$circle = null;
					}

					$entry = [
						'displayName' => $circle?->getDisplayName() ?? $entityId,
						'permissions' => (int)$row['permissions'],
						'type' => 'circle',
					];
				}

				$applicableMap[$id][$entityId] = $entry;
			}
		};

		$query = $queryHelper?->getQueryBuilder() ?? $this->connection->getQueryBuilder();
		$query->select('g.folder_id', 'g.group_id', 'g.circle_id', 'g.permissions')
			->from('group_folders_groups', 'g');

		if ($folderIds === null) {
			$queryHelper?->addCircleDetails('g', 'circle_id');
			$processQuery($query);
		} else {
			$query->where($query->expr()->in('g.folder_id', $query->createParameter('chunk')));
			$queryHelper?->addCircleDetails('g', 'circle_id');

			foreach (array_chunk($folderIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
				$query->setParameter('chunk', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
				$processQuery($query);
			}
		}

		return $applicableMap;
	}

	/**
	 * @return list<GroupFoldersGroup>
	 * @throws Exception
	 */
	private function getGroups(int $id): array {
		$groups = $this->getAllApplicable([$id])[$id] ?? [];
		$groups = array_map($this->groupManager->get(...), array_keys($groups));

		return array_map(fn (IGroup $group): array => [
			'gid' => $group->getGID(),
			'displayname' => $group->getDisplayName(),
		], array_values(array_filter($groups)));
	}

	/**
	 * @return list<GroupFoldersCircle>
	 * @throws Exception
	 */
	private function getCircles(int $id): array {
		$circles = $this->getAllApplicable([$id])[$id] ?? [];
		$circles = array_map($this->getCircle(...), array_keys($circles));

		// get nested teams
		$nested = [];
		foreach ($circles as $circle) {
			try {
				$inherited = $circle?->getInheritedMembers(true) ?? [];
			} catch (\Exception $e) {
				$this->logger->notice('could not get nested teams', ['exception' => $e]);
				continue;
			}
			foreach ($inherited as $entry) {
				if ($entry->getUserType() === Member::TYPE_CIRCLE) {
					$nested[] = $entry->getBasedOn();
				}
			}
		}

		return array_map(fn (Circle $circle): array => [
			'sid' => $circle->getSingleId(),
			'displayname' => $circle->getDisplayName(),
		], array_values(array_filter(array_merge($circles, $nested))));
	}

	/**
	 * Check if the user is able to configure the advanced folder permissions. This
	 * is the case if the user is an admin, has admin permissions for the group folder
	 * app or is member of a group that can manage permissions for the specific folder.
	 *
	 * @throws Exception
	 */
	public function canManageACL(int $folderId, IUser $user, bool $excludeAdmins = false): bool {
		$cacheKey = $folderId . '::' . $user->getUID() . '::' . ($excludeAdmins ? '1' : '0');
		if (isset($this->canManageACLCache[$cacheKey])) {
			return $this->canManageACLCache[$cacheKey];
		}

		return $this->canManageACLCache[$cacheKey] = $this->computeCanManageACL($folderId, $user, $excludeAdmins);
	}

	private function computeCanManageACL(int $folderId, IUser $user, bool $excludeAdmins): bool {
		$userId = $user->getUID();
		if (!$excludeAdmins && $this->groupManager->isAdmin($userId)) {
			return true;
		}

		// Call private server api
		if (!$excludeAdmins && class_exists(\OC\Settings\AuthorizedGroupMapper::class)) {
			if (!isset($this->isSubAdminCache[$userId])) {
				$authorizedGroupMapper = Server::get(\OC\Settings\AuthorizedGroupMapper::class);
				$settingClasses = $authorizedGroupMapper->findAllClassesForUser($user);
				$this->isSubAdminCache[$userId] = in_array(\OCA\GroupFolders\Settings\Admin::class, $settingClasses, true);
			}

			if ($this->isSubAdminCache[$userId]) {
				return true;
			}
		}

		$managerMappings = $this->getManagerMappings($folderId);
		return $this->userMappingManager->userInMappings($user, $managerMappings);
	}

	public function mountPointExists(string $mountPoint): bool {
		$query = $this->connection->getQueryBuilder();

		$query->select($query->func()->count('*'))
			->from('group_folders')
			->where($query->expr()->eq('mount_point', $query->createNamedParameter($mountPoint)))
			->setMaxResults(1);

		$result = $query->executeQuery();
		/** @var int|string $count */
		$count = $result->fetchOne();
		$result->closeCursor();

		return ((int)$count) > 0;
	}

	/**
	 * @return IUserMapping[]
	 */
	private function getManagerMappings(int $folderId): array {
		$query = $this->connection->getQueryBuilder();

		$query->select('mapping_type', 'mapping_id')
			->from('group_folders_manage')
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
		$managerMappings = [];

		/** @var list<array{mapping_type: 'user'|'group'|'circle', mapping_id: string}> $rows */
		$rows = $query->executeQuery()->fetchAll();
		foreach ($rows as $manageRule) {
			$managerMappings[] = new UserMapping($manageRule['mapping_type'], $manageRule['mapping_id']);
		}

		return $managerMappings;
	}

	/**
	 * @return list<GroupFoldersGroup>
	 * @throws Exception
	 */
	public function searchGroups(int $id, string $search = ''): array {
		$groups = $this->getGroups($id);
		if ($search === '') {
			return $groups;
		}

		return array_values(array_filter($groups, fn (array $group): bool => (stripos((string)$group['gid'], $search) !== false) || (stripos((string)$group['displayname'], $search) !== false)));
	}

	/**
	 * @return list<GroupFoldersCircle>
	 * @throws Exception
	 */
	public function searchCircles(int $id, string $search = ''): array {
		$circles = $this->getCircles($id);
		if ($search === '') {
			return $circles;
		}

		return array_values(array_filter($circles, fn (array $circle): bool => (stripos((string)$circle['displayname'], $search) !== false)));
	}

	/**
	 * @return list<GroupFoldersUser>
	 * @throws Exception
	 */
	public function searchUsers(int $id, string $search = '', int $limit = 10, int $offset = 0): array {
		$groups = $this->getGroups($id);
		$users = [];
		foreach ($groups as $groupArray) {
			$group = $this->groupManager->get($groupArray['gid']);
			if ($group) {
				$foundUsers = $this->groupManager->displayNamesInGroup($group->getGID(), $search, $limit, $offset);
				foreach ($foundUsers as $uid => $displayName) {
					if (!isset($users[$uid])) {
						$users[$uid] = [
							'uid' => $uid,
							'displayname' => $displayName,
						];
					}
				}
			}
		}

		foreach ($this->getCircles($id) as $circleData) {
			$circle = $this->getCircle($circleData['sid']);
			if ($circle === null) {
				continue;
			}

			foreach ($circle->getInheritedMembers(false) as $member) {
				if ($member->getUserType() !== Member::TYPE_USER) {
					continue;
				}

				$uid = $member->getUserId();
				if (!isset($users[$uid])) {
					$users[$uid] = [
						'uid' => $uid,
						'displayname' => $member->getDisplayName(),
					];
				}
			}
		}

		return array_values($users);
	}

	/**
	 * @param array{folder_id?: int|string, options?: string} $row
	 * @return array{separate-storage?: bool}
	 */
	private function getFolderOptions(array $row): array {
		if (!isset($row['options'])) {
			return [];
		}

		try {
			$options = json_decode($row['options'], true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			$this->logger->warning('Error while decoding the folder options', ['exception' => $e, 'folder_id' => $row['folder_id'] ?? 'unknown']);
			return [];
		}

		if (!is_array($options)) {
			return [];
		}

		/** @var array{separate-storage?: bool} $options */
		return $options;
	}

	/**
	 * @param array{folder_id: int|string, mount_point: string, quota: int|string, acl: bool, acl_default_no_permission: bool, storage_id: int|string, root_id: int|string, options?: string, managed_by?: string} $row
	 */
	private function rowToFolder(array $row): FolderDefinition {
		return new FolderDefinition(
			(int)$row['folder_id'],
			(string)$row['mount_point'],
			$this->getRealQuota((int)$row['quota']),
			(bool)$row['acl'],
			(bool)$row['acl_default_no_permission'],
			(int)$row['storage_id'],
			(int)$row['root_id'],
			$this->getFolderOptions($row),
			$row['managed_by'] ?? FolderDefinition::MANAGED_BY_GROUPFOLDERS,
		);
	}

	/**
	 * @param string[] $groupIds
	 * @param list<string> $paths
	 * @return list<FolderDefinitionWithPermissions>
	 * @throws Exception
	 */
	public function getFoldersForGroups(array $groupIds, ?int $folderId = null, ?array $paths = null): array {
		if (count($groupIds) === 0) {
			return [];
		}
		$query = $this->selectWithFileCache();

		$query->innerJoin(
			'f',
			'group_folders_groups',
			'a',
			$query->expr()->eq('f.folder_id', 'a.folder_id'),
		)
			->selectAlias('a.permissions', 'group_permissions')
			->where($query->expr()->in('a.group_id', $query->createParameter('groupIds')));

		if ($folderId !== null) {
			$query->andWhere($query->expr()->eq('f.folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
		}

		if ($paths !== null) {
			$query->andWhere($query->expr()->in('f.mount_point', $query->createParameter('path')));
		}

		// add chunking because Oracle can't deal with more than 1000 values in an expression list for in queries.
		$result = [];

		foreach (array_chunk($groupIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$query->setParameter('groupIds', $chunk, IQueryBuilder::PARAM_STR_ARRAY);

			if ($paths === null) {
				/** @var list<array{folder_id: int|string, mount_point: string, quota: int|string, acl: bool, acl_default_no_permission: bool, storage_id: int|string, root_id: int|string, options: string, managed_by: string, group_permissions: int|string}> $result */
				$result = array_merge($result, $query->executeQuery()->fetchAll());
				continue;
			}

			// When paths are set, we need to chunk these as well
			foreach (array_chunk($paths, IQueryBuilder::MAX_IN_PARAMETERS) as $pathChunk) {
				$query->setParameter('path', $pathChunk, IQueryBuilder::PARAM_STR_ARRAY);
				/** @var list<array{folder_id: int|string, mount_point: string, quota: int|string, acl: bool, acl_default_no_permission: bool, storage_id: int|string, root_id: int|string, options: string, managed_by: string, group_permissions: int|string}> $result */
				$result = array_merge($result, $query->executeQuery()->fetchAll());
			}
		}

		return array_map(function (array $row): FolderDefinitionWithPermissions {
			$folder = $this->rowToFolder($row);
			return FolderDefinitionWithPermissions::fromFolder(
				$folder,
				Cache::cacheEntryFromData($row, $this->mimeTypeLoader),
				(int)$row['group_permissions']
			);
		}, $result);
	}

	/**
	 * @throws \InvalidArgumentException
	 * @throws Exception
	 */
	public function hasFolderForGroup(string $groupId): bool {
		if ($groupId === '') {
			throw new \InvalidArgumentException('groupId cannot be empty');
		}

		$query = $this->connection->getQueryBuilder();

		$query->select($query->func()->count('*'))
			->from('group_folders_groups')
			->where($query->expr()->eq('group_id', $query->createNamedParameter($groupId)));

		$result = $query->executeQuery();
		/** @var int $count */
		$count = $result->fetchOne();
		$result->closeCursor();

		return ($count) > 0;
	}

	/**
	 * @throws \InvalidArgumentException
	 * @throws Exception
	 */
	public function hasFolderForCircle(string $circleId): bool {
		if ($circleId === '') {
			throw new \InvalidArgumentException('circleId cannot be empty');
		}

		$query = $this->connection->getQueryBuilder();

		$query->select($query->func()->count('*'))
			->from('group_folders_groups')
			->where($query->expr()->eq('circle_id', $query->createNamedParameter($circleId)));

		$result = $query->executeQuery();
		/** @var int $count */
		$count = $result->fetchOne();
		$result->closeCursor();

		return ($count) > 0;
	}

	/**
	 * Return all group folders directly assigned to or owned by a circle.
	 *
	 * @return list<FolderDefinition>
	 * @throws Exception
	 */
	public function getFoldersForCircle(string $circleId): array {
		if ($circleId === '') {
			throw new \InvalidArgumentException('circleId cannot be empty');
		}

		$query = $this->connection->getQueryBuilder();
		$query->select('f.folder_id', 'f.mount_point', 'f.quota', 'f.acl', 'f.acl_default_no_permission', 'f.storage_id', 'f.root_id', 'f.options', 'f.managed_by')
			->from('group_folders', 'f')
			->innerJoin('f', 'group_folders_groups', 'g', $query->expr()->eq('f.folder_id', 'g.folder_id'))
			->where($query->expr()->eq('g.circle_id', $query->createNamedParameter($circleId)));

		/** @var list<array{folder_id: int|string, mount_point: string, quota: int|string, acl: bool, acl_default_no_permission: bool, storage_id: int|string, root_id: int|string, options: string, managed_by: string}> $rows */
		$rows = $query->executeQuery()->fetchAll();

		return array_map($this->rowToFolder(...), $rows);
	}

	/**
	 * @param list<string> $paths
	 * @return list<FolderDefinitionWithPermissions>
	 * @throws Exception
	 */
	public function getFoldersFromCircleMemberships(IUser $user, ?int $folderId = null, ?array $paths = null): array {
		$circlesManager = $this->getCirclesManager();
		if ($circlesManager === null) {
			return [];
		}

		try {
			$federatedUser = $circlesManager->getLocalFederatedUser($user->getUID());
		} catch (\Exception) {
			return [];
		}

		$queryHelper = $circlesManager->getQueryHelper();
		$query = $this->selectWithFileCache($queryHelper->getQueryBuilder());

		$query->innerJoin(
			'f',
			'group_folders_groups',
			'a',
			$query->expr()->eq('f.folder_id', 'a.folder_id'),
		)
			->selectAlias('a.permissions', 'group_permissions')
			->where($query->expr()->neq('a.circle_id', $query->createNamedParameter('')));

		if ($folderId !== null) {
			$query->andWhere($query->expr()->eq('f.folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
		}

		$queryHelper->limitToMemberships('a', 'circle_id', $federatedUser);

		// add chunking because Oracle can't deal with more than 1000 values in an expression list for in queries.
		$result = [];

		if ($paths !== null) {
			$query->andWhere($query->expr()->in('f.mount_point', $query->createParameter('path')));

			// When paths are set, we need to chunk these as well
			foreach (array_chunk($paths, 1000) as $pathChunk) {
				$query->setParameter('path', $pathChunk, IQueryBuilder::PARAM_STR_ARRAY);
				/** @var list<array{folder_id: int|string, mount_point: string, quota: int|string, acl: bool, acl_default_no_permission: bool, storage_id: int|string, root_id: int|string, options: string, managed_by: string, group_permissions: int|string}> $result */
				$result = array_merge($result, $query->executeQuery()->fetchAll());
			}
		} else {
			/** @var list<array{folder_id: int|string, mount_point: string, quota: int|string, acl: bool, acl_default_no_permission: bool, storage_id: int|string, root_id: int|string, options: string, managed_by: string, group_permissions: int|string}> $result */
			$result = $query->executeQuery()->fetchAll();
		}

		return array_map(function (array $row): FolderDefinitionWithPermissions {
			$folder = $this->rowToFolder($row);
			return FolderDefinitionWithPermissions::fromFolder(
				$folder,
				Cache::cacheEntryFromData($row, $this->mimeTypeLoader),
				(int)$row['group_permissions']
			);
		}, $result);
	}

	public function trimMountpoint(string $mountpoint): string {
		// Remove whitespace
		$mountpoint = trim($mountpoint);

		$mountpoint = FileSystem::normalizePath($mountpoint);

		// Used to mount a group folder at the user's home.
		if ($mountpoint === '/') {
			return $mountpoint;
		}

		// Remove leading slash
		$mountpoint = substr($mountpoint, 1);

		if (str_contains($mountpoint, '..')) {
			throw new OCSBadRequestException('Mount point cannot contain ".."');
		}

		// Check if the new mountpoint is valid
		if ($mountpoint === '') {
			throw new OCSBadRequestException('Mount point cannot be empty');
		}

		return $mountpoint;
	}

	/**
	 * @param array{separate-storage?: bool} $options
	 * @throws Exception
	 */
	public function createFolder(string $mountPoint, array $options = [], bool $aclDefaultNoPermission = false): int {
		$mountPoint = $this->trimMountpoint($mountPoint);
		$query = $this->connection->getQueryBuilder();
		$seperateStorage = true;

		$query->insert('group_folders')
			->values([
				'mount_point' => $query->createNamedParameter($mountPoint),
				'quota' => self::SPACE_DEFAULT,
				'acl_default_no_permission' => $query->createNamedParameter($aclDefaultNoPermission, IQueryBuilder::PARAM_BOOL),
				'managed_by' => $query->createNamedParameter(FolderDefinition::MANAGED_BY_GROUPFOLDERS),
				'options' => $query->createNamedParameter(json_encode([
					'separate-storage' => $seperateStorage,
				]))
			]);
		$query->executeStatement();
		$id = $query->getLastInsertId();

		['storage_id' => $storageId, 'root_id' => $rootId] = $this->folderStorageManager->initRootAndStorageForFolder($id, $seperateStorage, $options);
		$query->update('group_folders')
			->set('root_id', $query->createNamedParameter($rootId))
			->set('storage_id', $query->createNamedParameter($storageId))
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($id)));
		$query->executeStatement();

		$this->eventDispatcher->dispatchTyped(Operation::FolderCreated->event('A new groupfolder "%s" was created with id %d', ['mountPoint' => $mountPoint, 'folderId' => $id]));

		$this->updateOverwriteHomeFolders();

		return $id;
	}

	/**
	 * @throws Exception
	 */
	public function addApplicableGroup(int $folderId, string $groupId): void {
		$this->assertNotTeamFolder($folderId, 'sharing');

		$query = $this->connection->getQueryBuilder();

		if ($this->isACircle($groupId)) {
			$circleId = $groupId;
			$groupId = '';
		}

		$query->insert('group_folders_groups')
			->values([
				'folder_id' => $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT),
				'group_id' => $query->createNamedParameter($groupId),
				'circle_id' => $query->createNamedParameter($circleId ?? ''),
				'permissions' => $query->createNamedParameter(Constants::PERMISSION_ALL),
			]);
		$query->executeStatement();
		$this->teamFolderByCircleCache = [];

		$this->eventDispatcher->dispatchTyped(Operation::GroupAccessGranted->event('The group "%s" was given access to the groupfolder with id %d', ['groupId' => $groupId, 'folderId' => $folderId]));
	}

	/**
	 * @throws Exception
	 */
	public function removeApplicableGroup(int $folderId, string $groupId): void {
		// Removing the owning team's access would orphan the team folder from
		// its team. Block it; the folder must be unlinked from its team first
		// (which resets managed_by and then removes the applicable group).
		if ($this->isSoleMappingOfTeamFolder($folderId, $groupId)) {
			throw new Exception(
				'This team folder belongs to this team and its access cannot be removed independently; '
				. 'unlink the team folder from the team first',
			);
		}

		$query = $this->connection->getQueryBuilder();

		$query->delete('group_folders_groups')
			->where(
				$query->expr()->eq(
					'folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT),
				),
			)
			->andWhere(
				$query->expr()->orX(
					$query->expr()->eq('group_id', $query->createNamedParameter($groupId)),
					$query->expr()->eq('circle_id', $query->createNamedParameter($groupId)),
				),
			);
		$query->executeStatement();
		$this->teamFolderByCircleCache = [];

		$this->eventDispatcher->dispatchTyped(Operation::GroupAccessRevoked->event('The group "%s" was revoked access to the groupfolder with id %d', ['groupId' => $groupId, 'folderId' => $folderId]));
	}

	/**
	 * @throws Exception
	 */
	public function setGroupPermissions(int $folderId, string $groupId, int $permissions): void {
		// The owning team's permissions on a team folder are fixed; they must
		// not be lowered or removed independently of the team folder link.
		if ($this->isSoleMappingOfTeamFolder($folderId, $groupId)) {
			throw new Exception(
				'This team folder belongs to this team and its permissions cannot be changed independently; '
				. 'unlink the team folder from the team first',
			);
		}

		$query = $this->connection->getQueryBuilder();

		$query->update('group_folders_groups')
			->set('permissions', $query->createNamedParameter($permissions, IQueryBuilder::PARAM_INT))
			->where(
				$query->expr()->eq(
					'folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT),
				),
			)
			->andWhere(
				$query->expr()->orX(
					$query->expr()->eq('group_id', $query->createNamedParameter($groupId)),
					$query->expr()->eq('circle_id', $query->createNamedParameter($groupId)),
				),
			);

		$query->executeStatement();

		$this->eventDispatcher->dispatchTyped(Operation::GroupPermissionsUpdated->event('The permissions of group "%s" to the groupfolder with id %d was set to %d', ['groupId' => $groupId, 'folderId' => $folderId, 'permissions' => $permissions]));
	}

	/**
	 * @throws Exception
	 */
	public function setManageACL(int $folderId, string $type, string $id, bool $manageAcl): void {
		$this->assertNotTeamFolder($folderId, 'ACL management');

		$query = $this->connection->getQueryBuilder();

		if ($manageAcl === true) {
			$query->insert('group_folders_manage')
				->values([
					'folder_id' => $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT),
					'mapping_type' => $query->createNamedParameter($type),
					'mapping_id' => $query->createNamedParameter($id),
				]);
		} else {
			$query->delete('group_folders_manage')
				->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)))
				->andWhere($query->expr()->eq('mapping_type', $query->createNamedParameter($type)))
				->andWhere($query->expr()->eq('mapping_id', $query->createNamedParameter($id)));
		}

		$query->executeStatement();

		$this->invalidateFolderAclCache($folderId);

		$operation = $manageAcl ? Operation::AclManagerAdded : Operation::AclManagerRemoved;
		$this->eventDispatcher->dispatchTyped($operation->event('The %s "%s" was %s acl management rights to the groupfolder with id %d', [
			'mappingType' => $type,
			'mappingId' => $id,
			'action' => $manageAcl ? 'given' : 'revoked',
			'folderId' => $folderId,
		]));
	}

	/**
	 * @throws Exception
	 */
	public function removeFolder(int $folderId): void {
		// Prevent deletion of team folders (folders that belong to a team).
		// The owning app is responsible for unlinking the team folder from its team
		// before deleting it.
		$folder = $this->getFolder($folderId);
		if ($folder !== null && $folder->isTeamFolder()) {
			throw new Exception('This team folder belongs to a team and cannot be deleted directly; unlink it from its team first');
		}

		$this->connection->beginTransaction();
		try {
			$query = $this->connection->getQueryBuilder();
			$query->delete('group_folders_manage')
				->where(
					$query->expr()->eq(
						'folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT),
					),
				);
			$query->executeStatement();

			$query = $this->connection->getQueryBuilder();
			$query->delete('group_folders_groups')
				->where(
					$query->expr()->eq(
						'folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT),
					),
				);
			$query->executeStatement();

			$query = $this->connection->getQueryBuilder();
			$query->delete('group_folders')
				->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
			$query->executeStatement();

			$this->connection->commit();

			$this->invalidateFolderAclCache($folderId);
			$this->teamFolderByCircleCache = [];

			$this->eventDispatcher->dispatchTyped(Operation::FolderDeleted->event('The groupfolder with id %d was removed', ['folderId' => $folderId]));

			$this->updateOverwriteHomeFolders();
		} catch (Exception $e) {
			$this->connection->rollBack();
			$this->logger->error('Error while removing groupfolder', ['exception' => $e]);
		}
	}

	/**
	 * @throws Exception
	 */
	public function setFolderQuota(int $folderId, int $quota): void {
		$query = $this->connection->getQueryBuilder();

		$query->update('group_folders')
			->set('quota', $query->createNamedParameter($quota))
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId)));
		$query->executeStatement();
		$this->teamFolderByCircleCache = [];

		$this->eventDispatcher->dispatchTyped(Operation::QuotaUpdated->event('The quota for groupfolder with id %d was set to %d bytes', ['folderId' => $folderId, 'quota' => $quota]));
	}

	/**
	 * Update the JSON-encoded options of a folder.
	 *
	 * @param int $folderId
	 * @param array{separate-storage?: bool} $options
	 * @throws Exception
	 */
	public function setFolderOptions(int $folderId, array $options): void {
		$query = $this->connection->getQueryBuilder();
		$query->update('group_folders')
			->set('options', $query->createNamedParameter(json_encode($options, JSON_THROW_ON_ERROR)))
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
		$query->executeStatement();
		$this->teamFolderByCircleCache = [];

		$this->eventDispatcher->dispatchTyped(Operation::FolderOptionsUpdated->event('The options for groupfolder with id %d were updated', ['folderId' => $folderId]));
	}

	/**
	 * @throws Exception
	 */
	public function renameFolder(int $folderId, string $newMountPoint): void {
		// Prevent renaming of team folders (folders that belong to a team).
		$folder = $this->getFolder($folderId);
		if ($folder !== null && $folder->isTeamFolder()) {
			throw new Exception('This team folder belongs to a team and cannot be renamed; unlink it from its team first');
		}

		$query = $this->connection->getQueryBuilder();

		$query->update('group_folders')
			->set('mount_point', $query->createNamedParameter($newMountPoint))
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
		$query->executeStatement();
		$this->teamFolderByCircleCache = [];

		$this->eventDispatcher->dispatchTyped(Operation::FolderRenamed->event('The groupfolder with id %d was renamed to "%s"', ['folderId' => $folderId, 'mountPoint' => $newMountPoint]));

		$this->updateOverwriteHomeFolders();
	}

	/**
	 * @throws Exception
	 */
	public function deleteGroup(string $groupId): void {
		$query = $this->connection->getQueryBuilder();

		$query->delete('group_folders_groups')
			->where($query->expr()->eq('group_id', $query->createNamedParameter($groupId)));
		$query->executeStatement();

		$query = $this->connection->getQueryBuilder();
		$query->delete('group_folders_manage')
			->where($query->expr()->eq('mapping_id', $query->createNamedParameter($groupId)))
			->andWhere($query->expr()->eq('mapping_type', $query->createNamedParameter('group')));
		$query->executeStatement();

		$query = $this->connection->getQueryBuilder();
		$query->delete('group_folders_acl')
			->where($query->expr()->eq('mapping_id', $query->createNamedParameter($groupId)))
			->andWhere($query->expr()->eq('mapping_type', $query->createNamedParameter('group')));
		$query->executeStatement();

		// group_folders_manage rows were removed, so canManageACL results may change
		$this->canManageACLCache = [];
	}

	/**
	 * @throws Exception
	 */
	public function deleteUser(string $userId): void {
		$query = $this->connection->getQueryBuilder();
		$query->delete('group_folders_manage')
			->where($query->expr()->eq('mapping_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->eq('mapping_type', $query->createNamedParameter('user')));
		$query->executeStatement();

		$query = $this->connection->getQueryBuilder();
		$query->delete('group_folders_acl')
			->where($query->expr()->eq('mapping_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->eq('mapping_type', $query->createNamedParameter('user')));
		$query->executeStatement();

		// group_folders_manage rows were removed, so canManageACL results may change
		$this->canManageACLCache = [];
	}

	/**
	 * @throws Exception
	 */
	public function deleteCircle(string $circleId): void {
		$teamFolderIds = $this->getFolderIdsByTeamCircleId($circleId);

		$query = $this->connection->getQueryBuilder();
		$query->delete('group_folders_groups')
			->where($query->expr()->eq('circle_id', $query->createNamedParameter($circleId)));
		if ($teamFolderIds !== []) {
			$query->andWhere($query->expr()->notIn('folder_id', $query->createNamedParameter($teamFolderIds, IQueryBuilder::PARAM_INT_ARRAY)));
		}
		$query->executeStatement();
		$this->teamFolderByCircleCache = [];

		$query = $this->connection->getQueryBuilder();
		$query->delete('group_folders_acl')
			->where($query->expr()->eq('mapping_id', $query->createNamedParameter($circleId)))
			->andWhere($query->expr()->eq('mapping_type', $query->createNamedParameter('circle')));
		$query->executeStatement();
	}

	/**
	 * Look up the team folders owned by the given team (circle single id).
	 *
	 * A team folder is a folder managed by teams (`managed_by`) whose only
	 * applicable mapping is the owning team. The ownership is therefore
	 * derived from `group_folders_groups.circle_id`, restricted to folders
	 * flagged as managed by teams, so regular group folders that were merely
	 * shared with a team are never matched.
	 *
	 * @return list<int> The folder ids, ordered ascending.
	 * @throws Exception
	 */
	public function getFolderIdsByTeamCircleId(string $circleId): array {
		if ($circleId === '') {
			return [];
		}

		$query = $this->connection->getQueryBuilder();
		$query->select('f.folder_id')
			->from('group_folders', 'f')
			->innerJoin('f', 'group_folders_groups', 'g', $query->expr()->eq('f.folder_id', 'g.folder_id'))
			->where($query->expr()->eq('f.managed_by', $query->createNamedParameter(FolderDefinition::MANAGED_BY_TEAMS)))
			->andWhere($query->expr()->eq('g.circle_id', $query->createNamedParameter($circleId)))
			->orderBy('f.folder_id', 'ASC');
		$result = $query->executeQuery();
		$folderIds = [];
		while (($folderId = $result->fetchOne()) !== false) {
			if (is_numeric($folderId)) {
				$folderIds[] = (int)$folderId;
			}
		}
		$result->closeCursor();

		return $folderIds;
	}

	/**
	 * Look up the first team folder that belongs to the given team.
	 *
	 * @return int|null The folder id, or null if no folder belongs to this team.
	 * @throws Exception
	 */
	public function getFolderIdByTeamCircleId(string $circleId): ?int {
		return $this->getFolderIdsByTeamCircleId($circleId)[0] ?? null;
	}

	/**
	 * Look up the first team folder that belongs to the given team with a
	 * single query and without touching the file cache or storage. The result
	 * is cached for the rest of the request.
	 *
	 * @throws Exception
	 */
	public function getTeamFolderByCircleId(string $circleId): ?FolderDefinition {
		if ($circleId === '') {
			return null;
		}
		if (array_key_exists($circleId, $this->teamFolderByCircleCache)) {
			return $this->teamFolderByCircleCache[$circleId];
		}

		$query = $this->connection->getQueryBuilder();
		$query->select('f.folder_id', 'f.mount_point', 'f.quota', 'f.acl', 'f.acl_default_no_permission', 'f.storage_id', 'f.root_id', 'f.options', 'f.managed_by')
			->from('group_folders', 'f')
			->innerJoin('f', 'group_folders_groups', 'g', $query->expr()->eq('f.folder_id', 'g.folder_id'))
			->where($query->expr()->eq('f.managed_by', $query->createNamedParameter(FolderDefinition::MANAGED_BY_TEAMS)))
			->andWhere($query->expr()->eq('g.circle_id', $query->createNamedParameter($circleId)))
			->orderBy('f.folder_id', 'ASC')
			->setMaxResults(1);
		$result = $query->executeQuery();
		/** @var array{folder_id: int|string, mount_point: string, quota: int|string, acl: bool, acl_default_no_permission: bool, storage_id: int|string, root_id: int|string, options: string, managed_by: string}|false $row */
		$row = $result->fetch();
		$result->closeCursor();

		return $this->teamFolderByCircleCache[$circleId] = $row === false ? null : $this->rowToFolder($row);
	}

	/**
	 * @return list<FolderDefinition>
	 * @throws Exception
	 */
	public function getTeamFolders(): array {
		$query = $this->connection->getQueryBuilder();
		$query->select('folder_id', 'mount_point', 'quota', 'acl', 'acl_default_no_permission', 'storage_id', 'root_id', 'options', 'managed_by')
			->from('group_folders')
			->where($query->expr()->eq('managed_by', $query->createNamedParameter(FolderDefinition::MANAGED_BY_TEAMS)))
			->orderBy('folder_id', 'ASC');

		$result = $query->executeQuery();
		/** @var list<array{folder_id: int|string, mount_point: string, quota: int|string, acl: bool, acl_default_no_permission: bool, storage_id: int|string, root_id: int|string, options: string, managed_by: string}> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map($this->rowToFolder(...), $rows);
	}

	/**
	 * Flag a folder as a team folder by setting `managed_by` to teams. The
	 * owning team is the folder's applicable mapping, which must be added
	 * beforehand.
	 *
	 * @throws Exception
	 */
	public function markAsTeamFolder(int $folderId): void {
		$this->setManagedBy($folderId, FolderDefinition::MANAGED_BY_TEAMS);
	}

	/**
	 * Turn a team folder back into a regular group folder by setting
	 * `managed_by` to groupfolders.
	 *
	 * @throws Exception
	 */
	public function markAsGroupFolder(int $folderId): void {
		$this->setManagedBy($folderId, FolderDefinition::MANAGED_BY_GROUPFOLDERS);
	}

	/**
	 * @throws Exception
	 */
	private function setManagedBy(int $folderId, string $managedBy): void {
		$query = $this->connection->getQueryBuilder();
		$query->update('group_folders')
			->set('managed_by', $query->createNamedParameter($managedBy))
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
		$query->executeStatement();
		$this->teamFolderByCircleCache = [];
	}

	/**
	 * Whether the folder is assigned exclusively to the given circle. A folder
	 * must have precisely one applicable mapping, and that mapping must be the
	 * target team; group mappings and additional teams make it ineligible.
	 *
	 * @throws Exception
	 */
	public function isExclusivelyAssignedToCircle(int $folderId, string $circleId): bool {
		if ($circleId === '') {
			return false;
		}

		$query = $this->connection->getQueryBuilder();
		$query->select('group_id', 'circle_id')
			->from('group_folders_groups')
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
		/** @var list<array{group_id: ?string, circle_id: ?string}> $rows */
		$rows = $query->executeQuery()->fetchAll();

		return count($rows) === 1
			&& ($rows[0]['group_id'] ?? '') === ''
			&& ($rows[0]['circle_id'] ?? '') === $circleId;
	}

	/**
	 * Reject a mutation that would change the sharing, rights, or ownership of
	 * a folder that belongs to a team.
	 *
	 * Team folders are meant to host the team-specific apps and data of their
	 * owning team: they must not be shared with other teams/groups, have their
	 * permissions or ACL management changed, or have their quota altered
	 * independently of the team folder policy. The owning team's access can
	 * only be removed by unlinking the folder from its team first (which
	 * resets `managed_by` to groupfolders).
	 *
	 * Uses a lightweight query on `managed_by` instead of {@see getFolder()}
	 * so the guard works even when the folder's filecache row is incomplete
	 * (e.g. during tests or before storage initialization).
	 *
	 * @param int $folderId The folder being mutated.
	 * @param string $operation Human-readable description of the blocked
	 *                          operation, used in the exception message.
	 * @throws Exception When the folder belongs to a team.
	 */
	private function assertNotTeamFolder(int $folderId, string $operation): void {
		if ($this->isTeamFolder($folderId)) {
			throw new Exception(
				'This team folder belongs to a team and its ' . $operation
				. ' cannot be changed independently; unlink it from its team first',
			);
		}
	}

	/**
	 * Whether the folder is managed by teams.
	 *
	 * Lighter than {@see getFolder()} (no filecache join), used by the
	 * team folder guards. Returns false if the folder does not exist.
	 *
	 * @throws Exception
	 */
	private function isTeamFolder(int $folderId): bool {
		$query = $this->connection->getQueryBuilder();
		$query->select('managed_by')
			->from('group_folders')
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
		$result = $query->executeQuery();
		$managedBy = $result->fetchOne();
		$result->closeCursor();

		return $managedBy === FolderDefinition::MANAGED_BY_TEAMS;
	}

	/**
	 * Whether the folder is a team folder and the given group or team is its
	 * only applicable mapping, i.e. the owning team.
	 *
	 * @throws Exception
	 */
	private function isSoleMappingOfTeamFolder(int $folderId, string $groupId): bool {
		if (!$this->isTeamFolder($folderId)) {
			return false;
		}

		$query = $this->connection->getQueryBuilder();
		$query->select('group_id', 'circle_id')
			->from('group_folders_groups')
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
		$rows = $query->executeQuery()->fetchAll();

		foreach ($rows as $row) {
			$mappingId = ($row['circle_id'] ?? '') !== '' ? $row['circle_id'] : ($row['group_id'] ?? '');
			if ($mappingId !== $groupId) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @throws Exception
	 */
	public function setFolderACL(int $folderId, bool $acl): void {
		$this->assertNotTeamFolder($folderId, 'advanced permissions');

		$query = $this->connection->getQueryBuilder();

		$query->update('group_folders')
			->set('acl', $query->createNamedParameter((int)$acl, IQueryBuilder::PARAM_INT))
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId)));
		$query->executeStatement();
		$this->teamFolderByCircleCache = [];

		if ($acl === false) {
			$query = $this->connection->getQueryBuilder();
			$query->delete('group_folders_manage')
				->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId)));
			$query->executeStatement();
		}

		$this->invalidateFolderAclCache($folderId);

		$operation = $acl ? Operation::AclEnabled : Operation::AclDisabled;
		$this->eventDispatcher->dispatchTyped($operation->event('Advanced permissions for the groupfolder with id %d was %s', [
			'folderId' => $folderId,
			'action' => $acl ? 'enabled' : 'disabled',
		]));
	}

	/**
	 * @param list<string> $paths
	 * @return list<FolderDefinitionWithPermissions>
	 * @throws Exception
	 */
	public function getFoldersForUser(IUser $user, ?int $folderId = null, ?array $paths = null): array {
		$groups = $this->groupManager->getUserGroupIds($user);
		/** @var list<FolderDefinitionWithPermissions> $folders */
		$folders = array_merge(
			$this->getFoldersForGroups($groups, $folderId, $paths),
			$this->getFoldersFromCircleMemberships($user, $folderId, $paths),
		);

		/** @var array<int, FolderDefinitionWithPermissions> $mergedFolders */
		$mergedFolders = [];
		foreach ($folders as $folder) {
			$id = $folder->id;
			if (isset($mergedFolders[$id])) {
				$mergedFolders[$id] = $mergedFolders[$id]->withAddedPermissions($folder->permissions);
			} else {
				$mergedFolders[$id] = $folder;
			}
		}

		return array_values($mergedFolders);
	}

	/**
	 * @throws Exception
	 */
	public function getFolderPermissionsForUser(IUser $user, int $folderId): int {
		$groups = $this->groupManager->getUserGroupIds($user);
		/** @var list<FolderDefinitionWithPermissions> $folders */
		$folders = array_merge(
			$this->getFoldersForGroups($groups, $folderId),
			$this->getFoldersFromCircleMemberships($user, $folderId),
		);

		$permissions = 0;
		foreach ($folders as $folder) {
			if ($folderId === $folder->id) {
				$permissions |= $folder->permissions;
			}
		}

		return $permissions;
	}

	/**
	 * returns if the groupId is in fact the singleId of an existing Circle
	 */
	public function isACircle(string $groupId): bool {
		return ($this->getCircle($groupId) !== null);
	}

	/**
	 * returns the Circle from its single Id, or NULL if not available
	 */
	public function getCircle(string $groupId): ?Circle {
		$circlesManager = $this->getCirclesManager();
		if ($circlesManager === null) {
			return null;
		}

		$circlesManager->startSuperSession();
		$probe = new CircleProbe();
		$probe->includeSystemCircles();
		$probe->includeSingleCircles();
		try {
			return $circlesManager->getCircle($groupId, $probe);
		} catch (CircleNotFoundException) {
		} catch (\Exception $e) {
			$this->logger->warning('', ['exception' => $e]);
		} finally {
			$circlesManager->stopSession();
		}

		return null;
	}

	public function getCirclesManager(): ?CirclesManager {
		try {
			return Server::get(CirclesManager::class);
		} catch (ContainerExceptionInterface|AutoloadNotAllowedException) {
			return null;
		}
	}

	private function getRealQuota(int $quota): int {
		if ($quota === self::SPACE_DEFAULT) {
			$defaultQuota = $this->config->getSystemValueInt('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED);
			// Prevent setting the default quota option to be the default quota value creating an unresolvable self reference
			if ($defaultQuota <= 0 && $defaultQuota !== FileInfo::SPACE_UNLIMITED) {
				throw new \Exception('Default Groupfolder quota value ' . $defaultQuota . ' is not allowed');
			}

			return $defaultQuota;
		}

		return $quota;
	}

	/**
	 * Check if any mountpoint is configured that overwrite the home folder
	 */
	private function hasHomeFolderOverwriteMount(): bool {
		$builder = $this->connection->getQueryBuilder();

		$query = $builder->select('folder_id')
			->from('group_folders')
			->where($builder->expr()->eq('mount_point', $builder->createNamedParameter('/')))
			->setMaxResults(1);
		$result = $query->executeQuery();

		return $result->rowCount() > 0;
	}

	public function updateOverwriteHomeFolders(): void {
		$appIdsList = $this->appConfig->getValueArray('files', 'overwrites_home_folders');

		if ($this->hasHomeFolderOverwriteMount()) {
			if (!in_array(Application::APP_ID, $appIdsList, true)) {
				$appIdsList[] = Application::APP_ID;
				$this->appConfig->setValueArray('files', 'overwrites_home_folders', $appIdsList);
			}
		} else {
			if (in_array(Application::APP_ID, $appIdsList, true)) {
				$appIdsList = array_values(array_filter($appIdsList, fn ($v): bool => $v !== Application::APP_ID));
				$this->appConfig->setValueArray('files', 'overwrites_home_folders', $appIdsList);
			}
		}
	}

	public function hasFolderACLDefaultNoPermission(int $folderId): bool {
		if (isset($this->aclDefaultNoPermissionCache[$folderId])) {
			return $this->aclDefaultNoPermissionCache[$folderId];
		}

		$qb = $this->connection->getQueryBuilder();

		$query = $qb
			->select('acl_default_no_permission')
			->from('group_folders')
			->where($qb->expr()->eq('folder_id', $qb->createNamedParameter($folderId)));

		$result = $query->executeQuery();
		$hasDefaultNoPermission = (bool)$result->fetchOne();
		$result->closeCursor();

		return $this->aclDefaultNoPermissionCache[$folderId] = $hasDefaultNoPermission;
	}

	/**
	 * Seed the cache from an already-loaded folder so bulk callers (the mount
	 * provider) skip one `getBasePermission()` lookup per folder.
	 */
	public function primeAclDefaultNoPermission(FolderDefinition $folder): void {
		$this->aclDefaultNoPermissionCache[$folder->id] = $folder->aclDefaultNoPermission;
	}

	/**
	 * Drop request-scoped memoized ACL state for a folder.
	 *
	 * Call after any mutation that can change `acl_default_no_permission` or the
	 * set of users/groups allowed to manage a folder's ACL, so later reads within
	 * the same request observe the new value.
	 */
	private function invalidateFolderAclCache(int $folderId): void {
		unset($this->aclDefaultNoPermissionCache[$folderId]);
		// canManageACL keys embed the folder id together with user/excludeAdmins;
		// clearing the whole (small, request-scoped) map is simplest and safe.
		$this->canManageACLCache = [];
	}

	/**
	 * @param 'all'|'group'|'team' $folderType
	 * @param string $search Case-insensitive substring matched against the folder name. "%" and "_" are matched literally.
	 */
	public function countAllFolders(string $folderType = 'all', string $search = ''): int {
		$query = $this->connection->getQueryBuilder();
		$query->select($query->func()->count('folder_id'))
			->from('group_folders', 'f');
		$this->applyFolderTypeFilter($query, $folderType);
		$this->applyMountPointSearch($query, $search);
		$result = $query->executeQuery()->fetchOne();
		return is_numeric($result) ? (int)$result : 0;
	}

	/**
	 * @param 'all'|'group'|'team' $folderType
	 */
	private function applyFolderTypeFilter(IQueryBuilder $query, string $folderType): void {
		if ($folderType === 'group') {
			$query->andWhere($query->expr()->eq('f.managed_by', $query->createNamedParameter(FolderDefinition::MANAGED_BY_GROUPFOLDERS)));
		} elseif ($folderType === 'team') {
			$query->andWhere($query->expr()->eq('f.managed_by', $query->createNamedParameter(FolderDefinition::MANAGED_BY_TEAMS)));
		}
	}

	/**
	 * Restrict the query to folders whose name contains $search.
	 * A blank value does not filter. "%" and "_" are matched literally.
	 */
	private function applyMountPointSearch(IQueryBuilder $query, string $search): void {
		$search = trim($search);
		if ($search === '') {
			return;
		}

		$query->andWhere($query->expr()->iLike(
			'f.mount_point',
			$query->createNamedParameter('%' . $this->connection->escapeLikeParameter($search) . '%'),
		));
	}
}
