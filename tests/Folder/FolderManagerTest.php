<?php

declare (strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\Folder;

use OC\Files\Cache\CacheEntry;
use OCA\GroupFolders\ACL\UserMapping\IUserMappingManager;
use OCA\GroupFolders\Folder\FolderDefinition;
use OCA\GroupFolders\Folder\FolderDefinitionWithPermissions;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Mount\FolderStorageManager;
use OCA\GroupFolders\ResponseDefinitions;
use OCA\GroupFolders\Versions\GroupVersionEntity;
use OCA\GroupFolders\Versions\GroupVersionsMapper;
use OCP\Constants;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\FileInfo;
use OCP\Files\IMimeTypeLoader;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * @phpstan-import-type GroupFoldersApplicable from ResponseDefinitions
 */
#[Group('DB')]
class FolderManagerTest extends TestCase {
	private FolderManager $manager;
	private IGroupManager&MockObject $groupManager;
	private IMimeTypeLoader&MockObject $mimeLoader;
	private LoggerInterface&MockObject $logger;
	private IEventDispatcher&MockObject $eventDispatcher;
	private IConfig&MockObject $config;
	private IUserMappingManager&MockObject $userMappingManager;
	private FolderStorageManager $folderStorageManager;
	private IAppConfig $appConfig;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->mimeLoader = $this->createMock(IMimeTypeLoader::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->config = $this->createMock(IConfig::class);
		$this->userMappingManager = $this->createMock(IUserMappingManager::class);
		$this->folderStorageManager = Server::get(FolderStorageManager::class);
		$this->appConfig = Server::get(IAppConfig::class);

		$this->manager = new FolderManager(
			Server::get(IDBConnection::class),
			$this->groupManager,
			$this->mimeLoader,
			$this->logger,
			$this->eventDispatcher,
			$this->config,
			$this->userMappingManager,
			$this->folderStorageManager,
			$this->appConfig,
		);
		$this->clean();
	}

	private function clean(): void {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->delete('group_folders')->executeStatement();

		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->delete('group_folders_groups')->executeStatement();
	}

	/**
	 * @param list<array{mount_point: string, groups: array<string, GroupFoldersApplicable>, acl?: bool, quota?: int, size?: int, root_id?: int, storage_id?: int}> $folders
	 */
	private function assertHasFolders(array $folders): void {
		$existingFolders = array_values($this->manager->getAllFolders());
		usort($existingFolders, fn (FolderDefinition $a, FolderDefinition $b): int => strcmp($a->mountPoint, $b->mountPoint));
		usort($folders, fn (array $a, array $b): int => strcmp($a['mount_point'], $b['mount_point']));

		foreach ($folders as &$folder) {
			if (!isset($folder['quota'])) {
				$folder['quota'] = FileInfo::SPACE_UNLIMITED;
			}

			if (!isset($folder['acl'])) {
				$folder['acl'] = false;
			}
		}

		$existingFolders = array_map(fn (FolderDefinition $existingFolder): array => [
			'mount_point' => $existingFolder->mountPoint,
			'quota' => $existingFolder->quota,
			'acl' => $existingFolder->acl,
			'groups' => $existingFolder->groups,
		], $existingFolders);

		$this->assertEquals($folders, $existingFolders);
	}

	public function testCreateFolder(): void {
		$this->config->expects($this->any())
			->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturn(FileInfo::SPACE_UNLIMITED);

		$folderId = $this->manager->createFolder('foo');

		$this->assertHasFolders([
			['mount_point' => 'foo', 'groups' => []]
		]);
		$this->assertFalse($this->manager->getAllFolders()[$folderId]->isTeamSpace());
	}

	public function testSetMountpoint(): void {
		$this->config->expects($this->any())
			->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturn(FileInfo::SPACE_UNLIMITED);

		$folderId1 = $this->manager->createFolder('foo');
		$this->manager->createFolder('bar');

		$this->manager->renameFolder($folderId1, 'foo2');

		$this->assertHasFolders([
			['mount_point' => 'foo2', 'groups' => []],
			['mount_point' => 'bar', 'groups' => []]
		]);
	}

	public function testAddApplicable(): void {
		$this->config->expects($this->any())
			->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturn(FileInfo::SPACE_UNLIMITED);

		$folderId1 = $this->manager->createFolder('foo');
		$folderId2 = $this->manager->createFolder('bar');
		$this->manager->addApplicableGroup($folderId1, 'g1');
		$this->manager->addApplicableGroup($folderId1, 'g2');
		$this->manager->addApplicableGroup($folderId2, 'g1');
		$this->manager->addApplicableGroup($folderId2, 'g3');

		$this->assertHasFolders(
			[
				[
					'mount_point' => 'foo',
					'groups'
						=> [
							'g1' => [
								'displayName' => 'g1',
								'permissions' => Constants::PERMISSION_ALL, 'type' => 'group'
							],
							'g2' => [
								'displayName' => 'g2',
								'permissions' => Constants::PERMISSION_ALL, 'type' => 'group'
							]
						]
				],
				[
					'mount_point' => 'bar',
					'groups'
						=> [
							'g1' => [
								'displayName' => 'g1',
								'permissions' => Constants::PERMISSION_ALL,
								'type' => 'group'
							],
							'g3' => [
								'displayName' => 'g3',
								'permissions' => Constants::PERMISSION_ALL,
								'type' => 'group'
							]
						]
				]
			]
		);
	}

	public function testSetPermissions(): void {
		$this->config->expects($this->any())
			->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturn(FileInfo::SPACE_UNLIMITED);

		$folderId1 = $this->manager->createFolder('foo');
		$this->manager->addApplicableGroup($folderId1, 'g1');
		$this->manager->addApplicableGroup($folderId1, 'g2');
		$this->manager->setGroupPermissions($folderId1, 'g1', 2);

		$this->assertHasFolders(
			[
				[
					'mount_point' => 'foo',
					'groups'
						=> [
							'g1' => [
								'displayName' => 'g1',
								'permissions' => 2,
								'type' => 'group'
							],
							'g2' => [
								'displayName' => 'g2',
								'permissions' => Constants::PERMISSION_ALL,
								'type' => 'group'
							]
						]
				]
			]
		);
	}

	public function testRemoveApplicable(): void {
		$this->config->expects($this->any())
			->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturn(FileInfo::SPACE_UNLIMITED);

		$folderId1 = $this->manager->createFolder('foo');
		$folderId2 = $this->manager->createFolder('bar');
		$this->manager->addApplicableGroup($folderId1, 'g1');
		$this->manager->addApplicableGroup($folderId1, 'g2');
		$this->manager->addApplicableGroup($folderId2, 'g1');
		$this->manager->addApplicableGroup($folderId2, 'g3');

		$this->manager->removeApplicableGroup($folderId1, 'g1');

		$this->assertHasFolders(
			[
				[
					'mount_point' => 'foo',
					'groups'
						=> [
							'g2' => [
								'displayName' => 'g2',
								'permissions' => Constants::PERMISSION_ALL,
								'type' => 'group'
							]
						]
				],
				[
					'mount_point' => 'bar',
					'groups'
						=> [
							'g1' => [
								'displayName' => 'g1',
								'permissions' => Constants::PERMISSION_ALL,
								'type' => 'group'
							],
							'g3' => [
								'displayName' => 'g3',
								'permissions' => Constants::PERMISSION_ALL,
								'type' => 'group'
							]
						]
				]
			]
		);
	}

	public function testRemoveFolder(): void {
		$this->config->expects($this->any())
			->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturn(FileInfo::SPACE_UNLIMITED);

		$folderId1 = $this->manager->createFolder('foo');
		$this->manager->createFolder('bar');

		$this->manager->removeFolder($folderId1);

		$this->assertHasFolders([
			['mount_point' => 'bar', 'groups' => []]
		]);
	}

	public function testRenameFolder(): void {
		$this->config->expects($this->any())
			->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturn(FileInfo::SPACE_UNLIMITED);

		$folderId1 = $this->manager->createFolder('foo');
		$this->manager->createFolder('other');

		$this->manager->renameFolder($folderId1, 'bar');

		$this->assertHasFolders([
			['mount_point' => 'bar', 'groups' => []],
			['mount_point' => 'other', 'groups' => []],
		]);
	}

	public function testSetACL(): void {
		$this->config->expects($this->any())
			->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturn(FileInfo::SPACE_UNLIMITED);

		$folderId1 = $this->manager->createFolder('foo');
		$this->manager->createFolder('other');

		$this->manager->setFolderACL($folderId1, true);

		$this->assertHasFolders([
			['mount_point' => 'foo', 'groups' => [], 'acl' => true],
			['mount_point' => 'other', 'groups' => []],
		]);

		$this->manager->setFolderACL($folderId1, false);

		$this->assertHasFolders([
			['mount_point' => 'foo', 'groups' => []],
			['mount_point' => 'other', 'groups' => []],
		]);
	}

	public function testGetFoldersForGroups(): void {
		$this->config->expects($this->any())
			->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturn(FileInfo::SPACE_UNLIMITED);

		$folderId1 = $this->manager->createFolder('foo');
		$this->manager->addApplicableGroup($folderId1, 'g1');
		$this->manager->addApplicableGroup($folderId1, 'g2');
		$this->manager->setGroupPermissions($folderId1, 'g1', 2);

		$folders = $this->manager->getFoldersForGroups(['g1']);
		$this->assertCount(1, $folders);
		$folder = $folders[0];
		$this->assertEquals('foo', $folder->mountPoint);
		$this->assertEquals(2, $folder->permissions);
	}

	/**
	 * @param string[] $groups
	 */
	protected function getUser(array $groups = []): IUser&MockObject {
		$id = uniqid();
		$user = $this->createMock(IUser::class);
		$this->groupManager->expects($this->any())
			->method('getUserGroupIds')
			->willReturn($groups);
		$user->method('getUID')
			->willReturn($id);

		return $user;
	}

	public function testGetFoldersForUserEmpty(): void {
		$folders = $this->manager->getFoldersForUser($this->getUser());
		$this->assertEquals([], $folders);
	}

	public function testGetFoldersForUserSimple(): void {
		$db = $this->createMock(IDBConnection::class);
		$manager = $this->getMockBuilder(FolderManager::class)
			->setConstructorArgs([$db, $this->groupManager, $this->mimeLoader, $this->logger, $this->eventDispatcher, $this->config, $this->userMappingManager, $this->folderStorageManager, $this->appConfig])
			->onlyMethods(['getFoldersForGroups'])
			->getMock();

		$cacheEntry = $this->createMock(CacheEntry::class);

		$folder = new FolderDefinitionWithPermissions(
			1,
			'foo',
			1000,
			false,
			false,
			1,
			2,
			[],
			$cacheEntry,
			31,
		);

		$manager->expects($this->once())
			->method('getFoldersForGroups')
			->willReturn([$folder]);

		$folders = $manager->getFoldersForUser($this->getUser(['g1']));
		$this->assertEquals([$folder], $folders);
	}

	public function testGetFoldersForUserMerge(): void {
		$db = $this->createMock(IDBConnection::class);
		$manager = $this->getMockBuilder(FolderManager::class)
			->setConstructorArgs([$db, $this->groupManager, $this->mimeLoader, $this->logger, $this->eventDispatcher, $this->config, $this->userMappingManager, $this->folderStorageManager, $this->appConfig])
			->onlyMethods(['getFoldersForGroups'])
			->getMock();

		$cacheEntry = $this->createMock(CacheEntry::class);

		$folder1 = new FolderDefinitionWithPermissions(
			1,
			'foo',
			1000,
			false,
			false,
			1,
			2,
			[],
			$cacheEntry,
			3,
		);
		$folder2 = new FolderDefinitionWithPermissions(
			1,
			'foo',
			1000,
			false,
			false,
			1,
			2,
			[],
			$cacheEntry,
			8,
		);
		$merged = new FolderDefinitionWithPermissions(
			1,
			'foo',
			1000,
			false,
			false,
			1,
			2,
			[],
			$cacheEntry,
			8 + 3,
		);

		$manager->expects($this->any())
			->method('getFoldersForGroups')
			->willReturn([$folder1, $folder2]);

		$folders = $manager->getFoldersForUser($this->getUser(['g1', 'g2', 'g3']));
		$this->assertEquals([$merged], $folders);
	}

	public function testGetFolderPermissionsForUserMerge(): void {
		$db = $this->createMock(IDBConnection::class);
		$manager = $this->getMockBuilder(FolderManager::class)
			->setConstructorArgs([$db, $this->groupManager, $this->mimeLoader, $this->logger, $this->eventDispatcher, $this->config, $this->userMappingManager, $this->folderStorageManager, $this->appConfig])
			->onlyMethods(['getFoldersForGroups'])
			->getMock();

		$cacheEntry = $this->createMock(CacheEntry::class);

		$folder1 = new FolderDefinitionWithPermissions(
			1,
			'foo',
			1000,
			false,
			false,
			1,
			2,
			[],
			$cacheEntry,
			3,
		);
		$folder2 = new FolderDefinitionWithPermissions(
			1,
			'foo',
			1000,
			false,
			false,
			1,
			2,
			[],
			$cacheEntry,
			8,
		);

		$manager->expects($this->any())
			->method('getFoldersForGroups')
			->willReturn([$folder1, $folder2]);

		$permissions = $manager->getFolderPermissionsForUser($this->getUser(['g1', 'g2', 'g3']), 1);
		$this->assertEquals(11, $permissions);

		$permissions = $manager->getFolderPermissionsForUser($this->getUser(['g1', 'g2', 'g3']), 2);
		$this->assertEquals(0, $permissions);
	}

	public function testQuotaDefaultValue(): void {
		$folderId1 = $this->manager->createFolder('foo');

		$exponent = 3;
		$this->config->expects($this->any())
			->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturnCallback(function () use (&$exponent): int {
				return 1024 ** ($exponent++);
			});

		$folder = $this->manager->getFolder($folderId1);
		if (!$folder) {
			throw new \Exception('Folder not found');
		}
		$this->assertEquals(1024 ** 3, $folder->quota);

		$folder = $this->manager->getFolder($folderId1);
		if (!$folder) {
			throw new \Exception('Folder not found');
		}
		$this->assertEquals(1024 ** 4, $folder->quota);
	}

	/**
	 * Regression test for the PROPFIND/ACL per-path query.
	 *
	 * `hasFolderACLDefaultNoPermission()` is called once per path during ACL
	 * permission calculation (`ACLManager::getBasePermission`). It must be served
	 * from a request-scoped cache instead of querying `group_folders` every time.
	 */
	public function testHasFolderACLDefaultNoPermissionIsMemoizedUntilInvalidated(): void {
		$folderId = $this->manager->createFolder('acl-default-test', [], true);

		// First read populates the cache.
		$this->assertTrue($this->manager->hasFolderACLDefaultNoPermission($folderId));

		// Flip the stored value behind the manager's back.
		$db = Server::get(IDBConnection::class);
		$update = $db->getQueryBuilder();
		$update->update('group_folders')
			->set('acl_default_no_permission', $update->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->where($update->expr()->eq('folder_id', $update->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
		$update->executeStatement();

		// Still served from cache: proves the per-call query was eliminated.
		$this->assertTrue($this->manager->hasFolderACLDefaultNoPermission($folderId));

		// A mutation through the manager invalidates the cache and forces a fresh read.
		$this->manager->setManageACL($folderId, 'group', 'somegroup', true);
		$this->assertFalse($this->manager->hasFolderACLDefaultNoPermission($folderId));
	}

	/**
	 * Regression test for the repeated manager-mapping lookups.
	 *
	 * `canManageACL()` is consulted once per path for folders that grant no
	 * permission by default. The result is stable within a request, so the
	 * underlying lookups must only run once.
	 */
	public function testCanManageACLIsMemoized(): void {
		$folderId = $this->manager->createFolder('manage-cache-test');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');

		$this->groupManager->method('isAdmin')->willReturn(false);
		// The DB-backed mapping check must run exactly once across both calls.
		$this->userMappingManager->expects($this->once())
			->method('userInMappings')
			->willReturn(false);

		$this->assertFalse($this->manager->canManageACL($folderId, $user));
		$this->assertFalse($this->manager->canManageACL($folderId, $user));
	}

	/**
	 * The `canManageACL` cache must be dropped when the manager mappings change,
	 * so a later check within the same request observes the new state.
	 */
	public function testCanManageACLCacheInvalidatedOnManageChange(): void {
		$folderId = $this->manager->createFolder('manage-invalidate-test');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');

		$this->groupManager->method('isAdmin')->willReturn(false);
		// Recomputed once before and once after the invalidating mutation.
		$this->userMappingManager->expects($this->exactly(2))
			->method('userInMappings')
			->willReturn(false);

		$this->assertFalse($this->manager->canManageACL($folderId, $user));
		$this->manager->setManageACL($folderId, 'group', 'somegroup', true);
		$this->assertFalse($this->manager->canManageACL($folderId, $user));
	}

	/**
	 * The ACL storage wrapper uses the folder's stored `storage_id` instead of
	 * resolving the numeric id per folder; this guards that the stored value
	 * stays equal to the live numeric storage id of the folder's files storage.
	 */
	public function testStoredStorageIdMatchesLiveNumericStorageId(): void {
		$this->config->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturn(FileInfo::SPACE_UNLIMITED);

		$folderId = $this->manager->createFolder('storage-id-test');
		$folder = $this->manager->getFolder($folderId);
		if (!$folder) {
			throw new \Exception('Folder not found');
		}

		$storage = $this->folderStorageManager->getBaseStorageForFolder(
			$folderId,
			$folder->useSeparateStorage(),
			$folder,
			null,
			false,
			'files',
		);

		$this->assertSame($folder->storageId, $storage->getCache()->getNumericStorageId());
	}

	/**
	 * Deleting a group removes its manager mappings, so the `canManageACL` cache
	 * must be dropped for a later check in the same request to stay correct.
	 */
	public function testCanManageACLCacheInvalidatedOnGroupDeletion(): void {
		$folderId = $this->manager->createFolder('group-delete-test');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');

		$this->groupManager->method('isAdmin')->willReturn(false);
		// Recomputed once before and once after the group deletion.
		$this->userMappingManager->expects($this->exactly(2))
			->method('userInMappings')
			->willReturn(false);

		$this->assertFalse($this->manager->canManageACL($folderId, $user));
		$this->manager->deleteGroup('somegroup');
		$this->assertFalse($this->manager->canManageACL($folderId, $user));
	}

	/**
	 * Deleting a user removes its manager mappings, so the `canManageACL` cache
	 * must be dropped as well.
	 */
	public function testCanManageACLCacheInvalidatedOnUserDeletion(): void {
		$folderId = $this->manager->createFolder('user-delete-test');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');

		$this->groupManager->method('isAdmin')->willReturn(false);
		// Recomputed once before and once after the user deletion.
		$this->userMappingManager->expects($this->exactly(2))
			->method('userInMappings')
			->willReturn(false);

		$this->assertFalse($this->manager->canManageACL($folderId, $user));
		$this->manager->deleteUser('bob');
		$this->assertFalse($this->manager->canManageACL($folderId, $user));
	}

	/**
	 * A team folder must not be shared with other groups.
	 */
	public function testAddApplicableGroupRejectedOnTeamSpace(): void {
		$folderId = $this->manager->createFolder('team-space-guard-add');
		$this->manager->markAsTeamFolder($folderId);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('belongs to a team');
		$this->manager->addApplicableGroup($folderId, 'some-other-group');
	}

	/**
	 * Removing the owning team's access to its team folder is rejected; the
	 * team folder must be unlinked first.
	 */
	public function testRemoveApplicableGroupRejectedForOwningTeam(): void {
		$folderId = $this->manager->createFolder('team-space-guard-remove-owner');
		$this->manager->addApplicableGroup($folderId, 'circle-owner');
		$this->manager->markAsTeamFolder($folderId);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('belongs to this team');
		$this->manager->removeApplicableGroup($folderId, 'circle-owner');
	}

	/**
	 * Removing a non-owning group from a team folder is allowed (an admin can
	 * clean up a mistaken extra share).
	 */
	public function testRemoveApplicableGroupAllowedForNonOwningGroup(): void {
		$this->config->expects($this->any())
			->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturn(FileInfo::SPACE_UNLIMITED);

		$folderId = $this->manager->createFolder('team-space-guard-remove-other');
		$this->manager->addApplicableGroup($folderId, 'circle-owner');
		$this->manager->addApplicableGroup($folderId, 'some-other-group');
		$this->manager->markAsTeamFolder($folderId);

		// Should not throw.
		$this->manager->removeApplicableGroup($folderId, 'some-other-group');

		// Use getAllFolders (no filecache join) to verify the group was removed.
		$folders = $this->manager->getAllFolders();
		$this->assertArrayHasKey($folderId, $folders);
		$this->assertArrayNotHasKey('some-other-group', $folders[$folderId]->groups);
	}

	/**
	 * The owning team's permissions on a team folder are fixed.
	 */
	public function testSetGroupPermissionsRejectedForOwningTeam(): void {
		$folderId = $this->manager->createFolder('team-space-guard-perms');
		$this->manager->addApplicableGroup($folderId, 'circle-owner');
		$this->manager->markAsTeamFolder($folderId);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('belongs to this team');
		$this->manager->setGroupPermissions($folderId, 'circle-owner', \OCP\Constants::PERMISSION_READ);
	}

	/**
	 * ACL management on a team folder cannot be changed independently.
	 */
	public function testSetManageACLRejectedOnTeamSpace(): void {
		$folderId = $this->manager->createFolder('team-space-guard-manage-acl');
		$this->manager->markAsTeamFolder($folderId);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('belongs to a team');
		$this->manager->setManageACL($folderId, 'user', 'alice', true);
	}

	/**
	 * Advanced permissions (ACL toggle) on a team folder cannot be changed
	 * independently.
	 */
	public function testSetFolderACLRejectedOnTeamSpace(): void {
		$folderId = $this->manager->createFolder('team-space-guard-acl');
		$this->manager->markAsTeamFolder($folderId);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('belongs to a team');
		$this->manager->setFolderACL($folderId, true);
	}

	/**
	 * Admins can change the quota of a team folder from the admin settings.
	 */
	public function testSetFolderQuotaOnTeamSpace(): void {
		$folderId = $this->manager->createFolder('team-space-quota');
		$this->manager->markAsTeamFolder($folderId);

		$this->manager->setFolderQuota($folderId, 1024);

		$folder = $this->manager->getFolder($folderId);
		$this->assertNotNull($folder);
		$this->assertSame(1024, $folder->quota);
	}

	private function addCircleMapping(int $folderId, string $circleId): void {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->insert('group_folders_groups')
			->values([
				'folder_id' => $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT),
				'group_id' => $query->createNamedParameter(''),
				'circle_id' => $query->createNamedParameter($circleId),
				'permissions' => $query->createNamedParameter(Constants::PERMISSION_ALL),
			]);
		$query->executeStatement();
	}

	/**
	 * A group folder that is merely shared with a team must not be mistaken for
	 * a team folder of that team; only `managed_by` makes the difference.
	 */
	public function testGetFolderIdsByTeamCircleIdIgnoresSharedGroupFolders(): void {
		$sharedFolderId = $this->manager->createFolder('shared-group-folder');
		$this->addCircleMapping($sharedFolderId, 'circle-owner');

		$teamFolderId = $this->manager->createFolder('team-folder');
		$this->addCircleMapping($teamFolderId, 'circle-owner');
		$this->manager->markAsTeamFolder($teamFolderId);

		$otherTeamFolderId = $this->manager->createFolder('other-team-folder');
		$this->addCircleMapping($otherTeamFolderId, 'other-circle');
		$this->manager->markAsTeamFolder($otherTeamFolderId);

		$this->assertSame([$teamFolderId], $this->manager->getFolderIdsByTeamCircleId('circle-owner'));
		$this->assertSame($teamFolderId, $this->manager->getFolderIdByTeamCircleId('circle-owner'));
		$this->assertSame([], $this->manager->getFolderIdsByTeamCircleId('unknown-circle'));
		$this->assertNull($this->manager->getFolderIdByTeamCircleId(''));
	}

	public function testTeamCanOwnMultipleTeamFolders(): void {
		$firstFolderId = $this->manager->createFolder('team-space-owner-one');
		$this->addCircleMapping($firstFolderId, 'circle-owner');
		$this->manager->markAsTeamFolder($firstFolderId);

		$secondFolderId = $this->manager->createFolder('team-space-owner-two');
		$this->addCircleMapping($secondFolderId, 'circle-owner');
		$this->manager->markAsTeamFolder($secondFolderId);

		$this->assertSame([$firstFolderId, $secondFolderId], $this->manager->getFolderIdsByTeamCircleId('circle-owner'));
	}

	public function testIsExclusivelyAssignedToCircleRejectsAdditionalMappings(): void {
		$folderId = $this->manager->createFolder('exclusive-circle-folder');
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->insert('group_folders_groups')
			->values([
				'folder_id' => $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT),
				'group_id' => $query->createNamedParameter(''),
				'circle_id' => $query->createNamedParameter('circle-owner'),
				'permissions' => $query->createNamedParameter(Constants::PERMISSION_ALL),
			]);
		$query->executeStatement();

		$this->assertTrue($this->manager->isExclusivelyAssignedToCircle($folderId, 'circle-owner'));

		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->insert('group_folders_groups')
			->values([
				'folder_id' => $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT),
				'group_id' => $query->createNamedParameter('additional-group'),
				'circle_id' => $query->createNamedParameter(''),
				'permissions' => $query->createNamedParameter(Constants::PERMISSION_ALL),
			]);
		$query->executeStatement();

		$this->assertFalse($this->manager->isExclusivelyAssignedToCircle($folderId, 'circle-owner'));
	}

	public function testManagedByIsHydrated(): void {
		$this->config->expects($this->any())
			->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturn(FileInfo::SPACE_UNLIMITED);

		$folderId = $this->manager->createFolder('regular-folder');

		$folder = $this->manager->getAllFolders()[$folderId];
		$this->assertSame(FolderDefinition::MANAGED_BY_GROUPFOLDERS, $folder->managedBy);
		$this->assertFalse($folder->isTeamSpace());

		$this->manager->markAsTeamFolder($folderId);

		$folder = $this->manager->getAllFolders()[$folderId];
		$this->assertSame(FolderDefinition::MANAGED_BY_TEAMS, $folder->managedBy);
		$this->assertTrue($folder->isTeamSpace());
	}

	public function testCountAllFoldersCanFilterByFolderType(): void {
		$this->manager->createFolder('regular-folder');
		$teamFolderId = $this->manager->createFolder('team-folder');
		$this->manager->markAsTeamFolder($teamFolderId);

		$this->assertSame(2, $this->manager->countAllFolders());
		$this->assertSame(1, $this->manager->countAllFolders('group'));
		$this->assertSame(1, $this->manager->countAllFolders('team'));
	}

	public function testDeleteCircleKeepsTeamFolderMapping(): void {
		$classicFolderId = $this->manager->createFolder('classic-folder');
		$teamFolderId = $this->manager->createFolder('team-folder');
		$this->manager->markAsTeamFolder($teamFolderId);

		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		foreach ([$classicFolderId, $teamFolderId] as $folderId) {
			$query->insert('group_folders_groups')
				->values([
					'folder_id' => $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT),
					'group_id' => $query->createNamedParameter(''),
					'circle_id' => $query->createNamedParameter('circle-owner'),
					'permissions' => $query->createNamedParameter(Constants::PERMISSION_ALL),
				]);
			$query->executeStatement();
		}

		$this->manager->deleteCircle('circle-owner');

		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select($query->func()->count('*'))
			->from('group_folders_groups')
			->where($query->expr()->eq('circle_id', $query->createNamedParameter('circle-owner')));
		$this->assertEquals(1, $query->executeQuery()->fetchOne());

		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select('folder_id')
			->from('group_folders_groups')
			->where($query->expr()->eq('circle_id', $query->createNamedParameter('circle-owner')));
		$this->assertEquals($teamFolderId, $query->executeQuery()->fetchOne());
	}

	/**
	 * After unlinking (resetting managed_by), the guards no longer fire and
	 * the folder behaves like a regular group folder again.
	 */
	public function testGuardsLiftedAfterUnlink(): void {
		$this->config->expects($this->any())
			->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturn(FileInfo::SPACE_UNLIMITED);

		$folderId = $this->manager->createFolder('team-space-guard-unlinked');
		$this->manager->addApplicableGroup($folderId, 'circle-owner');
		$this->manager->markAsTeamFolder($folderId);

		// Unlink: reset team management first.
		$this->manager->markAsGroupFolder($folderId);

		// Now removing the former owning team's access is allowed.
		$this->manager->removeApplicableGroup($folderId, 'circle-owner');
		$this->manager->setFolderQuota($folderId, 2048);
		$this->manager->setFolderACL($folderId, true);

		// No exception thrown — the folder is a regular group folder again.
		$this->addToAssertionCount(1);
	}

	public function testDeleteStoragesForFolderDeletesVersionRows(): void {
		$this->config->expects($this->any())
			->method('getSystemValueInt')
			->with('groupfolders.quota.default', FileInfo::SPACE_UNLIMITED)
			->willReturn(FileInfo::SPACE_UNLIMITED);

		$folderId = $this->manager->createFolder('foo');
		$folder = $this->manager->getFolder($folderId);
		$this->assertNotNull($folder);

		// a file that was uploaded once: it is in the cache of the files
		// storage, its version rows have no physical version files yet
		$filesStorage = $this->folderStorageManager->getBaseStorageForFolder($folder->id, $folder->useSeparateStorage(), $folder, null, false, 'files');
		$filesStorage->file_put_contents('once.txt', 'content');
		$filesStorage->getScanner()->scan('');
		$cacheEntry = $filesStorage->getCache()->get('once.txt');
		$this->assertNotFalse($cacheEntry);
		$onceFileId = (int)$cacheEntry->getId();

		// a file that was overwritten and then removed: its cache entry is
		// gone, the top-level entry of the versions storage is named by its
		// file id
		$versionsStorage = $this->folderStorageManager->getBaseStorageForFolder($folder->id, $folder->useSeparateStorage(), $folder, null, false, 'versions');
		$versionsStorage->mkdir((string)$onceFileId);
		$versionsStorage->file_put_contents($onceFileId . '/1234567890', 'old content');
		$removedFileId = $onceFileId + 100000;
		$versionsStorage->mkdir((string)$removedFileId);
		$versionsStorage->file_put_contents($removedFileId . '/1234567891', 'older content');
		$versionsStorage->getScanner()->scan('');

		$mapper = Server::get(GroupVersionsMapper::class);
		foreach ([$onceFileId, $removedFileId] as $fileId) {
			$entity = new GroupVersionEntity();
			$entity->setFileId($fileId);
			$entity->setTimestamp(1234567890);
			$entity->setSize(7);
			$entity->setMimetype(1);
			$entity->setMetadata('{}');
			$mapper->insert($entity);
		}

		$this->assertCount(1, $mapper->findAllVersionsForFileId($onceFileId));
		$this->assertCount(1, $mapper->findAllVersionsForFileId($removedFileId));

		$this->folderStorageManager->deleteStoragesForFolder($folder);

		$this->assertCount(0, $mapper->findAllVersionsForFileId($onceFileId));
		$this->assertCount(0, $mapper->findAllVersionsForFileId($removedFileId));
	}

	public function testDeleteStoragesForFolderKeepsVersionRowsOfOtherRootJailFolders(): void {
		$folderA = new FolderDefinition(990000001, 'legacy-a', FileInfo::SPACE_UNLIMITED, false, false, 0, 0, []);
		$folderB = new FolderDefinition(990000002, 'legacy-b', FileInfo::SPACE_UNLIMITED, false, false, 0, 0, []);

		$createFile = function (FolderDefinition $folder, string $name): int {
			$storage = $this->folderStorageManager->getBaseStorageForFolder($folder->id, false, $folder, null, false, 'files');
			$parent = dirname($name);
			if ($parent !== '.') {
				$storage->mkdir($parent);
				$storage->getCache()->put($parent, ['size' => 0, 'mtime' => 1234567890, 'mimetype' => ICacheEntry::DIRECTORY_MIMETYPE]);
			}
			$storage->file_put_contents($name, 'content');
			$storage->getCache()->put($name, ['size' => 7, 'mtime' => 1234567890, 'mimetype' => 'text/plain']);
			$cacheEntry = $storage->getCache()->get($name);
			$this->assertNotFalse($cacheEntry);

			return (int)$cacheEntry->getId();
		};
		$fileIdA = $createFile($folderA, 'sub/a.txt');
		$fileIdB = $createFile($folderB, 'b.txt');

		$mapper = Server::get(GroupVersionsMapper::class);
		$insertVersion = function (int $fileId) use ($mapper): void {
			$entity = new GroupVersionEntity();
			$entity->setFileId($fileId);
			$entity->setTimestamp(1234567890);
			$entity->setSize(7);
			$entity->setMimetype(1);
			$entity->setMetadata('{}');
			$mapper->insert($entity);
		};
		$insertVersion($fileIdA);
		$insertVersion($fileIdB);

		try {
			$this->folderStorageManager->deleteStoragesForFolder($folderA);

			$this->assertCount(0, $mapper->findAllVersionsForFileId($fileIdA));
			$this->assertCount(1, $mapper->findAllVersionsForFileId($fileIdB));
		} finally {
			$this->folderStorageManager->deleteStoragesForFolder($folderB);
		}
	}
}
