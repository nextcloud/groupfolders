<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Command;

use OCA\GroupFolders\Folder\FolderDefinition;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Mount\FolderStorageManager;
use OCA\GroupFolders\Mount\MountProvider;
use OCA\GroupFolders\Mount\SeparateStorageMigrator;
use OCP\Console\Attribute\Argument;
use OCP\Console\Attribute\AsCommand;
use OCP\Console\Attribute\Option;
use OCP\Console\ExitCode;
use OCP\Console\IInput;
use OCP\Console\IOutput;
use OCP\Console\ISignalHandler;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use Throwable;

#[AsCommand(
	name: 'groupfolders:migrate-storage',
	description: 'Move group folders from the root storage to their own separate storage',
)]
class MigrateStorage extends FolderCommand {
	public function __construct(
		FolderManager $folderManager,
		IRootFolder $rootFolder,
		MountProvider $mountProvider,
		FolderStorageManager $folderStorageManager,
		private readonly SeparateStorageMigrator $migrator,
		private readonly IConfig $config,
	) {
		parent::__construct($folderManager, $rootFolder, $mountProvider, $folderStorageManager);
	}

	public function __invoke(
		IOutput $output,
		IInput $input,
		ISignalHandler $signalHandler,
		#[Argument(name: 'folder_id', description: 'Id of the group folder to migrate')]
		?string $folderId = null,
		#[Option(description: 'Migrate all the group folders that are not using a separate storage yet')]
		bool $all = false,
		#[Option(name: 'dry-run', description: 'Only show which group folders would be migrated')]
		bool $dryRun = false,
		#[Option(description: 'Skip confirmation', shortcut: 'f')]
		bool $force = false,
	): ExitCode {
		if (($folderId !== null) === $all) {
			$output->writeln('<error>Either a group folder id or --all needs to be provided</error>');
			return ExitCode::Failure;
		}

		if ($folderId !== null) {
			$folder = $this->getFolder($folderId, $output);
			if ($folder === null) {
				return ExitCode::Failure;
			}
			$folders = [$folder];
		} else {
			$folders = $this->folderManager->getAllFolders();
		}

		$failed = false;
		$migratable = [];
		foreach ($folders as $folder) {
			if ($folder->useSeparateStorage()) {
				if (!$dryRun) {
					$this->migrator->recover($folder);
				}
				if (!$all) {
					$output->writeln("Group folder {$folder->id} already uses a separate storage");
				}
				continue;
			}

			$blocker = $this->migrator->getBlocker($folder);
			if ($blocker !== null) {
				$output->writeln("<error>Group folder {$folder->id} ({$folder->mountPoint}) can not be migrated: $blocker</error>");
				$failed = true;
				continue;
			}

			$output->writeln("Group folder <info>{$folder->id}</info> ({$folder->mountPoint}): {$this->migrator->getEntryCount($folder)} files and folders");
			$migratable[] = $folder;
		}

		if ($migratable === []) {
			$output->writeln('No group folders to migrate');
			return $failed ? ExitCode::Failure : ExitCode::Success;
		}
		if ($dryRun) {
			return $failed ? ExitCode::Failure : ExitCode::Success;
		}

		$output->writeln('<comment>Make sure to have a backup of the database. Maintenance mode is enabled during the migration.</comment>');
		if (!$force && !$input->confirm('Migrate ' . count($migratable) . ' group folder(s)?', false)) {
			return ExitCode::Failure;
		}

		return $this->migrateFolders($migratable, $output, $signalHandler) && !$failed ? ExitCode::Success : ExitCode::Failure;
	}

	/**
	 * @param non-empty-list<FolderDefinition> $folders
	 */
	private function migrateFolders(array $folders, IOutput $output, ISignalHandler $signalHandler): bool {
		$success = true;
		$this->config->setSystemValue('maintenance', true);
		try {
			foreach ($folders as $folder) {
				$signalHandler->abortIfInterrupted();
				try {
					$this->migrator->migrate($folder);
					$output->writeln("Migrated group folder <info>{$folder->id}</info>");
				} catch (Throwable $e) {
					$output->writeln("<error>Failed to migrate group folder {$folder->id}: {$e->getMessage()}</error>");
					$success = false;
				}
			}
		} finally {
			$this->config->setSystemValue('maintenance', false);
		}

		return $success;
	}
}
