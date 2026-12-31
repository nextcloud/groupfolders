<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Mount;

use OC\Files\Cache\Wrapper\CacheWrapper;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\ICacheEntry;

class RootEntryCache extends CacheWrapper {
	public function __construct(
		ICache $cache,
		private ?ICacheEntry $rootEntry = null,
	) {
		parent::__construct($cache);
	}

	#[\Override]
	public function get($file): ICacheEntry|false {
		if ($file === '' && $this->rootEntry) {
			// Clone: FileInfo::addSubEntry() mutates the entry's size in place, which would otherwise accumulate on this cached instance.
			return clone $this->rootEntry;
		}

		return parent::get($file);
	}

	#[\Override]
	public function getId($file): int {
		if ($file === '' && $this->rootEntry) {
			return $this->rootEntry->getId();
		}

		return parent::getId($file);
	}

	#[\Override]
	public function getNumericStorageId(): int {
		// known from the root entry, which spares the query for the storage
		return $this->rootEntry?->getStorageId() ?? parent::getNumericStorageId();
	}

	/**
	 * @param array<string, mixed> $data
	 */
	#[\Override]
	public function update($id, array $data): void {
		$this->rootEntry = null;
		parent::update($id, $data);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	#[\Override]
	public function insert($file, array $data): int {
		$this->rootEntry = null;
		return parent::insert($file, $data);
	}
}
