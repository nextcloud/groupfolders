<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Command;

use OCP\AppFramework\OCS\OCSException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Rename extends FolderCommand {
	protected function configure(): void {
		$this
			->setName('groupfolders:rename')
			->setDescription('Rename group folder')
			->addArgument('folder_id', InputArgument::REQUIRED, 'Id of the folder to rename')
			->addArgument('name', InputArgument::REQUIRED, 'New value name of the folder');
		parent::configure();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$folder = $this->getFolder($input, $output);
		if ($folder === null) {
			return -1;
		}

		/** @var string $name */
		$name = $input->getArgument('name');

		// Check if the new name is valid
		$name = $this->folderManager->trimMountpoint($name);
		if (empty($name)) {
			$output->writeln('<error>Folder name cannot be empty</error>');
			return 1;
		}

		// Check if the name actually changed
		if ($folder->mountPoint === $name) {
			$output->writeln('The name is already set to ' . $name);
			return 0;
		}

		if ($this->folderManager->mountPointExists($name)) {
			$output->writeln('<error>A Folder with the name ' . $name . ' already exists</error>');
			return 1;
		}

		// Rejected team folder renames and name clashes are reported by renameFolder()
		try {
			$this->folderManager->renameFolder($folder->id, $name);
		} catch (OCSException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 1;
		}

		return 0;
	}
}
