<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\AuditLog;

use OCA\GroupFolders\AuditLog\Operation;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class OperationTest extends TestCase {
	/**
	 * @return array<string, array{Operation}>
	 */
	public static function operationProvider(): array {
		$cases = [];
		foreach (Operation::cases() as $operation) {
			$cases[$operation->name] = [$operation];
		}
		return $cases;
	}

	#[DataProvider('operationProvider')]
	public function testOperationIdIsValid(Operation $operation): void {
		$this->assertMatchesRegularExpression('/^[a-z][a-z0-9_-]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
		$this->assertStringStartsWith('groupfolders.', $operation->value);
	}

	public function testEventCarriesMessageParametersAndOperation(): void {
		$event = Operation::FolderRenamed->event('The groupfolder with id %d was renamed to "%s"', ['folderId' => 3, 'mountPoint' => 'Team']);

		$this->assertSame('The groupfolder with id %d was renamed to "%s"', $event->getLogMessage());
		$this->assertSame(['folderId' => 3, 'mountPoint' => 'Team'], $event->getParameters());
		$this->assertSame('groupfolders.folder.renamed', $event->getOperation());
		$this->assertFalse($event->getObfuscateParameters());
	}

	public function testNullParameterIsLoggedAsEmptyString(): void {
		$event = Operation::TrashEmptied->event('The trash of the groupfolder with id %d was emptied', ['folderId' => null]);

		$this->assertSame(['folderId' => ''], $event->getParameters());
	}
}
