<?php

declare (strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Controller;

use OC\AppFramework\OCS\V1Response;
use OCA\GroupFolders\Attribute\RequireGroupFolderAdmin;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Folder\FolderWithMappingsAndCache;
use OCA\GroupFolders\Mount\FolderStorageManager;
use OCA\GroupFolders\ResponseDefinitions;
use OCA\GroupFolders\Service\DelegationService;
use OCA\GroupFolders\Service\FoldersFilter;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;

/**
 * @phpstan-import-type GroupFoldersGroup from ResponseDefinitions
 * @phpstan-import-type GroupFoldersCircle from ResponseDefinitions
 * @phpstan-import-type GroupFoldersUser from ResponseDefinitions
 * @phpstan-import-type GroupFoldersFolder from ResponseDefinitions
 * @phpstan-import-type GroupFoldersAclManage from ResponseDefinitions
 * @phpstan-type GroupFoldersFolderXML = array{
 *     id: int,
 *     mount_point: string,
 *     groups: list<array{
 *         '@group_id': string,
 *         '@permissions': int,
 *         '@display-name': string,
 *         '@type': 'circle'|'group',
 *     }>,
 *     quota: int,
 *     size: int,
 *     acl: bool,
 *     acl_default_no_permission: bool,
 *     manage: list<GroupFoldersAclManage>,
 *     sortIndex?: non-negative-int,
 *     managed_by?: string,
 * }
 */
class FolderController extends OCSController {
	private readonly ?IUser $user;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly FolderManager $manager,
		private readonly IRootFolder $rootFolder,
		IUserSession $userSession,
		private readonly FoldersFilter $foldersFilter,
		private readonly DelegationService $delegationService,
		private readonly IGroupManager $groupManager,
		private readonly FolderStorageManager $folderStorageManager,
	) {
		parent::__construct($appName, $request);
		$this->user = $userSession->getUser();

		$this->registerResponder('xml', fn (DataResponse $data): V1Response => $this->buildOCSResponseXML('xml', $data));
	}

	/**
	 * Regular users can access their own folders, but they only get to see the permission for their own groups
	 *
	 * @param GroupFoldersFolder $folder
	 * @return null|GroupFoldersFolder
	 */
	private function filterNonAdminFolder(array $folder): ?array {
		if ($this->user === null) {
			return null;
		}

		$userGroups = $this->groupManager->getUserGroupIds($this->user);
		$folder['groups'] = array_filter($folder['groups'], static fn (string $group): bool => in_array($group, $userGroups, true), ARRAY_FILTER_USE_KEY);
		$folder['group_details'] = array_filter($folder['group_details'], static fn (string $group): bool => in_array($group, $userGroups, true), ARRAY_FILTER_USE_KEY);
		if ($folder['groups'] !== []) {
			return $folder;
		}

		return null;
	}

	/**
	 * @return GroupFoldersFolder
	 */
	private function formatFolder(FolderWithMappingsAndCache $folder): array {
		return [
			'id' => $folder->id,
			'mount_point' => $folder->mountPoint,
			'quota' => $folder->quota,
			'acl' => $folder->acl,
			'acl_default_no_permission' => $folder->aclDefaultNoPermission,
			'size' => $folder->rootCacheEntry->getSize(),
			'groups' => array_map(fn (array $group): int => $group['permissions'], $folder->groups),
			'group_details' => $folder->groups,
			'manage' => $folder->manage,
			'managed_by' => $folder->managedBy,
		];
	}

	/**
	 * Gets all Groupfolders
	 *
	 * @param bool $applicable Filter by applicable groups
	 * @param non-negative-int $offset Number of items to skip.
	 * @param ?positive-int $limit Number of items to return.
	 * @param 'mount_point'|'quota'|'groups'|'acl' $orderBy The key to order by
	 * @param 'asc'|'desc' $order Sort ascending or descending
	 * @param ?string $mountpoint Only return folders with a given mount point
	 * @param 'all'|'group'|'team' $folderType Only return folders of the given type
	 * @param string $search Return folders whose name contains this case-insensitive text. "%" and "_" are matched literally.
	 * @return DataResponse<Http::STATUS_OK, array<string, GroupFoldersFolder>, array{}>
	 * @throws OCSNotFoundException Storage not found
	 * @throws OCSBadRequestException Wrong limit used
	 *
	 * 200: Groupfolders returned
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/folders')]
	public function getFolders(
		bool $applicable = false,
		int $offset = 0,
		?int $limit = null,
		string $orderBy = 'mount_point',
		string $order = 'asc',
		?string $mountpoint = null,
		string $folderType = 'all',
		string $search = '',
	): DataResponse {
		/**
		 * @phpstan-ignore smallerOrEqual.alwaysFalse, booleanAnd.alwaysFalse
		 */
		if ($limit !== null && $limit <= 0) {
			throw new OCSBadRequestException('The limit must be greater than 0.');
		}

		/**
		 * @phpstan-ignore function.alreadyNarrowedType
		 */
		if (!in_array($orderBy, ['mount_point', 'quota', 'groups', 'acl'], true)) {
			throw new OCSBadRequestException('The orderBy is not allowed.');
		}

		/**
		 * @phpstan-ignore function.alreadyNarrowedType
		 */
		if (!in_array($order, ['asc', 'desc'], true)) {
			throw new OCSBadRequestException('The order is not allowed.');
		}

		$folderType = $this->validateFolderType($folderType);

		$storageId = $this->getRootFolderStorageId();
		if ($storageId === null) {
			throw new OCSNotFoundException();
		}

		$order = strtolower($order) === 'desc' ? \SortDirection::Descending : \SortDirection::Ascending;

		$folders = [];
		$i = 0;
		/** @var string $id */
		foreach ($this->manager->getAllFoldersWithSize($offset, $limit, $orderBy, $order, $mountpoint, $folderType, $search) as $id => $folder) {
			// Make them string-indexed for OpenAPI JSON output
			// JavaScript doesn't preserve JSON object key orders, so we need to manually add this information.
			$folders[(string)$id] = array_merge($this->formatFolder($folder), [
				'sortIndex' => $offset + $i++,
			]);
		}

		$isAdmin = $this->delegationService->isAdminNextcloud() || $this->delegationService->isDelegatedAdmin();
		if ($isAdmin && !$applicable) {
			return new DataResponse($folders);
		}

		if ($this->delegationService->hasOnlyApiAccess()) {
			$folders = $this->foldersFilter->getForApiUser($folders);
		}

		if ($applicable || !$this->delegationService->hasApiAccess()) {
			$folders = array_filter(array_map($this->filterNonAdminFolder(...), $folders));
		}

		return new DataResponse($folders);
	}

	/**
	 * @return 'all'|'group'|'team'
	 * @throws OCSBadRequestException
	 */
	private function validateFolderType(string $folderType): string {
		if (!in_array($folderType, ['all', 'group', 'team'], true)) {
			throw new OCSBadRequestException('The folderType is not allowed.');
		}

		return $folderType;
	}

	/**
	 * Gets a Groupfolder by ID
	 *
	 * @param int $id ID of the Groupfolder
	 * @return DataResponse<Http::STATUS_OK, GroupFoldersFolder, array{}>
	 * @throws OCSNotFoundException Groupfolder not found
	 *
	 * 200: Groupfolder returned
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/folders/{id}', requirements: ['id' => '\d+'])]
	public function getFolder(int $id): DataResponse {
		$storageId = $this->getRootFolderStorageId();
		if ($storageId === null) {
			throw new OCSNotFoundException();
		}

		$folder = $this->checkedGetFolder($id);
		$folder = $this->formatFolder($folder);

		if ($this->delegationService->hasOnlyApiAccess()) {
			$key = trim((string)$id);
			// if the user as api access for this folder, they get to see the full folder info
			$folders = array_values($this->foldersFilter->getForApiUser([$key => $folder]));
			if ($folders === []) {
				// else they only get the normal user filtered view
				$folder = $this->filterNonAdminFolder($folder);
				if ($folder === null) {
					throw new OCSNotFoundException();
				}
			}
		}

		if (!$this->delegationService->hasApiAccess()) {
			$folder = $this->filterNonAdminFolder($folder);
			if ($folder === null) {
				throw new OCSNotFoundException();
			}
		}

		return new DataResponse($folder);
	}

	/**
	 * @throws OCSNotFoundException
	 */
	private function checkedGetFolder(int $id): FolderWithMappingsAndCache {
		$folder = $this->manager->getFolder($id);
		if ($folder === null) {
			throw new OCSNotFoundException('Groupfolder not found');
		}

		return $folder;
	}

	private function checkMountPointExists(string $mountpoint): void {
		$storageId = $this->getRootFolderStorageId();
		if ($storageId === null) {
			throw new OCSNotFoundException('Groupfolder not found');
		}

		if ($this->manager->mountPointExists($mountpoint)) {
			throw new OCSBadRequestException('Mount point already exists');
		}
	}

	private function getRootFolderStorageId(): ?int {
		return $this->rootFolder->getMountPoint()->getNumericStorageId();
	}

	/**
	 * Add a new Groupfolder
	 *
	 * @param string $mountpoint Mountpoint of the new Groupfolder
	 * @param ?string $bucket Overwrite the object store bucket to use for the folder
	 * @param bool $acl_default_no_permission Do not grant any advanced permissions by default
	 * @return DataResponse<Http::STATUS_OK, GroupFoldersFolder, array{}>
	 * @throws OCSNotFoundException Groupfolder not found
	 * @throws OCSBadRequestException Folder already exists
	 *
	 * 200: Groupfolder added successfully
	 */
	#[PasswordConfirmationRequired]
	#[RequireGroupFolderAdmin]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/folders')]
	public function addFolder(string $mountpoint, ?string $bucket = null, bool $acl_default_no_permission = false): DataResponse {
		$mountpoint = $this->manager->trimMountpoint($mountpoint);

		$storageId = $this->rootFolder->getMountPoint()->getNumericStorageId();
		if ($storageId === null) {
			throw new OCSNotFoundException();
		}

		$this->checkMountPointExists($mountpoint);

		$options = [];
		if ($bucket !== null) {
			$options['bucket'] = $bucket;
		}

		$id = $this->manager->createFolder($mountpoint, $options, $acl_default_no_permission);
		$folder = $this->checkedGetFolder($id);

		return new DataResponse($this->formatFolder($folder));
	}

	/**
	 * Remove a Groupfolder
	 *
	 * @param int $id ID of the Groupfolder
	 * @return DataResponse<Http::STATUS_OK, array{success: true}, array{}>
	 * @throws OCSNotFoundException Groupfolder not found
	 *
	 * 200: Groupfolder removed successfully
	 */
	#[PasswordConfirmationRequired]
	#[RequireGroupFolderAdmin]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/folders/{id}')]
	public function removeFolder(int $id): DataResponse {
		$folder = $this->checkedGetFolder($id);

		if ($folder->isTeamSpace()) {
			throw new OCSForbiddenException('This folder belongs to a team and cannot be deleted directly; unlink it from its team first');
		}

		$this->folderStorageManager->deleteStoragesForFolder($folder);
		$this->manager->removeFolder($id);

		return new DataResponse(['success' => true]);
	}

	/**
	 * Set the mount point of a Groupfolder
	 *
	 * @param int $id ID of the Groupfolder
	 * @param string $mountPoint New mount point path
	 * @return DataResponse<Http::STATUS_OK, array{success: true, folder: GroupFoldersFolder}, array{}>
	 * @throws OCSNotFoundException Groupfolder not found
	 * @throws OCSBadRequestException Mount point already exists
	 *
	 * 200: Mount point changed successfully
	 */
	#[PasswordConfirmationRequired]
	#[RequireGroupFolderAdmin]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/folders/{id}')]
	public function setMountPoint(int $id, string $mountPoint): DataResponse {
		$mountPoint = $this->manager->trimMountpoint($mountPoint);

		$this->checkMountPointExists($mountPoint);

		$this->manager->renameFolder($id, $mountPoint);

		$folder = $this->checkedGetFolder($id);

		return new DataResponse(['success' => true, 'folder' => $this->formatFolder($folder)]);
	}

	/**
	 * Add access of a group for a Groupfolder
	 *
	 * @param int $id ID of the Groupfolder
	 * @param string $group Group to add access for
	 * @return DataResponse<Http::STATUS_OK, array{success: true, folder: GroupFoldersFolder}, array{}>
	 * @throws OCSNotFoundException Groupfolder not found
	 * @throws OCSBadRequestException Group already assigned to this Groupfolder
	 *
	 * 200: Group access added successfully
	 */
	#[PasswordConfirmationRequired]
	#[RequireGroupFolderAdmin]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/folders/{id}/groups')]
	public function addGroup(int $id, string $group): DataResponse {
		$folder = $this->checkedGetFolder($id);

		if ($folder->isTeamSpace()) {
			throw new OCSForbiddenException('This folder belongs to a team and cannot be shared with other groups; unlink it from its team first');
		}

		if (array_key_exists($group, $folder->groups)) {
			throw new OCSBadRequestException('Group already assigned to this Groupfolder');
		}

		$this->manager->addApplicableGroup($id, $group);

		$folder = $this->checkedGetFolder($id);

		return new DataResponse(['success' => true, 'folder' => $this->formatFolder($folder)]);
	}

	/**
	 * Remove access of a group from a Groupfolder
	 *
	 * @param int $id ID of the Groupfolder
	 * @param string $group Group to remove access from
	 * @return DataResponse<Http::STATUS_OK, array{success: true, folder: GroupFoldersFolder}, array{}>
	 * @throws OCSNotFoundException Groupfolder not found
	 *
	 * 200: Group access removed successfully
	 */
	#[PasswordConfirmationRequired]
	#[RequireGroupFolderAdmin]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/folders/{id}/groups/{group}', requirements: ['group' => '.+'])]
	public function removeGroup(int $id, string $group): DataResponse {
		$folder = $this->checkedGetFolder($id);

		// The owning team's access cannot be removed independently; the folder
		// must be unlinked from its team first.
		if ($folder->isTeamSpace() && count($folder->groups) === 1 && array_key_exists($group, $folder->groups)) {
			throw new OCSForbiddenException('This team folder belongs to this team and its access cannot be removed independently; unlink the team folder from the team first');
		}

		$this->manager->removeApplicableGroup($id, $group);

		$folder = $this->checkedGetFolder($id);

		return new DataResponse(['success' => true, 'folder' => $this->formatFolder($folder)]);
	}

	/**
	 * Set the permissions of a group for a Groupfolder
	 *
	 * @param int $id ID of the Groupfolder
	 * @param string $group Group for which the permissions will be set
	 * @param int $permissions New permissions
	 * @return DataResponse<Http::STATUS_OK, array{success: true, folder: GroupFoldersFolder}, array{}>
	 * @throws OCSNotFoundException Groupfolder not found
	 *
	 * 200: Permissions updated successfully
	 */
	#[PasswordConfirmationRequired]
	#[RequireGroupFolderAdmin]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/folders/{id}/groups/{group}', requirements: ['group' => '.+'])]
	public function setPermissions(int $id, string $group, int $permissions): DataResponse {
		$folder = $this->checkedGetFolder($id);

		// The owning team's permissions on a team folder are fixed.
		if ($folder->isTeamSpace() && count($folder->groups) === 1 && array_key_exists($group, $folder->groups)) {
			throw new OCSForbiddenException('This team folder belongs to this team and its permissions cannot be changed independently; unlink the team folder from the team first');
		}

		$this->manager->setGroupPermissions($id, $group, $permissions);

		$folder = $this->checkedGetFolder($id);

		return new DataResponse(['success' => true, 'folder' => $this->formatFolder($folder)]);
	}

	/**
	 * Updates an ACL mapping
	 *
	 * @param int $id ID of the Groupfolder
	 * @param string $mappingType Type of the ACL mapping
	 * @param string $mappingId ID of the ACL mapping
	 * @param bool $manageAcl Whether to enable or disable the ACL mapping
	 * @return DataResponse<Http::STATUS_OK, array{success: true, folder: GroupFoldersFolder}, array{}>
	 * @throws OCSNotFoundException Groupfolder not found
	 *
	 * 200: ACL mapping updated successfully
	 */
	#[PasswordConfirmationRequired]
	#[RequireGroupFolderAdmin]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/folders/{id}/manageACL')]
	public function setManageACL(int $id, string $mappingType, string $mappingId, bool $manageAcl): DataResponse {
		$folder = $this->checkedGetFolder($id);

		if ($folder->isTeamSpace()) {
			throw new OCSForbiddenException('This folder belongs to a team and its ACL management cannot be changed independently; unlink it from its team first');
		}

		$this->manager->setManageACL($id, $mappingType, $mappingId, $manageAcl);

		$folder = $this->checkedGetFolder($id);

		return new DataResponse(['success' => true, 'folder' => $this->formatFolder($folder)]);
	}

	/**
	 * Set a new quota for a Groupfolder
	 *
	 * @param int $id ID of the Groupfolder
	 * @param int $quota New quota in bytes
	 * @return DataResponse<Http::STATUS_OK, array{success: true, folder: GroupFoldersFolder}, array{}>
	 * @throws OCSNotFoundException Groupfolder not found
	 *
	 * 200: New quota set successfully
	 */
	#[PasswordConfirmationRequired]
	#[RequireGroupFolderAdmin]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/folders/{id}/quota')]
	public function setQuota(int $id, int $quota): DataResponse {
		$folder = $this->checkedGetFolder($id);

		$this->manager->setFolderQuota($id, $quota);

		$folder = $this->checkedGetFolder($id);

		return new DataResponse(['success' => true, 'folder' => $this->formatFolder($folder)]);
	}

	/**
	 * Toggle the ACL for a Groupfolder
	 *
	 * @param int $id ID of the Groupfolder
	 * @param bool $acl Whether ACL should be enabled or not
	 * @return DataResponse<Http::STATUS_OK, array{success: true, folder: GroupFoldersFolder}, array{}>
	 * @throws OCSNotFoundException Groupfolder not found
	 *
	 * 200: ACL toggled successfully
	 */
	#[PasswordConfirmationRequired]
	#[RequireGroupFolderAdmin]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/folders/{id}/acl')]
	public function setACL(int $id, bool $acl): DataResponse {
		$folder = $this->checkedGetFolder($id);

		if ($folder->isTeamSpace()) {
			throw new OCSForbiddenException('This folder belongs to a team and its advanced permissions cannot be changed independently; unlink it from its team first');
		}

		$this->manager->setFolderACL($id, $acl);

		$folder = $this->checkedGetFolder($id);

		return new DataResponse(['success' => true, 'folder' => $this->formatFolder($folder)]);
	}

	/**
	 * Rename a Groupfolder
	 *
	 * @param int $id ID of the Groupfolder
	 * @param string $mountpoint New Mountpoint of the Groupfolder
	 * @return DataResponse<Http::STATUS_OK, array{success: true, folder: GroupFoldersFolder}, array{}>
	 * @throws OCSNotFoundException Groupfolder not found
	 * @throws OCSBadRequestException Mount point already exists or invalid mount point provided
	 *
	 * 200: Groupfolder renamed successfully
	 */
	#[PasswordConfirmationRequired]
	#[RequireGroupFolderAdmin]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/folders/{id}/mountpoint')]
	public function renameFolder(int $id, string $mountpoint): DataResponse {
		$mountpoint = $this->manager->trimMountpoint($mountpoint);

		$folder = $this->checkedGetFolder($id);

		if ($folder->isTeamSpace() && !FolderManager::keepsFolderName($folder->mountPoint, $mountpoint)) {
			throw new OCSForbiddenException(FolderManager::TEAM_FOLDER_RENAME_ERROR);
		}

		if ($folder->mountPoint === $mountpoint) {
			return new DataResponse(['success' => true, 'folder' => $this->formatFolder($folder)]);
		}

		$this->checkMountPointExists($mountpoint);
		$this->manager->renameFolder($id, $mountpoint);

		$folder = $this->checkedGetFolder($id);

		return new DataResponse(['success' => true, 'folder' => $this->formatFolder($folder)]);
	}

	/**
	 * Overwrite response builder to customize xml handling to deal with spaces in folder names
	 * @param DataResponse<Http::STATUS_*, GroupFoldersFolder|array{folder: GroupFoldersFolder}|list<GroupFoldersFolder>, array{}> $data
	 * @return V1Response<Http::STATUS_*, array<string, mixed>>
	 */
	private function buildOCSResponseXML(string $format, DataResponse $data): V1Response {
		$folderData = $data->getData();
		if (isset($folderData['id'])) {
			// single folder response
			/** @var GroupFoldersFolder $folderDataIn */
			$folderDataIn = $folderData;
			$folderData = $this->folderDataForXML($folderDataIn);
			$data->setData($folderData);
		} elseif (isset($folderData['folder'])) {
			// single folder response
			/** @var array{folder: GroupFoldersFolder} $folderDataIn */
			$folderDataIn = $folderData;
			$folderData['folder'] = $this->folderDataForXML($folderDataIn['folder']);
			/** @var DataResponse<Http::STATUS_*, array{folder: GroupFoldersFolderXML}, array{}> $data */
			$data->setData($folderData);
		} elseif (count($folderData) && isset(current($folderData)['id'])) {
			// folder list
			/** @var list<GroupFoldersFolder> $folderDataIn */
			$folderDataIn = $folderData;
			$folderData = array_map($this->folderDataForXML(...), $folderDataIn);
			/** @var DataResponse<Http::STATUS_*, list<GroupFoldersFolderXML>, array{}> $data */
			$data->setData($folderData);
		}

		return new V1Response($data, $format);
	}

	/**
	 * @param GroupFoldersFolder $data
	 * @return GroupFoldersFolderXML
	 */
	private function folderDataForXML(array $data): array {
		$groups = $data['group_details'];
		unset($data['group_details']);
		$data['groups'] = [];
		foreach ($groups as $id => $group) {
			$data['groups'][] = [
				'@group_id' => $id,
				'@permissions' => $group['permissions'],
				'@display-name' => $group['displayName'],
				'@type' => $group['type'],
			];
		}

		return $data;
	}

	/**
	 * Searches for matching ACL mappings
	 *
	 * @param int $id The ID of the Groupfolder
	 * @param string $search String to search by
	 * @return DataResponse<Http::STATUS_OK, array{users: list<GroupFoldersUser>, groups: list<GroupFoldersGroup>, circles: list<GroupFoldersCircle>}, array{}>
	 * @throws OCSForbiddenException Not allowed to search
	 *
	 * 200: ACL Mappings returned
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/folders/{id}/search')]
	public function aclMappingSearch(int $id, string $search = ''): DataResponse {
		$users = $groups = $circles = [];

		if ($this->user === null) {
			throw new OCSForbiddenException();
		}

		if ($this->manager->canManageACL($id, $this->user) === true) {
			$groups = $this->manager->searchGroups($id, $search);
			$users = $this->manager->searchUsers($id, $search);
			$circles = $this->manager->searchCircles($id, $search);
		}

		return new DataResponse([
			'users' => $users,
			'groups' => $groups,
			'circles' => $circles
		]);
	}

	/**
	 * Gets the total number of Groupfolders
	 *
	 * @param 'all'|'group'|'team' $folderType Only count folders of the given type
	 * @param string $search Only count folders whose name contains this case-insensitive text. "%" and "_" are matched literally.
	 * @return DataResponse<Http::STATUS_OK, array{count: int}, array{}>
	 * @throws OCSBadRequestException Invalid folder type
	 *
	 * 200: Groupfolder count returned
	 */
	#[RequireGroupFolderAdmin]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/folders/count')]
	public function getFoldersCount(string $folderType = 'all', string $search = ''): DataResponse {
		$folderType = $this->validateFolderType($folderType);

		return new DataResponse(['count' => $this->manager->countAllFolders($folderType, $search)]);
	}
}
