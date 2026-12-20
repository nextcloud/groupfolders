<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\Mount;

use OC\Files\ObjectStore\PrimaryObjectStoreConfig;
use OCA\GroupFolders\ACL\ACLManagerFactory;
use OCA\GroupFolders\ACL\RuleManager;
use OCA\GroupFolders\Mount\FolderStorageManager;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[Group('DB')]
class FolderStorageManagerTest extends TestCase {
	private const FOLDER_ID = 900001;
	private const SIBLING_ID = 900002;

	private IRootFolder $rootFolder;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->rootFolder = Server::get(IRootFolder::class);
		$this->clean();
	}

	#[\Override]
	protected function tearDown(): void {
		$this->clean();

		parent::tearDown();
	}

	private function clean(): void {
		foreach (['__groupfolders', '__groupfolders/trash', '__groupfolders/versions'] as $parent) {
			foreach ([self::FOLDER_ID, self::SIBLING_ID] as $id) {
				if ($this->rootFolder->nodeExists($parent . '/' . $id)) {
					$this->rootFolder->get($parent . '/' . $id)->delete();
				}
			}
		}
	}

	/**
	 * Every request starts with a new manager, so nothing may be reused between calls.
	 */
	private function createManager(): FolderStorageManager {
		return new FolderStorageManager(
			$this->rootFolder,
			Server::get(IAppConfig::class),
			Server::get(ACLManagerFactory::class),
			Server::get(IConfig::class),
			Server::get(PrimaryObjectStoreConfig::class),
			Server::get(RuleManager::class),
			Server::get(LoggerInterface::class),
		);
	}

	/**
	 * @return array<string, array{'files'|'trash'|'versions', string}>
	 */
	public static function rootJailProvider(): array {
		return [
			'files' => ['files', '__groupfolders'],
			'trash' => ['trash', '__groupfolders/trash'],
			'versions' => ['versions', '__groupfolders/versions'],
		];
	}

	/**
	 * @param 'files'|'trash'|'versions' $type
	 */
	#[DataProvider('rootJailProvider')]
	public function testRootJailCreatesFolder(string $type, string $parentPath): void {
		$storage = $this->createManager()->getBaseStorageForFolder(self::FOLDER_ID, false, type: $type);

		$folder = $this->rootFolder->get($parentPath . '/' . self::FOLDER_ID);
		$this->assertInstanceOf(Folder::class, $folder);
		$this->assertSame($folder->getId(), $storage->getCache()->getId(''));
	}

	/**
	 * @param 'files'|'trash'|'versions' $type
	 */
	#[DataProvider('rootJailProvider')]
	public function testRootJailDoesNotRescanParentWithUnknownSize(string $type, string $parentPath): void {
		$this->createManager()->getBaseStorageForFolder(self::FOLDER_ID, false, type: $type);
		$this->createManager()->getBaseStorageForFolder(self::SIBLING_ID, false, type: $type);

		$cache = $this->rootFolder->get($parentPath)->getStorage()->getCache();
		$siblingPath = $parentPath . '/' . self::SIBLING_ID;
		$paths = array_unique(['__groupfolders', $parentPath, $siblingPath]);
		$etags = [];
		foreach ($paths as $path) {
			$cache->update($cache->getId($path), ['size' => -1, 'etag' => 'unchanged']);
			$etags[$path] = 'unchanged';
		}

		$this->createManager()->getBaseStorageForFolder(self::FOLDER_ID, false, type: $type);

		$newEtags = [];
		foreach ($paths as $path) {
			$entry = $cache->get($path);
			$this->assertInstanceOf(ICacheEntry::class, $entry);
			$newEtags[$path] = $entry->getEtag();
		}
		$this->assertSame($etags, $newEtags);
	}
}
