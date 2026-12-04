<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\TeamSpace;

use OCA\GroupFolders\Folder\FolderDefinition;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Folder\FolderWithMappingsAndCache;
use OCA\GroupFolders\Mount\FolderStorageManager;
use OCA\GroupFolders\TeamSpace\TeamSpaceService;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IScanner;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\Teams\Team;
use OCP\Teams\TeamFolder;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class TeamSpaceServiceTest extends TestCase {
	private FolderManager&MockObject $folderManager;
	private FolderStorageManager&MockObject $folderStorageManager;
	private IAppConfig&MockObject $appConfig;
	private TeamSpaceService $service;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->folderManager = $this->createMock(FolderManager::class);
		$this->folderStorageManager = $this->createMock(FolderStorageManager::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $default,
		);
		$this->service = new TeamSpaceService(
			$this->folderManager,
			$this->folderStorageManager,
			$this->createMock(LoggerInterface::class),
			$this->appConfig,
		);
	}

	private function setParentConfig(string $value): void {
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getValueString')
			->with('groupfolders', TeamSpaceService::CONFIG_PARENT, '')
			->willReturn($value);
		$this->service = new TeamSpaceService(
			$this->folderManager,
			$this->folderStorageManager,
			$this->createMock(LoggerInterface::class),
			$this->appConfig,
		);
	}

	public function testCreateTeamSpaceStoresOnlyTeamSpaceLink(): void {
		$teamSpace = $this->createTeamSpaceFolder();
		$storage = $this->createMock(IStorage::class);
		$scanner = $this->createMock(IScanner::class);
		$this->folderManager->method('createFolder')->with('Engineering')->willReturn(42);
		$this->folderManager->method('getFolder')->with(42)->willReturn($teamSpace);
		$this->folderStorageManager->expects($this->once())->method('getBaseStorageForFolder')->with(42, false, $teamSpace)->willReturn($storage);
		$storage->expects($this->once())->method('is_dir')->with('.system')->willReturn(false);
		$storage->expects($this->once())->method('mkdir')->with('.system')->willReturn(true);
		$storage->expects($this->once())->method('getScanner')->willReturn($scanner);
		$scannedPaths = [];
		$scanner->expects($this->once())->method('scan')->willReturnCallback(
			static function (string $path) use (&$scannedPaths): void {
				$scannedPaths[] = $path;
			},
		);
		$this->folderManager->expects($this->once())->method('setFolderQuota')->with(42, 1024);
		$this->folderManager->expects($this->once())->method('addApplicableGroup')->with(42, 'team-1');
		$this->folderManager->expects($this->once())->method('setManageACL')->with(42, 'circle', 'team-1', true);
		$this->folderManager->expects($this->once())->method('markAsTeamFolder')->with(42);

		$this->assertSame(42, $this->service->createTeamSpace('team-1', 'Engineering', 1024));
		$this->assertSame(['.system'], $scannedPaths);
	}

	public function testCreateTeamSpaceDoesNotRecreateExistingAppDirectory(): void {
		$teamSpace = $this->createTeamSpaceFolder();
		$storage = $this->createMock(IStorage::class);
		$this->folderManager->method('createFolder')->with('Engineering')->willReturn(42);
		$this->folderManager->method('getFolder')->with(42)->willReturn($teamSpace);
		$this->folderStorageManager->method('getBaseStorageForFolder')->with(42, false, $teamSpace)->willReturn($storage);
		$storage->expects($this->once())->method('is_dir')->with('.system')->willReturn(true);
		$storage->expects($this->never())->method('mkdir');
		$storage->expects($this->never())->method('getScanner');

		$this->service->createTeamSpace('team-1', 'Engineering');
	}

	public function testCreateTeamSpaceRollsBackWhenAppDirectoryCannotBeCreated(): void {
		$teamSpace = $this->createTeamSpaceFolder();
		$storage = $this->createMock(IStorage::class);
		$this->folderManager->method('createFolder')->with('Engineering')->willReturn(42);
		$this->folderManager->method('getFolder')->with(42)->willReturn($teamSpace);
		$this->folderManager->method('getFolderIdByTeamCircleId')->with('team-1')->willReturn(null);
		$this->folderStorageManager->method('getBaseStorageForFolder')->with(42, false, $teamSpace)->willReturn($storage);
		$storage->method('is_dir')->with('.system')->willReturn(false);
		$storage->method('mkdir')->with('.system')->willReturn(false);
		$this->folderManager->expects($this->once())->method('markAsGroupFolder')->with(42);
		$this->folderManager->expects($this->once())->method('removeFolder')->with(42);

		$this->expectException(\RuntimeException::class);
		$this->service->createTeamSpace('team-1', 'Engineering');
	}

	public function testUpgradeUsesPublicTeamValue(): void {
		$team = new Team('team-1', 'Engineering', null);
		$teamSpace = $this->createTeamSpaceFolder();
		$storage = $this->createMock(IStorage::class);
		$scanner = $this->createMock(IScanner::class);
		$this->folderManager->method('getFolderIdByTeamCircleId')->with('team-1')->willReturn(null);
		$this->folderManager->method('mountPointExists')->willReturn(false);
		$this->folderManager->expects($this->once())->method('createFolder')->with('Engineering')->willReturn(42);
		$this->folderManager->method('getFolder')->with(42)->willReturn($teamSpace);
		$this->folderStorageManager->method('getBaseStorageForFolder')->with(42, false, $teamSpace)->willReturn($storage);
		$storage->method('is_dir')->with('.system')->willReturn(false);
		$storage->method('mkdir')->with('.system')->willReturn(true);
		$storage->method('getScanner')->willReturn($scanner);
		$this->folderManager->expects($this->once())->method('markAsTeamFolder')->with(42);

		$this->assertSame(42, $this->service->upgradeTeamSpace($team));
	}

	public function testGetTeamSpaceForCircleDoesNotRecreateExistingAppDirectory(): void {
		$teamSpace = $this->createTeamSpaceFolder();
		$storage = $this->createMock(IStorage::class);
		$this->folderManager->method('getFolderIdByTeamCircleId')->with('team-1')->willReturn(42);
		$this->folderManager->method('getFolder')->with(42)->willReturn($teamSpace);
		$this->folderStorageManager->expects($this->once())->method('getBaseStorageForFolder')->with(42, false, $teamSpace)->willReturn($storage);
		$storage->expects($this->once())->method('is_dir')->with('.system')->willReturn(true);
		$storage->expects($this->never())->method('mkdir');
		$storage->expects($this->never())->method('getScanner');

		$folder = $this->service->getTeamSpaceForCircle('team-1');

		$this->assertInstanceOf(TeamFolder::class, $folder);
		$this->assertSame(42, $folder->getId());
		$this->assertSame(0, $folder->getQuota());
	}

	public function testUnlinkKeepsFolderAndResetsTeamFlag(): void {
		$this->folderManager->method('getFolderIdByTeamCircleId')->with('team-1')->willReturn(42);
		$this->folderManager->expects($this->once())->method('markAsGroupFolder')->with(42);
		$this->folderManager->expects($this->once())->method('removeApplicableGroup')->with(42, 'team-1');
		$this->folderManager->expects($this->never())->method('removeFolder');

		$this->assertSame(42, $this->service->unlinkTeamSpace('team-1'));
	}

	public function testUpdateTeamSpaceQuotaReturnsUpdatedFolder(): void {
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
			->willReturn($this->createTeamSpaceFolder());

		$folder = $this->service->updateTeamSpaceQuota('team-1', 1024);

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

	public function testLinkExistingTeamSpaceRequiresExclusiveTeamAssignment(): void {
		$this->folderManager->method('getFolderIdByTeamCircleId')->with('team-1')->willReturn(null);
		$this->folderManager->method('getFoldersForCircle')->with('team-1')->willReturn([
			new FolderDefinition(42, 'Engineering', 0, false, false, 1, 2, []),
		]);
		$this->folderManager->expects($this->once())
			->method('isExclusivelyAssignedToCircle')
			->with(42, 'team-1')
			->willReturn(true);
		$this->folderManager->expects($this->once())
			->method('markAsTeamFolder')
			->with(42);

		$this->service->linkExistingTeamSpace('team-1', 42);
	}

	public function testLinkExistingTeamSpaceRejectsNonExclusiveAssignment(): void {
		$this->folderManager->method('getFolderIdByTeamCircleId')->with('team-1')->willReturn(null);
		$this->folderManager->method('getFoldersForCircle')->with('team-1')->willReturn([
			new FolderDefinition(42, 'Engineering', 0, false, false, 1, 2, []),
		]);
		$this->folderManager->expects($this->once())
			->method('isExclusivelyAssignedToCircle')
			->with(42, 'team-1')
			->willReturn(false);
		$this->folderManager->expects($this->never())->method('markAsTeamFolder');

		$this->expectException(\InvalidArgumentException::class);
		$this->service->linkExistingTeamSpace('team-1', 42);
	}

	public function testPickBaseNameUsesDisplayName(): void {
		$this->assertSame('Engineering', $this->service->pickBaseName(new Team('team-1', 'Engineering', null)));
	}

	public function testSanitizeMountPointStripsControlCharsAndSeparators(): void {
		$this->assertSame('Engineering', $this->service->sanitizeMountPoint("Engi\nnee/rin\\g"));
	}

	public function testSanitizeMountPointNormalizesToNfc(): void {
		$nfd = "Mu\u{0308}nchen";
		$this->assertSame("M\u{00FC}nchen", $this->service->sanitizeMountPoint($nfd));
	}

	public function testSanitizeMountPointRejectsDotNames(): void {
		$this->assertSame('', $this->service->sanitizeMountPoint('..'));
		$this->assertSame('', $this->service->sanitizeMountPoint('.'));
	}

	public function testGenerateUniqueMountPointWithoutParent(): void {
		$this->folderManager->method('getAllFolders')->willReturn([]);
		$this->folderManager->method('mountPointExists')->willReturn(false);

		$this->assertSame('Engineering', $this->service->generateUniqueMountPoint('Engineering'));
	}

	public function testGenerateUniqueMountPointPrependsParent(): void {
		$this->setParentConfig('/Teams//Sub\\');
		$this->folderManager->method('getAllFolders')->willReturn([]);
		$this->folderManager->expects($this->once())
			->method('mountPointExists')
			->with('Teams/Sub/Engineering')
			->willReturn(false);

		$this->assertSame('Teams/Sub/Engineering', $this->service->generateUniqueMountPoint('Engi/neering'));
	}

	public function testGenerateUniqueMountPointAvoidsExistingBasename(): void {
		$this->setParentConfig('Teams');
		// A root folder "Engineering" exists, so "Teams/Engineering" would clash in the DAV home
		$this->folderManager->method('getAllFolders')->willReturn([
			1 => new FolderDefinition(1, 'Engineering', 0, false, false, 1, 2, []),
			2 => new FolderDefinition(2, 'Other/Engineering (1)', 0, false, false, 3, 4, []),
		]);
		$this->folderManager->method('mountPointExists')->willReturn(false);

		$this->assertSame('Teams/Engineering (2)', $this->service->generateUniqueMountPoint('Engineering'));
	}

	public function testGenerateUniqueMountPointComparesBasenamesInNfc(): void {
		$this->setParentConfig('Teams');
		$this->folderManager->method('getAllFolders')->willReturn([
			1 => new FolderDefinition(1, "Mu\u{0308}nchen", 0, false, false, 1, 2, []),
		]);
		$this->folderManager->method('mountPointExists')->willReturn(false);

		$this->assertSame("Teams/M\u{00FC}nchen (1)", $this->service->generateUniqueMountPoint("M\u{00FC}nchen"));
	}

	public function testUpgradeCreatesFolderBelowParent(): void {
		$this->setParentConfig('Teams');
		$team = new Team('team-1', 'Engineering', null);
		$teamSpace = $this->createTeamSpaceFolder();
		$storage = $this->createMock(IStorage::class);
		$this->folderManager->method('getFolderIdByTeamCircleId')->with('team-1')->willReturn(null);
		$this->folderManager->method('getAllFolders')->willReturn([]);
		$this->folderManager->method('mountPointExists')->willReturn(false);
		$this->folderManager->expects($this->once())->method('createFolder')->with('Teams/Engineering')->willReturn(42);
		$this->folderManager->method('getFolder')->with(42)->willReturn($teamSpace);
		$this->folderStorageManager->method('getBaseStorageForFolder')->willReturn($storage);
		$storage->method('is_dir')->with('.system')->willReturn(true);
		$this->folderManager->expects($this->once())->method('markAsTeamFolder')->with(42);

		$this->assertSame(42, $this->service->upgradeTeamSpace($team));
	}

	private function createTeamSpaceFolder(): FolderWithMappingsAndCache {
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
}
