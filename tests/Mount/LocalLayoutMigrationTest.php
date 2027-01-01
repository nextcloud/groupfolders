<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\Mount;

use OCA\GroupFolders\Mount\LocalLayoutMigration;
use OCP\ITempManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\TestCase;

class LocalLayoutMigrationTest extends TestCase {
	private const ROOT_JAIL_LAYOUT = [
		'1',
		'1/a.txt',
		'1/files',
		'1/files/nested.txt',
		'10',
		'10/other.txt',
		'trash',
		'trash/1',
		'trash/1/b.txt.d123',
		'versions',
		'versions/1',
	];

	private const SEPARATE_LAYOUT = [
		'1',
		'1/files',
		'1/files/a.txt',
		'1/files/files',
		'1/files/files/nested.txt',
		'1/trash',
		'1/trash/b.txt.d123',
		'1/versions',
		'10',
		'10/other.txt',
		'trash',
		'versions',
	];

	private string $basePath;
	private LocalLayoutMigration $layout;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$basePath = Server::get(ITempManager::class)->getTemporaryFolder();
		$this->assertIsString($basePath);
		$this->basePath = rtrim($basePath, '/');
		$this->layout = new LocalLayoutMigration($this->basePath, 1);

		foreach (self::ROOT_JAIL_LAYOUT as $path) {
			if (str_contains($path, '.')) {
				file_put_contents($this->basePath . '/' . $path, $path);
			} else {
				mkdir($this->basePath . '/' . $path);
			}
		}
	}

	/**
	 * @return list<string>
	 */
	private function listPaths(): array {
		$paths = [];
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($this->basePath, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
			\RecursiveIteratorIterator::SELF_FIRST,
		);
		/** @var string $path */
		foreach ($iterator as $path) {
			$paths[] = substr($path, strlen($this->basePath) + 1);
		}
		sort($paths);

		return $paths;
	}

	public function testApply(): void {
		$this->layout->apply();
		$this->assertTrue($this->layout->isPending());
		$this->layout->finish();

		$this->assertFalse($this->layout->isPending());
		$this->assertSame(self::SEPARATE_LAYOUT, $this->listPaths());
		$this->assertSame('1/a.txt', file_get_contents($this->basePath . '/1/files/a.txt'));
	}

	public function testApplyWithoutTrashAndVersions(): void {
		unlink($this->basePath . '/trash/1/b.txt.d123');
		foreach (['trash/1', 'trash', 'versions/1', 'versions'] as $path) {
			rmdir($this->basePath . '/' . $path);
		}
		$before = $this->listPaths();

		$this->layout->apply();
		$this->assertDirectoryExists($this->basePath . '/1/trash');
		$this->assertDirectoryExists($this->basePath . '/1/versions');

		$this->layout->revert();
		$this->assertSame($before, $this->listPaths());
	}

	/**
	 * @return array<string, array{int}>
	 */
	public static function interruptedStepProvider(): array {
		return [
			'journal created' => [1],
			'staging created' => [2],
			'trash moved' => [3],
			'versions moved' => [4],
			'files moved' => [5],
			'ready' => [6],
			'moved to the final location' => [7],
		];
	}

	#[DataProvider('interruptedStepProvider')]
	public function testRevertAfterInterruption(int $lastStep): void {
		$steps = [
			fn (): bool => mkdir($this->basePath . '/1.migration'),
			fn (): bool => mkdir($this->basePath . '/1.migration/staging'),
			fn (): bool => rename($this->basePath . '/trash/1', $this->basePath . '/1.migration/staging/trash'),
			fn (): bool => rename($this->basePath . '/versions/1', $this->basePath . '/1.migration/staging/versions'),
			fn (): bool => rename($this->basePath . '/1', $this->basePath . '/1.migration/staging/files'),
			fn (): bool => mkdir($this->basePath . '/1.migration/ready'),
			fn (): bool => rename($this->basePath . '/1.migration/staging', $this->basePath . '/1'),
		];
		foreach (array_slice($steps, 0, $lastStep) as $step) {
			$this->assertTrue($step());
		}

		$this->layout->revert();

		$this->assertSame(self::ROOT_JAIL_LAYOUT, $this->listPaths());
	}

	public function testBlockedBySymbolicLink(): void {
		$this->assertNull($this->layout->getBlocker());

		rename($this->basePath . '/1', $this->basePath . '/elsewhere');
		symlink($this->basePath . '/elsewhere', $this->basePath . '/1');

		$this->assertNotNull($this->layout->getBlocker());
	}

	public function testApplyFailsWhileJournalExists(): void {
		file_put_contents($this->basePath . '/1.migration', '');

		$this->expectException(RuntimeException::class);
		$this->layout->apply();
	}
}
