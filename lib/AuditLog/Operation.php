<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\AuditLog;

use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * Operation ids of the admin audit log entries written by this app.
 */
enum Operation: string {
	case FolderCreated = 'groupfolders.folder.created';
	case FolderDeleted = 'groupfolders.folder.deleted';
	case FolderRenamed = 'groupfolders.folder.renamed';
	case FolderOptionsUpdated = 'groupfolders.folder_options.updated';
	case QuotaUpdated = 'groupfolders.quota.updated';
	case GroupAccessGranted = 'groupfolders.group_access.granted';
	case GroupAccessRevoked = 'groupfolders.group_access.revoked';
	case GroupPermissionsUpdated = 'groupfolders.group_permissions.updated';
	case AclManagerAdded = 'groupfolders.acl_manager.added';
	case AclManagerRemoved = 'groupfolders.acl_manager.removed';
	case AclEnabled = 'groupfolders.acl.enabled';
	case AclDisabled = 'groupfolders.acl.disabled';
	case AclRuleCreated = 'groupfolders.acl_rule.created';
	case AclRuleUpdated = 'groupfolders.acl_rule.updated';
	case AclRuleDeleted = 'groupfolders.acl_rule.deleted';
	case AdvancedPermissionsUpdated = 'groupfolders.advanced_permissions.updated';
	case AdvancedPermissionsCleared = 'groupfolders.advanced_permissions.cleared';
	case TrashItemDeleted = 'groupfolders.trash_item.deleted';
	case TrashEmptied = 'groupfolders.trash.emptied';
	case VersionDeleted = 'groupfolders.version.deleted';
	case TeamFolderLinked = 'groupfolders.team_folder.linked';
	case TeamFolderUnlinked = 'groupfolders.team_folder.unlinked';

	/**
	 * Builds the audit event. Null parameters are logged as empty strings, as admin_audit drops entries with null parameters.
	 *
	 * @param array<string, string|int|null> $parameters named scalar parameters
	 */
	public function event(string $message, array $parameters = []): CriticalActionPerformedEvent {
		$parameters = array_map(static fn (string|int|null $value): string|int => $value ?? '', $parameters);
		return new CriticalActionPerformedEvent($message, $parameters, false, $this->value);
	}
}
