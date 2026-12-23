<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Mount;

use RuntimeException;

/**
 * Moves the directories of a group folder on disk from the root-jail layout to the separate-storage layout.
 *
 * The new layout is assembled in a journal directory next to the group folder, which is only removed by finish().
 * As long as it exists, revert() can restore the root-jail layout from any intermediate state.
 */
class LocalLayoutMigration {
	private readonly string $folderPath;
	private readonly string $journalPath;
	private readonly string $stagingPath;
	private readonly string $readyPath;

	public function __construct(
		private readonly string $basePath,
		private readonly int $folderId,
	) {
		$this->folderPath = $basePath . '/' . $folderId;
		$this->journalPath = $basePath . '/' . $folderId . '.migration';
		$this->stagingPath = $this->journalPath . '/staging';
		$this->readyPath = $this->journalPath . '/ready';
	}

	private function getOldPath(string $type): string {
		return $type === 'files' ? $this->folderPath : $this->basePath . '/' . $type . '/' . $this->folderId;
	}

	public function isPending(): bool {
		return is_dir($this->journalPath);
	}

	/**
	 * @return string|null the reason why the directories can't be moved
	 */
	public function getBlocker(): ?string {
		if (!is_dir($this->folderPath)) {
			return 'the directory ' . $this->folderPath . ' does not exist';
		}

		foreach (['files', 'trash', 'versions'] as $type) {
			if (is_link($this->getOldPath($type))) {
				return $this->getOldPath($type) . ' is a symbolic link';
			}
		}

		return null;
	}

	public function hasDirectory(string $type): bool {
		return is_dir($this->getOldPath($type));
	}

	public function apply(): void {
		$this->createDirectory($this->journalPath);
		$this->createDirectory($this->stagingPath);

		foreach (['trash', 'versions', 'files'] as $type) {
			if ($this->hasDirectory($type)) {
				$this->rename($this->getOldPath($type), $this->stagingPath . '/' . $type);
			} else {
				$this->createDirectory($this->stagingPath . '/' . $type);
			}
		}

		$this->createDirectory($this->readyPath);
		$this->rename($this->stagingPath, $this->folderPath);
	}

	public function revert(): void {
		if (!$this->isPending()) {
			return;
		}

		if (is_dir($this->readyPath) && !is_dir($this->stagingPath)) {
			$this->rename($this->folderPath, $this->stagingPath);
		}

		foreach (['files', 'trash', 'versions'] as $type) {
			$stagedPath = $this->stagingPath . '/' . $type;
			if (!is_dir($stagedPath)) {
				continue;
			}

			if (!is_dir(dirname($this->getOldPath($type))) && @rmdir($stagedPath)) {
				// the directory only exists because of the migration
				continue;
			}
			$this->rename($stagedPath, $this->getOldPath($type));
		}

		$this->removeJournal();
	}

	public function finish(): void {
		if ($this->isPending()) {
			$this->removeJournal();
		}
	}

	private function removeJournal(): void {
		foreach ([$this->readyPath, $this->stagingPath, $this->journalPath] as $path) {
			if (is_dir($path) && !@rmdir($path)) {
				throw new RuntimeException('Failed to remove ' . $path);
			}
		}
	}

	private function createDirectory(string $path): void {
		if (!@mkdir($path)) {
			throw new RuntimeException('Failed to create ' . $path);
		}
	}

	private function rename(string $source, string $target): void {
		if (file_exists($target)) {
			throw new RuntimeException('Failed to move ' . $source . ', ' . $target . ' already exists');
		}
		if (!@rename($source, $target)) {
			throw new RuntimeException('Failed to move ' . $source . ' to ' . $target);
		}
	}
}
