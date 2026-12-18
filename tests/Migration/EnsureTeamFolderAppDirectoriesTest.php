<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\Migration;

use OCA\GroupFolders\Folder\FolderDefinition;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Migration\EnsureTeamFolderAppDirectories;
use OCA\GroupFolders\TeamFolder\TeamFolderAppDirectory;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class EnsureTeamFolderAppDirectoriesTest extends TestCase {
	public function testRepairsTeamFoldersOnce(): void {
		$folders = [
			new FolderDefinition(42, 'Engineering', 0, false, false, 1, 2, [], FolderDefinition::MANAGED_BY_TEAMS),
			new FolderDefinition(43, 'Operations', 0, false, false, 1, 3, ['separate-storage' => true], FolderDefinition::MANAGED_BY_TEAMS),
		];
		$folderManager = $this->createMock(FolderManager::class);
		$folderManager->expects($this->once())->method('getTeamFolders')->willReturn($folders);
		$appDirectory = $this->createMock(TeamFolderAppDirectory::class);
		$repaired = [];
		$appDirectory->expects($this->exactly(2))->method('ensureExists')
			->willReturnCallback(static function (FolderDefinition $folder) use (&$repaired): void {
				$repaired[] = $folder;
			});
		$appConfig = $this->createMock(IAppConfig::class);
		$complete = false;
		$appConfig->method('getValueBool')->with('groupfolders', 'ensured_team_folder_app_directories')->willReturnCallback(static function () use (&$complete): bool {
			return $complete;
		});
		$appConfig->expects($this->once())->method('setValueBool')->with('groupfolders', 'ensured_team_folder_app_directories', true)
			->willReturnCallback(function () use (&$complete, &$repaired, $folders): bool {
				$this->assertSame($folders, $repaired);
				$complete = true;
				return true;
			});
		$repair = new EnsureTeamFolderAppDirectories($folderManager, $appDirectory, $appConfig);
		$output = $this->createMock(IOutput::class);

		$repair->run($output);
		$repair->run($output);
	}

	public function testFailedRepairContinuesAndIsNotMarkedComplete(): void {
		$broken = new FolderDefinition(42, 'Engineering', 0, false, false, 1, 2, [], FolderDefinition::MANAGED_BY_TEAMS);
		$healthy = new FolderDefinition(43, 'Operations', 0, false, false, 1, 3, [], FolderDefinition::MANAGED_BY_TEAMS);
		$folderManager = $this->createMock(FolderManager::class);
		$folderManager->method('getTeamFolders')->willReturn([$broken, $healthy]);
		$appDirectory = $this->createMock(TeamFolderAppDirectory::class);
		$repaired = [];
		$appDirectory->expects($this->exactly(2))->method('ensureExists')
			->willReturnCallback(static function (FolderDefinition $folder) use ($broken, &$repaired): void {
				if ($folder === $broken) {
					throw new \RuntimeException('Storage unavailable');
				}
				$repaired[] = $folder;
			});
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn(false);
		$appConfig->expects($this->never())->method('setValueBool');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')
			->with('Could not repair the app directory for team folder 42: Storage unavailable');

		(new EnsureTeamFolderAppDirectories($folderManager, $appDirectory, $appConfig))->run($output);

		$this->assertSame([$healthy], $repaired);
	}
}
