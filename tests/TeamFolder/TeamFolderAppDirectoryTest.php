<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\TeamFolder;

use OCA\GroupFolders\Folder\FolderDefinition;
use OCA\GroupFolders\Mount\FolderStorageManager;
use OCA\GroupFolders\TeamFolder\TeamFolderAppDirectory;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\IScanner;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\TestCase;

class TeamFolderAppDirectoryTest extends TestCase {
	/**
	 * @return array<string, array{bool, bool, bool}>
	 */
	public static function directoryStates(): array {
		return [
			'missing directory in shared storage' => [false, false, false],
			'unindexed directory in separate storage' => [true, true, false],
			'already indexed directory' => [true, true, true],
		];
	}

	/**
	 * @dataProvider directoryStates
	 */
	public function testEnsuresDirectoryIsPresentAndIndexed(bool $separateStorage, bool $exists, bool $indexed): void {
		$folder = new FolderDefinition(42, 'Engineering', 0, false, false, 1, 2, ['separate-storage' => $separateStorage]);
		$storage = $this->createMock(IStorage::class);
		$storageManager = $this->createMock(FolderStorageManager::class);
		$storageManager->expects($this->once())->method('getBaseStorageForFolder')->with(42, $separateStorage, $folder)->willReturn($storage);
		$cache = $this->createMock(ICache::class);
		$scanner = $this->createMock(IScanner::class);

		$storage->method('is_dir')->with('.system')->willReturn($exists);
		$storage->method('file_exists')->with('.system')->willReturn($exists);
		$storage->expects($exists ? $this->never() : $this->once())->method('mkdir')->with('.system')->willReturn(true);
		$storage->method('getCache')->willReturn($cache);
		$cache->method('inCache')->with('.system')->willReturnCallback(static function () use (&$indexed): bool {
			return $indexed;
		});
		$storage->method('getScanner')->willReturn($scanner);
		$scanner->expects($indexed ? $this->never() : $this->once())->method('scan')->with('.system')
			->willReturnCallback(static function () use (&$indexed): void {
				$indexed = true;
			});

		(new TeamFolderAppDirectory($storageManager))->ensureExists($folder);
	}

	public function testDoesNotOverwriteAFileAtTheReservedPath(): void {
		$folder = new FolderDefinition(42, 'Engineering', 0, false, false, 1, 2, []);
		$storageManager = $this->createMock(FolderStorageManager::class);
		$storage = $this->createMock(IStorage::class);
		$storageManager->method('getBaseStorageForFolder')->willReturn($storage);
		$storage->method('is_dir')->with('.system')->willReturn(false);
		$storage->method('file_exists')->with('.system')->willReturn(true);
		$storage->expects($this->never())->method('mkdir');
		$storage->expects($this->never())->method('getScanner');

		$this->expectException(\RuntimeException::class);
		(new TeamFolderAppDirectory($storageManager))->ensureExists($folder);
	}

	public function testFailsWhenScanningDoesNotIndexTheDirectory(): void {
		$folder = new FolderDefinition(42, 'Engineering', 0, false, false, 1, 2, []);
		$storageManager = $this->createMock(FolderStorageManager::class);
		$storage = $this->createMock(IStorage::class);
		$storageManager->method('getBaseStorageForFolder')->willReturn($storage);
		$storage->method('is_dir')->with('.system')->willReturn(true);
		$cache = $this->createMock(ICache::class);
		$cache->method('inCache')->with('.system')->willReturn(false);
		$storage->method('getCache')->willReturn($cache);
		$scanner = $this->createMock(IScanner::class);
		$storage->method('getScanner')->willReturn($scanner);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Could not index .system for team folder 42');
		(new TeamFolderAppDirectory($storageManager))->ensureExists($folder);
	}
}
