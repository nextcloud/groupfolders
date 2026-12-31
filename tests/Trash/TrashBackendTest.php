<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Robin Appelman <robin@icewind.nl>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\Trash;

use OC\Files\Node\NonExistingFile;
use OC\Files\SetupManager;
use OC\Group\Database;
use OCA\Files_Trashbin\Events\BeforeNodeRestoredEvent;
use OCA\Files_Trashbin\Events\NodeRestoredEvent;
use OCA\Files_Trashbin\Expiration;
use OCA\Files_Trashbin\Trash\ITrashItem;
use OCA\GroupFolders\ACL\ACLManagerFactory;
use OCA\GroupFolders\ACL\Rule;
use OCA\GroupFolders\ACL\RuleManager;
use OCA\GroupFolders\ACL\UserMapping\UserMapping;
use OCA\GroupFolders\Folder\FolderDefinitionWithPermissions;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Mount\GroupFolderStorage;
use OCA\GroupFolders\Mount\MountProvider;
use OCA\GroupFolders\Trash\GroupTrashItem;
use OCA\GroupFolders\Trash\TrashBackend;
use OCA\GroupFolders\Trash\TrashManager;
use OCP\Constants;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Exceptions\AbortedEventException;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Config\IMountProviderCollection;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Node;
use OCP\Files\Storage\IStorageFactory;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use OCP\Share;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Test\TestCase;
use Test\Traits\UserTrait;

#[Group('DB')]
class TrashBackendTest extends TestCase {
	use UserTrait;

	private string $folderName;
	private TrashBackend $trashBackend;
	private FolderManager $folderManager;
	private TrashManager $trashManager;
	private RuleManager $ruleManager;
	private ACLManagerFactory $aclManagerFactory;
	private int $folderId;
	private Folder $managerUserFolder;
	private Folder $normalUserFolder;
	private IUser $managerUser;
	private IUser $normalUser;

	#[\Override]
	public function setUp(): void {
		parent::setUp();

		Server::get(IMountProviderCollection::class)->registerProvider(Server::get(MountProvider::class));

		$this->folderName = 'gf';
		$this->managerUser = $this->createUser('manager', 'test');
		$this->normalUser = $this->createUser('normal', 'test');

		/** @var Database $groupBackend */
		$groupBackend = Server::get(Database::class);
		$groupBackend->createGroup('gf_manager');
		$groupBackend->createGroup('gf_normal');
		$groupBackend->addToGroup('manager', 'gf_manager');
		$groupBackend->addToGroup('normal', 'gf_normal');

		$this->trashBackend = Server::get(TrashBackend::class);
		$this->trashManager = Server::get(TrashManager::class);
		$this->folderManager = Server::get(FolderManager::class);
		$this->ruleManager = Server::get(RuleManager::class);
		$this->aclManagerFactory = Server::get(ACLManagerFactory::class);

		$this->folderId = $this->folderManager->createFolder($this->folderName);
		$this->folderManager->addApplicableGroup($this->folderId, 'gf_manager');
		$this->folderManager->addApplicableGroup($this->folderId, 'gf_normal');
		$this->folderManager->setFolderACL($this->folderId, true);
		$this->folderManager->setManageACL($this->folderId, 'user', 'manager', true);

		$rootFolder = Server::get(IRootFolder::class);

		$this->managerUserFolder = $rootFolder->getUserFolder('manager');
		$this->normalUserFolder = $rootFolder->getUserFolder('normal');

		$this->assertTrue($this->managerUserFolder->nodeExists($this->folderName));
		$this->assertTrue($this->normalUserFolder->nodeExists($this->folderName));

		$groupFolderStorage = $this->managerUserFolder->get($this->folderName)->getStorage();
		$this->assertTrue($groupFolderStorage->instanceOfStorage(GroupFolderStorage::class));
		$this->assertEquals($this->folderId, $groupFolderStorage->getFolderId());

	}

	#[\Override]
	protected function tearDown(): void {
		$folder = $this->folderManager->getFolder($this->folderId);
		if ($folder) {
			$folderWithPermissions = FolderDefinitionWithPermissions::fromFolder($folder, $folder->rootCacheEntry, Constants::PERMISSION_ALL);
			$this->trashBackend->cleanTrashFolder($folderWithPermissions);
			$this->folderManager->removeFolder($this->folderId);
		}

		/** @var SetupManager $setupManager */
		$setupManager = Server::get(SetupManager::class);
		$setupManager->tearDown();
		parent::tearDown();
	}

	private function createNoReadRule(string $userId, int $fileId): Rule {
		return new Rule(
			new UserMapping('user', $userId),
			$fileId,
			1,
			0,
		);
	}

	public function testHideTrashItemAcl(): void {
		$this->loginAsUser('manager');

		$restricted = $this->managerUserFolder->newFile("{$this->folderName}/restricted.txt", 'content');
		$this->ruleManager->saveRule($this->createNoReadRule('normal', $restricted->getId()));

		$this->assertTrue($this->managerUserFolder->nodeExists("{$this->folderName}/restricted.txt"));
		$this->assertFalse($this->normalUserFolder->nodeExists("{$this->folderName}/restricted.txt"));

		$this->trashBackend->moveToTrash($restricted->getStorage(), $restricted->getInternalPath());

		$this->assertFalse($this->managerUserFolder->nodeExists("{$this->folderName}/restricted.txt"));
		$this->assertFalse($this->normalUserFolder->nodeExists("{$this->folderName}/restricted.txt"));

		// only the manager can see the deleted file
		$this->assertCount(1, $this->trashBackend->listTrashRoot($this->managerUser));
		$this->assertCount(0, $this->trashBackend->listTrashRoot($this->normalUser));

		$this->logout();
	}

	public function testHideItemInDeletedFolderAcl(): void {
		$this->loginAsUser('manager');

		$folder = $this->managerUserFolder->newFolder("{$this->folderName}/folder");
		$folder->newFile('file.txt', 'content1');
		$restrictedChild = $folder->newFile('restricted.txt', 'content2');
		$this->ruleManager->saveRule($this->createNoReadRule('normal', $restrictedChild->getId()));

		$this->assertTrue($this->managerUserFolder->nodeExists("{$this->folderName}/folder/restricted.txt"));
		$this->assertFalse($this->normalUserFolder->nodeExists("{$this->folderName}/folder/restricted.txt"));

		$this->trashBackend->moveToTrash($folder->getStorage(), $folder->getInternalPath());

		$this->assertFalse($this->managerUserFolder->nodeExists("{$this->folderName}/folder"));
		$this->assertFalse($this->normalUserFolder->nodeExists("{$this->folderName}/folder"));

		// everyone can see the parent folder
		$this->assertCount(1, $this->trashBackend->listTrashRoot($this->managerUser));
		$managerTrashFolder = current($this->trashBackend->listTrashRoot($this->managerUser));
		$this->assertNotFalse($managerTrashFolder);
		$this->assertCount(1, $this->trashBackend->listTrashRoot($this->normalUser));
		$normalTrashFolder = current($this->trashBackend->listTrashRoot($this->normalUser));
		$this->assertNotFalse($normalTrashFolder);

		// only the manager can see the restricted child, both can see the un-restricted child
		$this->assertCount(2, $this->trashBackend->listTrashFolder($managerTrashFolder));
		$this->assertCount(1, $this->trashBackend->listTrashFolder($normalTrashFolder));

		$this->logout();
	}

	public function testTrashAndRestoreKeepChildHiddenFromUser(): void {
		$this->loginAsUser('manager');
		$folder = $this->managerUserFolder->newFolder("{$this->folderName}/folder");
		$restrictedChild = $folder->newFile('restricted.txt', 'content');
		$this->ruleManager->saveRule($this->createNoReadRule('normal', $restrictedChild->getId()));

		$this->loginAsUser('normal');
		$this->assertFalse($this->normalUserFolder->nodeExists("{$this->folderName}/folder/restricted.txt"));
		$folder = $this->normalUserFolder->get("{$this->folderName}/folder");
		$this->trashBackend->moveToTrash($folder->getStorage(), $folder->getInternalPath());
		$trashItems = $this->trashBackend->listTrashRoot($this->normalUser);
		$this->assertCount(1, $trashItems);
		$this->trashBackend->restoreItem($trashItems[0]);

		$this->loginAsUser('manager');
		$restored = $this->managerUserFolder->get("{$this->folderName}/folder/restricted.txt");
		$this->assertInstanceOf(File::class, $restored);
		$this->assertSame('content', $restored->getContent());
		$this->logout();
	}

	public function testHideDeletedTrashItemInDeletedFolderAcl(): void {
		$this->loginAsUser('manager');

		$folder = $this->managerUserFolder->newFolder("{$this->folderName}/restricted");
		$child = $folder->newFile('file.txt', 'content1');
		$this->ruleManager->saveRule($this->createNoReadRule('normal', $folder->getId()));

		$this->assertTrue($this->managerUserFolder->nodeExists("{$this->folderName}/restricted/file.txt"));
		$this->assertFalse($this->normalUserFolder->nodeExists("{$this->folderName}/restricted/file.txt"));

		$this->trashBackend->moveToTrash($child->getStorage(), $child->getInternalPath());

		$this->assertFalse($this->managerUserFolder->nodeExists("{$this->folderName}/restricted/file.txt"));
		$this->assertFalse($this->normalUserFolder->nodeExists("{$this->folderName}/restricted/file.txt"));

		// only the manager can see the deleted child
		$this->assertCount(1, $this->trashBackend->listTrashRoot($this->managerUser));
		$this->assertCount(0, $this->trashBackend->listTrashRoot($this->normalUser));

		$this->trashBackend->moveToTrash($folder->getStorage(), $folder->getInternalPath());

		// only the manager can see the deleted items
		$this->assertCount(2, $this->trashBackend->listTrashRoot($this->managerUser));
		$this->assertCount(0, $this->trashBackend->listTrashRoot($this->normalUser));

		$this->logout();
	}

	public function testHideDeletedTrashItemInDeletedParentFolderAcl(): void {
		$this->loginAsUser('manager');

		$parent = $this->managerUserFolder->newFolder("{$this->folderName}/parent");
		$folder = $parent->newFolder('restricted');
		$child = $folder->newFile('file.txt', 'content1');
		$this->ruleManager->saveRule($this->createNoReadRule('normal', $folder->getId()));

		$this->assertTrue($this->managerUserFolder->nodeExists("{$this->folderName}/parent/restricted/file.txt"));
		$this->assertFalse($this->normalUserFolder->nodeExists("{$this->folderName}/parent/restricted/file.txt"));

		$this->trashBackend->moveToTrash($child->getStorage(), $child->getInternalPath());

		$this->assertFalse($this->managerUserFolder->nodeExists("{$this->folderName}/restricted/file.txt"));
		$this->assertFalse($this->normalUserFolder->nodeExists("{$this->folderName}/restricted/file.txt"));

		// only the manager can see the deleted child
		$this->assertCount(1, $this->trashBackend->listTrashRoot($this->managerUser));
		$trashFileItem = $this->trashBackend->listTrashRoot($this->managerUser)[0];
		$this->assertNotNull($this->trashBackend->getTrashRootItem($this->managerUser, basename($trashFileItem->getTrashPath())));
		$this->assertNotNull($this->trashBackend->getTrashNodeById($this->managerUser, $child->getId()));
		$this->assertCount(0, $this->trashBackend->listTrashRoot($this->normalUser));
		$this->assertNull($this->trashBackend->getTrashRootItem($this->normalUser, basename($trashFileItem->getTrashPath()))?->getTrashPath());
		$this->assertNull($this->trashBackend->getTrashNodeById($this->normalUser, $child->getId())?->getName());

		$this->trashBackend->moveToTrash($parent->getStorage(), $parent->getInternalPath());
		$this->aclManagerFactory->getACLManager($this->managerUser)->flush();
		$this->aclManagerFactory->getACLManager($this->normalUser)->flush();

		// only the manager can see the deleted child, both can see the deleted parent
		$this->assertCount(2, $this->trashBackend->listTrashRoot($this->managerUser));
		$this->assertNotNull($this->trashBackend->getTrashRootItem($this->managerUser, basename($trashFileItem->getTrashPath())));
		$this->assertNotNull($this->trashBackend->getTrashNodeById($this->managerUser, $child->getId()));
		$this->assertCount(1, $this->trashBackend->listTrashRoot($this->normalUser));
		$this->assertNull($this->trashBackend->getTrashRootItem($this->normalUser, basename($trashFileItem->getTrashPath()))?->getTrashPath());
		$this->assertNull($this->trashBackend->getTrashNodeById($this->normalUser, $child->getId())?->getName());

		$this->logout();
	}

	public function testRemoveTrashedFolderWithRestrictedChild(): void {
		$this->loginAsUser('manager');

		$folder = $this->managerUserFolder->newFolder("{$this->folderName}/folder");
		$child = $folder->newFile('file.txt', 'content');

		$this->trashBackend->moveToTrash($folder->getStorage(), $folder->getInternalPath());
		$this->assertFalse($this->managerUserFolder->nodeExists("{$this->folderName}/folder"));

		// the rule follows the child's file id into the trash, where the storage must not
		// enforce it: the trash backend does its own ACL filtering
		$this->ruleManager->saveRule(new Rule(new UserMapping('user', 'manager'), $child->getId(), Constants::PERMISSION_DELETE, 0));

		$items = $this->trashBackend->listTrashRoot($this->managerUser);
		$this->assertCount(1, $items);

		$this->trashBackend->removeItem($items[0]);

		$this->assertCount(0, $this->trashBackend->listTrashRoot($this->managerUser));
		$this->assertCount(0, $this->trashManager->listTrashForFolders([$this->folderId]));

		$this->logout();
	}

	public function testWrongOriginalLocation(): void {
		$shareManager = Server::get(Share\IManager::class);

		$userA = $this->createUser('A', 'test');
		$userAFolder = Server::get(IRootFolder::class)->getUserFolder('A');

		$userB = $this->createUser('B', 'test');
		$userBFolder = Server::get(IRootFolder::class)->getUserFolder('B');

		$groupBackend = Server::get(Database::class);
		$groupBackend->createGroup('C');
		$groupBackend->addToGroup('A', 'C');
		$groupBackend->addToGroup('B', 'C');
		$this->assertCount(2, $groupBackend->usersInGroup('C'));

		$groupFolderId = $this->folderManager->createFolder('D');
		$this->folderManager->setFolderACL($groupFolderId, true);
		$this->folderManager->addApplicableGroup($groupFolderId, 'C');
		$this->folderManager->setGroupPermissions($groupFolderId, 'C', Constants::PERMISSION_ALL);
		$this->assertInstanceOf(Folder::class, $userAFolder->get('D'));
		$this->assertInstanceOf(Folder::class, $userBFolder->get('D'));

		$this->loginAsUser('A');
		$userAFolder->newFolder('D/E/F');
		$userAFolder->newFile('D/E/F/G', 'foo');

		$this->ruleManager->saveRule(new Rule(new UserMapping('group', 'C'), $userAFolder->get('D/E')->getId(), Constants::PERMISSION_READ, 0));
		$this->ruleManager->saveRule(new Rule(new UserMapping('user', 'A'), $userAFolder->get('D/E')->getId(), Constants::PERMISSION_ALL, Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE | Constants::PERMISSION_CREATE));
		$this->ruleManager->saveRule(new Rule(new UserMapping('user', 'A'), $userAFolder->get('D/E/F')->getId(), Constants::PERMISSION_ALL, Constants::PERMISSION_ALL));

		$folderShare = $shareManager->newShare();
		$folderShare->setShareType(Share\IShare::TYPE_USER);
		$folderShare->setSharedWith('B');
		$folderShare->setSharedBy('A');
		$folderShare->setPermissions(Constants::PERMISSION_ALL);
		$folderShare->setNode($userAFolder->get('D/E/F'));
		$folderShare = $shareManager->createShare($folderShare);
		$this->assertNotEmpty($folderShare->getId());

		$fileShare = $shareManager->newShare();
		$fileShare->setShareType(Share\IShare::TYPE_USER);
		$fileShare->setSharedWith('B');
		$fileShare->setSharedBy('A');
		$fileShare->setPermissions(19);
		$fileShare->setNode($userAFolder->get('D/E/F/G'));
		$fileShare = $shareManager->createShare($fileShare);
		$this->assertNotEmpty($fileShare->getId());

		$this->loginAsUser('B');
		$this->assertTrue($userBFolder->get('F/G')->isDeletable());
		$userBFolder->get('F/G')->delete();

		$this->assertFalse($userAFolder->nodeExists('D/E/F/G'));

		$trashedOfUserA = $this->trashBackend->listTrashRoot($userA);
		$this->assertCount(1, $trashedOfUserA);
		// Ensure original location inside share is correct
		$this->assertSame('D/E/F/G', $trashedOfUserA[0]->getOriginalLocation());

		$trashedOfUserB = $this->trashBackend->listTrashRoot($userB);
		// Deleting share only unshares it, so no trash here
		$this->assertCount(0, $trashedOfUserB);

		// Restoring to original location works
		$this->trashBackend->restoreItem($trashedOfUserA[0]);
		$this->assertTrue($userAFolder->nodeExists('D/E/F/G'));

		$this->folderManager->removeFolder($groupFolderId);
		$groupBackend->deleteGroup('C');
	}

	public function testMoveToTrashSameNameDifferentSubfolders(): void {
		$this->loginAsUser('manager');

		// Create two subfolders each containing a file with the same name
		$folderA = $this->managerUserFolder->newFolder("{$this->folderName}/SubA");
		$folderB = $this->managerUserFolder->newFolder("{$this->folderName}/SubB");
		$fileA = $folderA->newFile('Readme.md', 'content A');
		$fileB = $folderB->newFile('Readme.md', 'content B');

		$this->assertTrue($this->managerUserFolder->nodeExists("{$this->folderName}/SubA/Readme.md"));
		$this->assertTrue($this->managerUserFolder->nodeExists("{$this->folderName}/SubB/Readme.md"));

		// Wait for the start of a new second so both deletes land in the same
		// second and deterministically exercise the retry path.
		$now = time();
		while (time() === $now) {
			usleep(10000);
		}

		// Delete both files — they share the same base name within the same
		// group folder which previously triggered a unique constraint violation
		// on (folder_id, name, deleted_time) when both deletes hit the same second.
		$this->trashBackend->moveToTrash($fileA->getStorage(), $fileA->getInternalPath());
		$this->trashBackend->moveToTrash($fileB->getStorage(), $fileB->getInternalPath());

		$this->assertFalse($this->managerUserFolder->nodeExists("{$this->folderName}/SubA/Readme.md"));
		$this->assertFalse($this->managerUserFolder->nodeExists("{$this->folderName}/SubB/Readme.md"));

		// Both files must appear in the trash
		$trashItems = $this->trashBackend->listTrashRoot($this->managerUser);
		$this->assertCount(2, $trashItems, 'Both Readme.md files should be in the trash');

		// The two trash entries must have distinct deleted_time values
		$times = array_map(fn (ITrashItem $item): int => $item->getDeletedTime(), $trashItems);
		$this->assertCount(2, array_unique($times), 'Trash entries should have distinct deleted_time values');

		// Verify the DB records exist
		$dbRows = $this->trashManager->listTrashForFolders([$this->folderId]);
		$dbReadmeRows = array_values(array_filter($dbRows, fn (array $row): bool => $row['name'] === 'Readme.md'));
		$this->assertCount(2, $dbReadmeRows, 'Both Readme.md entries should exist in oc_group_folders_trash');

		$this->logout();
	}

	public function testRestoreNoOriginalLocation(): void {
		$folder = $this->managerUserFolder->get($this->folderName);
		$this->assertInstanceOf(Folder::class, $folder);
		$folder->newFolder('folder');
		$folder->newFile('folder/sub', 'foo');

		$node = $folder->get('folder/sub');
		$nodeId = $node->getId();
		$node->delete();

		$this->assertFalse($folder->nodeExists('folder/sub'));

		// Simulate a broken origin location
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->delete('group_folders_trash')
			->where($query->expr()->eq('file_id', $query->createNamedParameter($nodeId, IQueryBuilder::PARAM_INT)))
			->executeStatement();

		$trashedOfUserA = $this->trashBackend->listTrashRoot($this->managerUser);
		$this->assertCount(1, $trashedOfUserA);
		$trashItem = $trashedOfUserA[0];
		$this->assertInstanceOf(GroupTrashItem::class, $trashItem);
		$this->assertSame('', $trashItem->getInternalOriginalLocation());

		// Restoring can't put it in the original location, but it still has a sensible name
		$this->trashBackend->restoreItem($trashItem);
		$this->assertTrue($folder->nodeExists('sub'));
	}

	public function testRestoreDispatchesNodeRestoredEvent(): void {
		$this->loginAsUser('manager');

		/** @var list<NodeRestoredEvent> $events */
		$events = [];
		$listener = function (NodeRestoredEvent $event) use (&$events): void {
			$events[] = $event;
		};
		$eventDispatcher = Server::get(IEventDispatcher::class);
		$eventDispatcher->addListener(NodeRestoredEvent::class, $listener);

		try {
			$file = $this->managerUserFolder->newFile("{$this->folderName}/file.txt", 'content');
			$folder = $this->managerUserFolder->newFolder("{$this->folderName}/folder");
			$folder->newFile('child.txt', 'content');
			$this->trashBackend->moveToTrash($file->getStorage(), $file->getInternalPath());
			$this->trashBackend->moveToTrash($folder->getStorage(), $folder->getInternalPath());

			foreach (['file.txt', 'folder'] as $i => $name) {
				$items = array_values(array_filter(
					$this->trashBackend->listTrashRoot($this->managerUser),
					fn (ITrashItem $item): bool => $item->getName() === $name,
				));
				$this->assertCount(1, $items);
				$this->assertInstanceOf(GroupTrashItem::class, $items[0]);
				$trashPath = "/manager/files_trashbin/groupfolders/{$this->folderId}/" . $items[0]->getTrashNode()->getName();
				$this->trashBackend->restoreItem($items[0]);

				$restored = $this->managerUserFolder->get("{$this->folderName}/$name");
				$this->assertCount($i + 1, $events);
				$target = $events[$i]->getTarget();
				$this->assertSame("/manager/files/{$this->folderName}/$name", $target->getPath());
				$this->assertSame($restored->getId(), $target->getId());
				$this->assertSame($trashPath, $events[$i]->getSource()->getPath());
			}
			$this->assertInstanceOf(File::class, $events[0]->getTarget());
			$this->assertInstanceOf(Folder::class, $events[1]->getTarget());
		} finally {
			$eventDispatcher->removeListener(NodeRestoredEvent::class, $listener);
			$this->logout();
		}
	}

	public function testRestoreDispatchesBeforeNodeRestoredEvent(): void {
		$this->loginAsUser('manager');

		/** @var list<array{BeforeNodeRestoredEvent, bool}> $events event and whether the target existed then */
		$events = [];
		$listener = function (BeforeNodeRestoredEvent $event) use (&$events): void {
			$events[] = [$event, $this->managerUserFolder->nodeExists("{$this->folderName}/" . $event->getTarget()->getName())];
		};
		$eventDispatcher = Server::get(IEventDispatcher::class);
		$eventDispatcher->addListener(BeforeNodeRestoredEvent::class, $listener);

		try {
			$file = $this->managerUserFolder->newFile("{$this->folderName}/file.txt", 'content');
			$folder = $this->managerUserFolder->newFolder("{$this->folderName}/folder");
			$this->trashBackend->moveToTrash($file->getStorage(), $file->getInternalPath());
			$this->trashBackend->moveToTrash($folder->getStorage(), $folder->getInternalPath());

			foreach (['file.txt' => File::class, 'folder' => Folder::class] as $name => $type) {
				$item = $this->getTrashItem($name);
				$trashPath = "/manager/files_trashbin/groupfolders/{$this->folderId}/" . $item->getTrashNode()->getName();
				$this->trashBackend->restoreItem($item);

				$this->assertCount(1, $events, 'dispatched once');
				[$event, $targetExisted] = $events[0];
				$events = [];
				$this->assertSame($trashPath, $event->getSource()->getPath());
				$this->assertSame("/manager/files/{$this->folderName}/$name", $event->getTarget()->getPath());
				$this->assertInstanceOf($type, $event->getTarget());
				$this->assertFalse($targetExisted, 'the event is dispatched before the restore');
			}
		} finally {
			$eventDispatcher->removeListener(BeforeNodeRestoredEvent::class, $listener);
			$this->logout();
		}
	}

	public function testAbortedBeforeNodeRestoredEventKeepsTheItemInTheTrash(): void {
		$this->loginAsUser('manager');

		$restored = 0;
		$abort = function (): void {
			throw new AbortedEventException('not now');
		};
		$countRestored = function () use (&$restored): void {
			$restored++;
		};
		$eventDispatcher = Server::get(IEventDispatcher::class);
		$eventDispatcher->addListener(BeforeNodeRestoredEvent::class, $abort);
		$eventDispatcher->addListener(NodeRestoredEvent::class, $countRestored);

		try {
			$file = $this->managerUserFolder->newFile("{$this->folderName}/file.txt", 'content');
			$this->trashBackend->moveToTrash($file->getStorage(), $file->getInternalPath());
			$item = $this->getTrashItem('file.txt');

			$this->trashBackend->restoreItem($item);

			$this->assertFalse($this->managerUserFolder->nodeExists("{$this->folderName}/file.txt"));
			$this->assertSame(0, $restored, 'no NodeRestoredEvent for an aborted restore');
			$this->getTrashItem('file.txt');
		} finally {
			$eventDispatcher->removeListener(BeforeNodeRestoredEvent::class, $abort);
			$eventDispatcher->removeListener(NodeRestoredEvent::class, $countRestored);
			$this->logout();
		}
	}

	private function getTrashItem(string $name): GroupTrashItem {
		$items = array_values(array_filter(
			$this->trashBackend->listTrashRoot($this->managerUser),
			fn (ITrashItem $item): bool => $item->getName() === $name,
		));
		$this->assertCount(1, $items, "$name is in the trash");
		$this->assertInstanceOf(GroupTrashItem::class, $items[0]);
		return $items[0];
	}

	public function testRestoreSucceedsWhenTheRestoredNodeIsGoneForTheEvent(): void {
		$this->loginAsUser('manager');

		/** @var list<NodeRestoredEvent> $events */
		$events = [];
		$listener = function (NodeRestoredEvent $event) use (&$events): void {
			$events[] = $event;
		};
		$eventDispatcher = Server::get(IEventDispatcher::class);
		$eventDispatcher->addListener(NodeRestoredEvent::class, $listener);

		// Deletes the restored file between the restore and the event, as a concurrent request could
		$restoredFile = "{$this->folderName}/file.txt";
		$trashManager = new class(Server::get(IDBConnection::class), $this->managerUserFolder, $restoredFile) extends TrashManager {
			public function __construct(
				IDBConnection $connection,
				private readonly Folder $userFolder,
				private readonly string $restoredFile,
			) {
				parent::__construct($connection);
			}

			#[\Override]
			public function removeItem(int $folderId, string $name, int $deletedTime): void {
				parent::removeItem($folderId, $name, $deletedTime);
				$this->userFolder->get($this->restoredFile)->delete();
			}
		};
		$trashBackend = new TrashBackend(
			$this->folderManager,
			$trashManager,
			$this->aclManagerFactory,
			Server::get(IRootFolder::class),
			Server::get(LoggerInterface::class),
			Server::get(IUserManager::class),
			Server::get(IUserSession::class),
			Server::get(MountProvider::class),
			Server::get(IMountManager::class),
			Server::get(IStorageFactory::class),
			$eventDispatcher,
		);

		try {
			$file = $this->managerUserFolder->newFile($restoredFile, 'content');
			$this->trashBackend->moveToTrash($file->getStorage(), $file->getInternalPath());

			$trashBackend->restoreItem($this->getTrashItem('file.txt'));

			$this->assertCount(1, $events);
			$target = $events[0]->getTarget();
			$this->assertInstanceOf(NonExistingFile::class, $target);
			$this->assertSame("/manager/files/{$this->folderName}/file.txt", $target->getPath());
		} finally {
			$eventDispatcher->removeListener(NodeRestoredEvent::class, $listener);
			$this->logout();
		}
	}

	public function testRepairMisplacedTrashItems(): void {
		$this->loginAsUser('manager');

		$folder2Id = $this->folderManager->createFolder('gf2');
		$this->folderManager->addApplicableGroup($folder2Id, 'gf_manager');
		$this->folderManager->setGroupPermissions($folder2Id, 'gf_manager', Constants::PERMISSION_ALL);

		$file = $this->managerUserFolder->newFile("{$this->folderName}/foo.txt", 'content');
		$this->trashBackend->moveToTrash($file->getStorage(), $file->getInternalPath());
		$this->assertFalse($this->managerUserFolder->nodeExists("{$this->folderName}/foo.txt"));

		// Simulate the pre-fix bug by calling TrashManager::updateTrashedChildren instead of
		// TrashBackend::updateTrashedChildren
		$this->trashManager->updateTrashedChildren($this->folderId, $folder2Id, 'foo.txt', 'foo.txt');

		$rows = array_values($this->trashManager->listTrashForFolders([$folder2Id]));
		$this->assertCount(1, $rows);
		$this->assertSame('foo.txt', $rows[0]['name']);

		/** @var list<GroupTrashItem> $before */
		$before = $this->trashBackend->listTrashRoot($this->managerUser);
		$this->assertCount(1, $before);
		$this->assertSame('', $before[0]->getInternalOriginalLocation());
		$this->assertSame($this->folderName, $before[0]->getGroupFolderMountPoint());

		$fixed = $this->trashBackend->repairMisplacedTrashItems();
		$this->assertSame(1, $fixed);

		/** @var list<GroupTrashItem> $after */
		$after = $this->trashBackend->listTrashRoot($this->managerUser);
		$this->assertCount(1, $after);
		$this->assertSame('foo.txt', $after[0]->getInternalOriginalLocation());
		$this->assertSame('gf2', $after[0]->getGroupFolderMountPoint());

		// Running the repair again does nothing
		$this->assertSame(0, $this->trashBackend->repairMisplacedTrashItems());

		$folder2 = $this->folderManager->getFolder($folder2Id);
		$this->assertNotNull($folder2);
		$folder2WithPermissions = FolderDefinitionWithPermissions::fromFolder($folder2, $folder2->rootCacheEntry, Constants::PERMISSION_ALL);
		$this->trashBackend->cleanTrashFolder($folder2WithPermissions);
		$this->folderManager->removeFolder($folder2Id);

		$this->logout();
	}

	/**
	 * Leave the item in the state an interrupted delete produces: the file is gone from
	 * storage while its cache entry is still there. Object stores drop the cache entry as
	 * part of unlink(), so it gets restored to reach the same state on every backend.
	 */
	private function removeTrashFileKeepingCacheEntry(Node $node): void {
		$storage = $node->getStorage();
		$internalPath = $node->getInternalPath();
		$cache = $storage->getCache();

		$entry = $cache->get($internalPath);
		$this->assertInstanceOf(ICacheEntry::class, $entry);
		$this->assertTrue($storage->unlink($internalPath));

		if (!$cache->inCache($internalPath)) {
			$cache->put($internalPath, [
				'size' => $entry->getSize(),
				'mtime' => $entry->getMTime(),
				'storage_mtime' => $entry->getStorageMTime(),
				'mimetype' => $entry->getMimeType(),
				'etag' => $entry->getEtag(),
				'permissions' => $entry->getPermissions(),
			]);
		}

		$this->assertTrue($cache->inCache($internalPath));
	}

	public function testExpireWithMissingTrashFile(): void {
		$this->loginAsUser('manager');

		$file = $this->managerUserFolder->newFile("{$this->folderName}/gone.txt", 'content');
		$this->trashBackend->moveToTrash($file->getStorage(), $file->getInternalPath());

		/** @var list<GroupTrashItem> $items */
		$items = $this->trashBackend->listTrashRoot($this->managerUser);
		$this->assertCount(1, $items);

		$this->removeTrashFileKeepingCacheEntry($items[0]->getTrashNode());

		$expiration = $this->createMock(Expiration::class);
		$expiration->method('isExpired')->willReturn(true);
		$this->trashBackend->expire($expiration);

		$this->assertCount(0, $this->trashManager->listTrashForFolders([$this->folderId]));
		$this->assertCount(0, $this->trashBackend->listTrashRoot($this->managerUser));

		$this->logout();
	}

	public function testRemoveItemWithMissingTrashFile(): void {
		$this->loginAsUser('manager');

		$file = $this->managerUserFolder->newFile("{$this->folderName}/gone.txt", 'content');
		$this->trashBackend->moveToTrash($file->getStorage(), $file->getInternalPath());

		/** @var list<GroupTrashItem> $items */
		$items = $this->trashBackend->listTrashRoot($this->managerUser);
		$this->assertCount(1, $items);

		$this->removeTrashFileKeepingCacheEntry($items[0]->getTrashNode());

		$this->trashBackend->removeItem($items[0]);

		$this->assertCount(0, $this->trashManager->listTrashForFolders([$this->folderId]));
		$this->assertCount(0, $this->trashBackend->listTrashRoot($this->managerUser));

		$this->logout();
	}
}
