<?php

declare (strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Trash;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;

/**
 * @psalm-type TrashItemData array{trash_id: int, name: string, deleted_time: int, original_location: string, folder_id: int, file_id: ?int, deleted_by: ?string}
 * @psalm-type TrashRow array{trash_id: int|string, name: string, deleted_time: int|string, original_location: string, folder_id: int|string, file_id: null|int|string, deleted_by: ?string}
 */
class TrashManager {
	public function __construct(
		private readonly IDBConnection $connection,
	) {
	}

	/**
	 * @param TrashRow $row
	 * @return TrashItemData
	 */
	private function rowToTrashItem(array $row): array {
		return [
			'trash_id' => (int)$row['trash_id'],
			'name' => $row['name'],
			'deleted_time' => (int)$row['deleted_time'],
			'original_location' => $row['original_location'],
			'folder_id' => (int)$row['folder_id'],
			'file_id' => (int)$row['file_id'],
			'deleted_by' => $row['deleted_by'] ?? null,
		];
	}

	/**
	 * @param list<TrashRow> $rows
	 * @return array<string, TrashItemData> indexed by "$folderId/$name/$deletedTime"
	 */
	private function rowsToTrashItems(array $rows): array {
		$result = [];
		foreach ($rows as $row) {
			$key = $row['folder_id'] . '/' . $row['name'] . '/' . $row['deleted_time'];
			$result[$key] = $this->rowToTrashItem($row);
		}
		return $result;
	}

	/**
	 * @param int[] $folderIds
	 * @return array<string, TrashItemData> indexed by "$folderId/$name/$deletedTime"
	 */
	public function listTrashItemForFolders(array $folderIds, string $name): array {
		$query = $this->connection->getQueryBuilder();

		$query->select(['trash_id', 'name', 'deleted_time', 'original_location', 'folder_id', 'file_id', 'deleted_by'])
			->from('group_folders_trash')
			->where($query->expr()->in('folder_id', $query->createNamedParameter($folderIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($query->expr()->eq('name', $query->createNamedParameter($name)));

		/** @var list<TrashRow> $rows */
		$rows = $query->executeQuery()->fetchAll();
		return $this->rowsToTrashItems($rows);
	}

	/**
	 * @param int[] $folderIds
	 * @param string[] $originalPaths
	 * @return array<string, TrashItemData> indexed by "$folderId/$name/$deletedTime"
	 */
	public function getOriginalParentsForFolders(array $folderIds, array $originalPaths): array {
		$parents = [];
		foreach ($originalPaths as $originalPath) {
			while ($originalPath !== '') {
				$originalPath = dirname($originalPath);
				if ($originalPath === '.') {
					$originalPath = '';
				}
				$parents[] = $originalPath;
			}
		}

		$query = $this->connection->getQueryBuilder();

		$query->select(['trash_id', 'name', 'deleted_time', 'original_location', 'folder_id', 'file_id', 'deleted_by'])
			->from('group_folders_trash')
			->where($query->expr()->in('folder_id', $query->createNamedParameter($folderIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($query->expr()->in('original_location', $query->createNamedParameter($parents, IQueryBuilder::PARAM_STR_ARRAY)));

		/** @var list<TrashRow> $rows */
		$rows = $query->executeQuery()->fetchAll();
		return $this->rowsToTrashItems($rows);
	}

	/**
	 * @return TrashItemData
	 */
	public function getTrashItemForFileId(int $fileId): array {
		$query = $this->connection->getQueryBuilder();

		$query->select(['trash_id', 'name', 'deleted_time', 'original_location', 'folder_id', 'file_id', 'deleted_by'])
			->from('group_folders_trash')
			->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId)));

		/** @var list<TrashRow> $rows */
		$rows = $query->executeQuery()->fetchAll();

		if (count($rows) > 1) {
			throw new \Exception('Found several lines for the same file_id in oc_group_folders_trash');
		} elseif (count($rows) <= 0) {
			throw new NotFoundException();
		}

		return $this->rowToTrashItem($rows[0]);
	}

	/**
	 * @param int[] $folderIds
	 * @return array<string, TrashItemData> indexed by "$folderId/$name/$deletedTime"
	 */
	public function listTrashForFolders(array $folderIds): array {
		$query = $this->connection->getQueryBuilder();
		$query->select(['trash_id', 'name', 'deleted_time', 'original_location', 'folder_id', 'file_id', 'deleted_by'])
			->from('group_folders_trash')
			->orderBy('deleted_time')
			->where($query->expr()->in('folder_id', $query->createNamedParameter($folderIds, IQueryBuilder::PARAM_INT_ARRAY)));

		/** @var list<TrashRow> $rows */
		$rows = $query->executeQuery()->fetchAll();
		return $this->rowsToTrashItems($rows);
	}

	public function addTrashItem(int $folderId, string $name, int $deletedTime, string $originalLocation, int $fileId, string $deletedBy): void {
		$query = $this->connection->getQueryBuilder();
		$query->insert('group_folders_trash')
			->values([
				'folder_id' => $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT),
				'name' => $query->createNamedParameter($name),
				'deleted_time' => $query->createNamedParameter($deletedTime, IQueryBuilder::PARAM_INT),
				'original_location' => $query->createNamedParameter($originalLocation),
				'file_id' => $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'deleted_by' => $query->createNamedParameter($deletedBy),
			]);
		$query->executeStatement();
	}

	public function getTrashItemByFileId(int $fileId): ?array {
		$query = $this->connection->getQueryBuilder();
		$query->select(['trash_id', 'name', 'deleted_time', 'original_location', 'folder_id', 'deleted_by'])
			->from('group_folders_trash')
			->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));

		return $query->executeQuery()->fetch() ?: null;
	}

	public function getTrashItemByFileName(int $folderId, string $name, int $deletedTime): ?array {
		$query = $this->connection->getQueryBuilder();
		$query->select(['trash_id', 'name', 'deleted_time', 'original_location', 'folder_id', 'deleted_by'])
			->from('group_folders_trash')
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('name', $query->createNamedParameter($name)))
			->andWhere($query->expr()->eq('deleted_time', $query->createNamedParameter($deletedTime, IQueryBuilder::PARAM_INT)));

		return $query->executeQuery()->fetch() ?: null;
	}

	public function removeItem(int $folderId, string $name, int $deletedTime): void {
		$query = $this->connection->getQueryBuilder();
		$query->delete('group_folders_trash')
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('name', $query->createNamedParameter($name)))
			->andWhere($query->expr()->eq('deleted_time', $query->createNamedParameter($deletedTime, IQueryBuilder::PARAM_INT)));
		$query->executeStatement();
	}

	public function emptyTrashbin(int $folderId): void {
		$query = $this->connection->getQueryBuilder();
		$query->delete('group_folders_trash')
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
		$query->executeStatement();
	}

	public function updateTrashedChildren(int $fromFolderId, int $toFolderId, string $fromLocation, string $toLocation): void {
		// Update deep children
		$query = $this->connection->getQueryBuilder();
		$fun = $query->func();
		$sourceLength = mb_strlen($fromLocation);
		$newPathFunction = $fun->concat(
			$query->createNamedParameter($toLocation),
			$fun->substring('original_location', $query->createNamedParameter($sourceLength + 1, IQueryBuilder::PARAM_INT))// +1 for the ending slash
		);
		$query->update('group_folders_trash')
			->set('folder_id', $query->createNamedParameter($toFolderId, IQueryBuilder::PARAM_INT))
			->set('original_location', $newPathFunction)
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($fromFolderId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->like('original_location', $query->createNamedParameter($this->connection->escapeLikeParameter($fromLocation) . '/%')));
		$query->executeStatement();

		// Update direct children
		$query = $this->connection->getQueryBuilder();
		$query->update('group_folders_trash')
			->set('folder_id', $query->createNamedParameter($toFolderId, IQueryBuilder::PARAM_INT))
			->set('original_location', $query->createNamedParameter($toLocation))
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($fromFolderId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('original_location', $query->createNamedParameter($fromLocation, IQueryBuilder::PARAM_STR)));
		$query->executeStatement();
	}

	/**
	 * @return \Generator<array{trash_id: int, name: string, deleted_time: int, original_location: string, folder_id: int, file_id: ?int, deleted_by: ?string}>
	 * @throws \OCP\DB\Exception
	 */
	public function getTrashItemsFromSubfolder(int $fromFolderId, string $fromLocation): \Generator {
		$query = $this->connection->getQueryBuilder();
		$query->select(['trash_id', 'name', 'deleted_time', 'original_location', 'folder_id', 'file_id', 'deleted_by'])
			->from('group_folders_trash')
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($fromFolderId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->orX(
				$query->expr()->eq('original_location', $query->createNamedParameter($fromLocation, IQueryBuilder::PARAM_STR)),
				$query->expr()->like('original_location', $query->createNamedParameter($this->connection->escapeLikeParameter($fromLocation) . '/%')),
			));

		$result = $query->executeQuery();

		foreach ($result->iterateAssociative() as $row) {
			/** @var TrashRow $row */
			yield $this->rowToTrashItem($row);
		}
	}
}
