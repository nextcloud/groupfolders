<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\Command;

use OCA\GroupFolders\Command\ListCommand;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Folder\FolderWithMappingsAndCache;
use OCP\Console\IOutput;
use OCP\Console\OutputFormat;
use OCP\Constants;
use OCP\Files\Cache\ICacheEntry;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class ListCommandTest extends TestCase {
	/**
	 * @return array<string, array{int, string}>
	 */
	public static function permissionsProvider(): array {
		return [
			'none' => [0, 'none'],
			'read' => [Constants::PERMISSION_READ, 'read'],
			'read write share' => [Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE | Constants::PERMISSION_CREATE | Constants::PERMISSION_SHARE, 'read, write, share'],
			'all' => [Constants::PERMISSION_ALL, 'read, write, share, delete'],
		];
	}

	#[DataProvider('permissionsProvider')]
	public function testTableListsGroupPermissions(int $permissions, string $expected): void {
		$folderManager = $this->createMock(FolderManager::class);
		$folderManager->method('getAllFoldersWithSize')->willReturn([
			new FolderWithMappingsAndCache(
				1,
				'Folder',
				-3,
				false,
				false,
				1,
				2,
				[],
				['admin' => ['displayName' => 'admin', 'permissions' => $permissions, 'type' => 'group']],
				[],
				$this->createMock(ICacheEntry::class),
			),
		]);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('search')->willReturn([]);

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())
			->method('writeTableInOutputFormat')
			->with($this->callback(fn (array $rows): bool => array_column($rows, 'Groups') === ['admin: ' . $expected]));

		$command = new ListCommand($folderManager, $groupManager, $this->createMock(IUserManager::class));
		$command($output, OutputFormat::Plain);
	}
}
