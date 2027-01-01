<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\Command;

use OCA\GroupFolders\Command\MigrateStorage;
use OCA\GroupFolders\Folder\FolderDefinitionWithMappings;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Mount\FolderStorageManager;
use OCA\GroupFolders\Mount\MountProvider;
use OCA\GroupFolders\Mount\SeparateStorageMigrator;
use OCP\Console\ExitCode;
use OCP\Console\IInput;
use OCP\Console\IOutput;
use OCP\Console\ISignalHandler;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class MigrateStorageTest extends TestCase {
	private FolderManager&MockObject $folderManager;
	private SeparateStorageMigrator&MockObject $migrator;
	private IConfig&MockObject $config;
	private IInput&MockObject $input;
	private MigrateStorage $command;
	/** @var list<mixed> */
	private array $events = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->folderManager = $this->createMock(FolderManager::class);
		$this->migrator = $this->createMock(SeparateStorageMigrator::class);
		$this->config = $this->createMock(IConfig::class);
		$this->input = $this->createMock(IInput::class);
		$this->config->method('setSystemValue')->willReturnCallback(function (string $key, mixed $value): void {
			$this->events[] = [$key => $value];
		});
		$this->folderManager->method('getAllFolders')->willReturn([
			1 => $this->createFolder(1, false),
			2 => $this->createFolder(2, true),
			3 => $this->createFolder(3, false),
		]);

		$this->command = new MigrateStorage(
			$this->folderManager,
			$this->createMock(IRootFolder::class),
			$this->createMock(MountProvider::class),
			$this->createMock(FolderStorageManager::class),
			$this->migrator,
			$this->config,
		);
	}

	private function createFolder(int $id, bool $separateStorage): FolderDefinitionWithMappings {
		return new FolderDefinitionWithMappings($id, "folder $id", -3, false, false, 1, $id + 100, ['separate-storage' => $separateStorage], [], []);
	}

	private function runCommand(?string $folderId = null, bool $all = false, bool $dryRun = false, bool $force = false): ExitCode {
		return ($this->command)(
			$this->createMock(IOutput::class),
			$this->input,
			$this->createMock(ISignalHandler::class),
			$folderId,
			$all,
			$dryRun,
			$force,
		);
	}

	private function recordMigrations(?int $failingFolderId = null): void {
		$this->migrator->method('migrate')->willReturnCallback(function (FolderDefinitionWithMappings $folder) use ($failingFolderId): void {
			$this->events[] = $folder->id;
			if ($folder->id === $failingFolderId) {
				throw new \RuntimeException('failed');
			}
		});
	}

	public function testMigrateAllInMaintenanceMode(): void {
		$this->recordMigrations();

		$this->assertSame(ExitCode::Success, $this->runCommand(all: true, force: true));
		$this->assertSame([['maintenance' => true], 1, 3, ['maintenance' => false]], $this->events);
	}

	public function testFailureDoesNotStopOtherFolders(): void {
		$this->recordMigrations(failingFolderId: 1);

		$this->assertSame(ExitCode::Failure, $this->runCommand(all: true, force: true));
		$this->assertSame([['maintenance' => true], 1, 3, ['maintenance' => false]], $this->events);
	}

	public function testBlockedFoldersAreSkipped(): void {
		$this->recordMigrations();
		$this->migrator->method('getBlocker')->willReturnCallback(fn (FolderDefinitionWithMappings $folder): ?string => $folder->id === 1 ? 'blocked' : null);

		$this->assertSame(ExitCode::Failure, $this->runCommand(all: true, force: true));
		$this->assertSame([['maintenance' => true], 3, ['maintenance' => false]], $this->events);
	}

	public function testDryRunChangesNothing(): void {
		$this->recordMigrations();
		$this->migrator->expects($this->never())->method('recover');

		$this->assertSame(ExitCode::Success, $this->runCommand(all: true, dryRun: true));
		$this->assertSame([], $this->events);
	}

	public function testNothingHappensWithoutConfirmation(): void {
		$this->recordMigrations();
		$this->input->method('confirm')->willReturn(false);

		$this->assertSame(ExitCode::Failure, $this->runCommand(all: true));
		$this->assertSame([], $this->events);
	}

	public function testRequiresFolderOrAll(): void {
		$this->assertSame(ExitCode::Failure, $this->runCommand());
		$this->assertSame(ExitCode::Failure, $this->runCommand('1', all: true));
		$this->assertSame([], $this->events);
	}
}
