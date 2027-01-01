<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\TeamFolder;

use OCA\GroupFolders\AuditLog\Operation;
use OCA\GroupFolders\Folder\FolderDefinition;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Folder\FolderWithMappingsAndCache;
use OCA\GroupFolders\TeamFolder\TeamFolderAppDirectory;
use OCA\GroupFolders\TeamFolder\TeamFolderService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\ICacheEntry;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Teams\Team;
use OCP\Teams\TeamFolder;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class TeamFolderServiceTest extends TestCase {
	private FolderManager&MockObject $folderManager;
	private TeamFolderAppDirectory&MockObject $appDirectory;
	private IEventDispatcher&MockObject $eventDispatcher;
	private TeamFolderService $service;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->folderManager = $this->createMock(FolderManager::class);
		$this->folderManager->method('trimMountpoint')->willReturnArgument(0);
		$this->appDirectory = $this->createMock(TeamFolderAppDirectory::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->service = new TeamFolderService(
			$this->folderManager,
			$this->appDirectory,
			$this->createMock(LoggerInterface::class),
			$this->eventDispatcher,
		);
	}

	public function testCreateTeamFolderStoresOnlyTeamFolderLink(): void {
		$teamFolder = $this->createTeamFolderFolder();
		$this->folderManager->method('createFolder')->with('Engineering')->willReturn(42);
		$this->folderManager->method('getFolder')->with(42)->willReturn($teamFolder);
		$this->appDirectory->expects($this->once())->method('ensureExists')->with($teamFolder);
		$this->folderManager->expects($this->once())->method('setFolderQuota')->with(42, 1024);
		$this->folderManager->expects($this->once())->method('addApplicableGroup')->with(42, 'team-1');
		$this->folderManager->expects($this->once())->method('setManageACL')->with(42, 'circle', 'team-1', true);
		$this->folderManager->expects($this->once())->method('markAsTeamFolder')->with(42);
		$this->expectAuditEvent(Operation::TeamFolderLinked, ['folderId' => 42, 'circleId' => 'team-1']);

		$this->assertSame(42, $this->service->createTeamFolder('team-1', 'Engineering', 1024));
	}

	public function testCreateTeamFolderRollsBackWhenAppDirectoryCannotBeCreated(): void {
		$teamFolder = $this->createTeamFolderFolder();
		$this->folderManager->method('createFolder')->with('Engineering')->willReturn(42);
		$this->folderManager->method('getFolder')->with(42)->willReturn($teamFolder);
		$this->folderManager->method('getFolderIdByTeamCircleId')->with('team-1')->willReturn(null);
		$this->appDirectory->expects($this->once())->method('ensureExists')->with($teamFolder)
			->willThrowException(new \RuntimeException('Could not create .system'));
		$this->folderManager->expects($this->once())->method('markAsGroupFolder')->with(42);
		$this->folderManager->expects($this->once())->method('removeFolder')->with(42);

		$this->expectException(\RuntimeException::class);
		$this->service->createTeamFolder('team-1', 'Engineering');
	}

	public function testUpgradeUsesPublicTeamValue(): void {
		$team = new Team('team-1', 'Engineering', null);
		$teamFolder = $this->createTeamFolderFolder();
		$this->folderManager->method('getFolderIdByTeamCircleId')->with('team-1')->willReturn(null);
		$this->folderManager->method('mountPointExists')->willReturn(false);
		$this->folderManager->expects($this->once())->method('createFolder')->with('Engineering')->willReturn(42);
		$this->folderManager->method('getFolder')->with(42)->willReturn($teamFolder);
		$this->appDirectory->expects($this->once())->method('ensureExists')->with($teamFolder);
		$this->folderManager->expects($this->once())->method('markAsTeamFolder')->with(42);

		$this->assertSame(42, $this->service->upgradeTeamFolder($team));
	}

	public function testGetTeamFolderForCircleDoesNotAccessStorage(): void {
		$this->folderManager->expects($this->once())->method('getTeamFolderByCircleId')->with('team-1')
			->willReturn(new FolderDefinition(42, 'Engineering', 0, false, false, 1, 99, [], FolderDefinition::MANAGED_BY_TEAMS));
		$this->folderManager->expects($this->never())->method('getFolder');
		$this->appDirectory->expects($this->never())->method('ensureExists');

		$folder = $this->service->getTeamFolderForCircle('team-1');

		$this->assertInstanceOf(TeamFolder::class, $folder);
		$this->assertSame(42, $folder->getId());
		$this->assertSame('Engineering', $folder->getMountPoint());
		$this->assertSame(0, $folder->getQuota());
	}

	public function testGetTeamFolderForCircleReturnsNullForUnlinkedTeam(): void {
		$this->folderManager->method('getTeamFolderByCircleId')->with('team-1')->willReturn(null);
		$this->folderManager->expects($this->never())->method('getFolder');
		$this->appDirectory->expects($this->never())->method('ensureExists');

		$this->assertNull($this->service->getTeamFolderForCircle('team-1'));
	}

	public function testUnlinkKeepsFolderAndResetsTeamFlag(): void {
		$this->folderManager->method('getFolderIdByTeamCircleId')->with('team-1')->willReturn(42);
		$this->folderManager->expects($this->once())->method('markAsGroupFolder')->with(42);
		$this->folderManager->expects($this->once())->method('removeApplicableGroup')->with(42, 'team-1');
		$this->folderManager->expects($this->never())->method('removeFolder');
		$this->expectAuditEvent(Operation::TeamFolderUnlinked, ['folderId' => 42, 'circleId' => 'team-1']);

		$this->assertSame(42, $this->service->unlinkTeamFolder('team-1'));
	}

	public function testUpdateTeamFolderQuotaReturnsUpdatedFolder(): void {
		$this->folderManager->expects($this->once())
			->method('getFolderIdByTeamCircleId')
			->with('team-1')
			->willReturn(42);
		$this->folderManager->expects($this->once())
			->method('setFolderQuota')
			->with(42, 1024);
		$this->folderManager->expects($this->once())
			->method('getFolder')
			->with(42)
			->willReturn($this->createTeamFolderFolder());

		$folder = $this->service->updateTeamFolderQuota('team-1', 1024);

		$this->assertSame(42, $folder->getId());
		$this->assertSame('Engineering', $folder->getMountPoint());
		$this->assertSame(1024, $folder->getQuota());
	}

	public function testGetGroupFoldersForCircleReturnsAllAssignedFolders(): void {
		$this->folderManager->expects($this->once())
			->method('getFoldersForCircle')
			->with('team-1')
			->willReturn([
				new FolderDefinition(42, 'Engineering', 0, false, false, 1, 2, []),
				new FolderDefinition(43, 'Shared projects', 0, false, false, 3, 4, []),
			]);

		$folders = $this->service->getGroupFoldersForCircle('team-1');

		$this->assertSame(42, $folders[0]->getId());
		$this->assertSame('Engineering', $folders[0]->getMountPoint());
		$this->assertSame(43, $folders[1]->getId());
		$this->assertSame('Shared projects', $folders[1]->getMountPoint());
	}

	public function testGetLinkableGroupFoldersRequiresExclusiveTeamAssignment(): void {
		$this->folderManager->expects($this->once())
			->method('getFoldersForCircle')
			->with('team-1')
			->willReturn([
				new FolderDefinition(42, 'Engineering', 0, false, false, 1, 2, []),
				new FolderDefinition(43, 'Shared projects', 0, false, false, 3, 4, []),
			]);
		$this->folderManager->expects($this->exactly(2))
			->method('isExclusivelyAssignedToCircle')
			->willReturnCallback(static fn (int $folderId, string $circleId): bool => $folderId === 42 && $circleId === 'team-1');

		$folders = $this->service->getLinkableGroupFoldersForCircle('team-1');

		$this->assertCount(1, $folders);
		$this->assertSame(42, $folders[0]->getId());
	}

	public function testLinkExistingTeamFolderRequiresExclusiveTeamAssignment(): void {
		$folder = new FolderDefinition(42, 'Engineering', 0, false, false, 1, 2, []);
		$this->folderManager->method('getFolderIdByTeamCircleId')->with('team-1')->willReturn(null);
		$this->folderManager->method('getFoldersForCircle')->with('team-1')->willReturn([$folder]);
		$this->folderManager->expects($this->once())
			->method('isExclusivelyAssignedToCircle')
			->with(42, 'team-1')
			->willReturn(true);
		$this->appDirectory->expects($this->once())->method('ensureExists')->with($folder);
		$this->folderManager->expects($this->once())
			->method('markAsTeamFolder')
			->with(42);
		$this->expectAuditEvent(Operation::TeamFolderLinked, ['folderId' => 42, 'circleId' => 'team-1']);

		$this->service->linkExistingTeamFolder('team-1', 42);
	}

	public function testLinkExistingTeamFolderDoesNotLinkWhenAppDirectoryCannotBeCreated(): void {
		$folder = new FolderDefinition(42, 'Engineering', 0, false, false, 1, 2, []);
		$this->folderManager->method('getFolderIdByTeamCircleId')->with('team-1')->willReturn(null);
		$this->folderManager->method('getFoldersForCircle')->with('team-1')->willReturn([$folder]);
		$this->folderManager->method('isExclusivelyAssignedToCircle')->with(42, 'team-1')->willReturn(true);
		$this->appDirectory->expects($this->once())->method('ensureExists')->with($folder)
			->willThrowException(new \RuntimeException('Could not create .system'));
		$this->folderManager->expects($this->never())->method('markAsTeamFolder');
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->expectException(\RuntimeException::class);
		$this->service->linkExistingTeamFolder('team-1', 42);
	}

	public function testLinkExistingTeamFolderRejectsNonExclusiveAssignment(): void {
		$this->folderManager->method('getFolderIdByTeamCircleId')->with('team-1')->willReturn(null);
		$this->folderManager->method('getFoldersForCircle')->with('team-1')->willReturn([
			new FolderDefinition(42, 'Engineering', 0, false, false, 1, 2, []),
		]);
		$this->folderManager->expects($this->once())
			->method('isExclusivelyAssignedToCircle')
			->with(42, 'team-1')
			->willReturn(false);
		$this->folderManager->expects($this->never())->method('markAsTeamFolder');
		$this->appDirectory->expects($this->never())->method('ensureExists');
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->expectException(\InvalidArgumentException::class);
		$this->service->linkExistingTeamFolder('team-1', 42);
	}

	public function testPickBaseNameUsesDisplayName(): void {
		$this->assertSame('Engineering', $this->service->pickBaseName(new Team('team-1', 'Engineering', null)));
	}

	public function testSanitizeMountPointStripsControlCharsAndSeparators(): void {
		$this->assertSame('Engineering', $this->service->sanitizeMountPoint("Engi\nnee/rin\\g"));
	}

	private function createTeamFolderFolder(): FolderWithMappingsAndCache {
		return new FolderWithMappingsAndCache(
			42,
			'Engineering',
			0,
			false,
			false,
			1,
			99,
			[],
			[],
			[],
			$this->createMock(ICacheEntry::class),
		);
	}

	/**
	 * @param array<string, string|int> $parameters
	 */
	private function expectAuditEvent(Operation $operation, array $parameters): void {
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(static fn (CriticalActionPerformedEvent $event): bool => $event->getOperation() === $operation->value
				&& $event->getParameters() === $parameters));
	}
}
