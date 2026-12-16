<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\TeamFolder;

use OCA\GroupFolders\Folder\FolderDefinition;
use OCA\GroupFolders\Mount\FolderStorageManager;

class TeamFolderAppDirectory {
	private const string APP_DIRECTORY_NAME = '.system';

	public function __construct(
		private readonly FolderStorageManager $folderStorageManager,
	) {
	}

	public function ensureExists(FolderDefinition $folder): void {
		$storage = $this->folderStorageManager->getBaseStorageForFolder(
			$folder->id,
			$folder->useSeparateStorage(),
			$folder,
		);
		$path = self::APP_DIRECTORY_NAME;
		$exists = $storage->is_dir($path);
		if (!$exists && ($storage->file_exists($path) || !$storage->mkdir($path))) {
			throw new \RuntimeException('Could not create ' . $path . ' for team folder ' . $folder->id);
		}

		$cache = $storage->getCache();
		if (!$exists || !$cache->inCache($path)) {
			$storage->getScanner()->scan($path);
			if (!$cache->inCache($path)) {
				throw new \RuntimeException('Could not index ' . $path . ' for team folder ' . $folder->id);
			}
		}
	}
}
