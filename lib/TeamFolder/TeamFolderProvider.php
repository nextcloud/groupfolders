<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\TeamFolder;

use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Teams\ITeamFolderProvider;
use OCP\Teams\Team;
use OCP\Teams\TeamFolder;
use OCP\Teams\TeamResource;

class TeamFolderProvider implements ITeamFolderProvider {
	public function __construct(
		private readonly TeamFolderService $service,
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	#[\Override]
	public function getId(): string {
		return 'groupfolders';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Team folders');
	}

	#[\Override]
	public function getIconSvg(): string {
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M10 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-8z"/></svg>';
	}

	#[\Override]
	public function getTeamFolder(string $teamId): ?TeamFolder {
		return $this->service->getTeamFolderForCircle($teamId);
	}

	#[\Override]
	public function createTeamFolder(Team $team, int $quota = 0): TeamFolder {
		$this->service->upgradeTeamFolder($team, $quota);

		$folder = $this->getTeamFolder($team->getId());
		if ($folder === null) {
			throw new \RuntimeException('Created team folder could not be found');
		}

		return $folder;
	}

	/**
	 * @return list<TeamFolder>
	 */
	#[\Override]
	public function getLinkableTeamFolders(string $teamId): array {
		return $this->service->getLinkableGroupFoldersForCircle($teamId);
	}

	#[\Override]
	public function linkTeamFolder(string $teamId, int $folderId): TeamFolder {
		$this->service->linkExistingTeamFolder($teamId, $folderId);

		$folder = $this->getTeamFolder($teamId);
		if ($folder === null) {
			throw new \RuntimeException('Linked team folder could not be found');
		}

		return $folder;
	}

	#[\Override]
	public function updateTeamFolderQuota(string $teamId, int $quota): TeamFolder {
		return $this->service->updateTeamFolderQuota($teamId, $quota);
	}

	#[\Override]
	public function unlinkTeamFolder(string $teamId): ?TeamFolder {
		$folder = $this->getTeamFolder($teamId);
		if ($folder === null) {
			return null;
		}

		$this->service->unlinkTeamFolder($teamId);
		return $folder;
	}

	#[\Override]
	public function removeTeamFolder(string $teamId): bool {
		return $this->service->removeTeamFolder($teamId);
	}

	#[\Override]
	/**
	 * @return list<TeamResource>
	 */
	public function getSharedWith(string $teamId): array {
		$teamFolder = $this->service->getTeamFolderForCircle($teamId);
		$teamFolderId = $teamFolder !== null ? (string)$teamFolder->getId() : null;

		return array_map(function (TeamFolder $folder) use ($teamId, $teamFolderId): TeamResource {
			$url = $teamFolderId !== null && (string)$folder->getId() === $teamFolderId
				? $this->urlGenerator->linkToRouteAbsolute('circles.page.indexpath', ['path' => 'team/' . $teamId])
				: $this->urlGenerator->linkToRouteAbsolute('files.view.index', ['dir' => '/' . $folder->getMountPoint()]);

			return new TeamResource(
				$this,
				(string)$folder->getId(),
				$folder->getMountPoint(),
				$url,
				iconSvg: $this->getIconSvg(),
			);
		}, $this->service->getGroupFoldersForCircle($teamId));
	}

	#[\Override]
	public function isSharedWithTeam(string $teamId, string $resourceId): bool {
		foreach ($this->service->getGroupFoldersForCircle($teamId) as $folder) {
			if ((string)$folder->getId() === $resourceId) {
				return true;
			}
		}

		return false;
	}

	#[\Override]
	/**
	 * @return list<Team>
	 */
	public function getTeamsForResource(string $resourceId): array {
		return [];
	}
}
