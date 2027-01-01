<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Migration;

use OCA\GroupFolders\AppInfo\Application;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\TeamFolder\TeamFolderAppDirectory;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

class EnsureTeamFolderAppDirectories implements IRepairStep {
	private const string COMPLETED = 'ensured_team_folder_app_directories';

	public function __construct(
		private readonly FolderManager $folderManager,
		private readonly TeamFolderAppDirectory $appDirectory,
		private readonly IAppConfig $appConfig,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Ensure team folders have an app directory';
	}

	#[\Override]
	public function run(IOutput $output): void {
		if ($this->appConfig->getValueBool(Application::APP_ID, self::COMPLETED)) {
			return;
		}

		$failed = false;
		foreach ($this->folderManager->getTeamFolders() as $folder) {
			try {
				$this->appDirectory->ensureExists($folder);
			} catch (\Exception $e) {
				$failed = true;
				$output->warning('Could not repair the app directory for team folder ' . $folder->id . ': ' . $e->getMessage());
			}
		}

		if (!$failed) {
			$this->appConfig->setValueBool(Application::APP_ID, self::COMPLETED, true);
		}
	}
}
