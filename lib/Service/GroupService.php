<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 SCIM Server contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ScimServer\Service;

use OCA\ScimServer\Db\Store;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;

class GroupService {
	public const SCHEMA = 'urn:ietf:params:scim:schemas:core:2.0:Group';

	public function __construct(
		private IGroupManager $groups,
		private IUserManager $users,
		private Store $store,
		private Settings $settings,
		private IURLGenerator $urls,
	) {
	}

	/** The Nextcloud group id/name for a group name as the identity provider knows it (see Settings::groupPrefix). */
	private function prefixed(string $name): string {
		return $this->settings->groupPrefix() . $name;
	}

	/** The name the identity provider knows: the Nextcloud name without the prefix. */
	private function plain(string $name): string {
		$prefix = $this->settings->groupPrefix();
		return $prefix !== '' && str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : $name;
	}

	public function toScim(IGroup $group): array {
		$row = $this->store->groupRow($group->getGID());
		$members = [];
		foreach ($this->members($group) as [$u, $id]) {
			$members[] = ['value' => $id, 'display' => $u->getDisplayName()];
		}
		$res = [
			'schemas' => [self::SCHEMA],
			'id' => $row['scim_id'],
			'displayName' => $this->plain($group->getDisplayName()),
			'members' => $members,
			'meta' => [
				'resourceType' => 'Group',
				'created' => gmdate('c', $row['created_at']),
				'location' => $this->urls->linkToRouteAbsolute('scim_server.scim.getGroup', ['id' => $row['scim_id']]),
			],
		];
		if ($row['external_id'] !== null) {
			$res['externalId'] = $row['external_id'];
		}
		return $res;
	}

	public function get(string $scimId): array {
		if (($gid = $this->stubGid($scimId)) !== null) {
			return $this->stub($gid);
		}
		return $this->toScim($this->find($scimId));
	}

	/**
	 * The members SCIM may see, with their SCIM ids. A few queries whatever the size of the group: every group
	 * request ends here, and IGroup::getUsers() would load each account separately.
	 * @return array<array{0:IUser,1:string}> by uid
	 */
	private function members(IGroup $group): array {
		$users = [];
		foreach ($group->searchUsers('') as $u) {
			$users[$u->getUID()] = $u;
		}
		$rows = array_column($this->store->userRows('uid', array_map('strval', array_keys($users))), null, 'uid');
		$managedOnly = $this->settings->managedOnly();
		$out = [];
		foreach ($users as $uid => $u) {
			$row = $rows[$uid] ?? ($managedOnly ? null : $this->store->userRow((string)$uid)); // seen for the first time: adopted
			if ($row !== null && ($row['managed'] || !$managedOnly)) {
				$out[$uid] = [$u, $row['scim_id']];
			}
		}
		return $out;
	}

	/**
	 * A group that the group filter keeps out of Nextcloud: the IdP still gets a stable id for it and
	 * every later request succeeds, but nothing is created or changed in Nextcloud.
	 */
	private function stub(string $gid): array {
		$row = $this->store->groupRow($gid);
		$res = [
			'schemas' => [self::SCHEMA],
			'id' => $row['scim_id'],
			'displayName' => $this->plain($gid),
			'members' => [],
			'meta' => [
				'resourceType' => 'Group',
				'created' => gmdate('c', $row['created_at']),
				'location' => $this->urls->linkToRouteAbsolute('scim_server.scim.getGroup', ['id' => $row['scim_id']]),
			],
		];
		if ($row['external_id'] !== null) {
			$res['externalId'] = $row['external_id'];
		}
		return $res;
	}

	private function stubGid(string $scimId): ?string {
		$gid = $this->store->gidByScimId($scimId);
		return $gid !== null && $this->store->ignoredGroupRow($gid) !== null ? $gid : null;
	}

	/** The bookkeeping key of an excluded group. */
	private static function stubKey(string $full): string {
		return mb_substr($full, 0, 64);
	}

	/**
	 * Refuse a name that another group already has. Nextcloud's createGroup() returns an existing group instead of
	 * failing, so without this check a request could take over any group, `admin` included.
	 */
	private function assertNameFree(string $name, ?IGroup $self = null, ?string $stub = null): void {
		$full = $this->prefixed($name);
		if (mb_strlen($full) > 255) {
			throw new ScimException(400, 'displayName is longer than 255 characters', 'invalidValue');
		}
		$other = $this->byName($full) ?? ($self === null ? $this->groups->get($full) : null); // a new group also needs a free group id
		$key = self::stubKey($full);
		if (($other !== null && $other->getGID() !== $self?->getGID()) || ($key !== $stub && $this->store->ignoredGroupRow($key) !== null)) {
			throw new ScimException(409, "Group $name already exists", 'uniqueness');
		}
	}

	/** Create the Nextcloud group; the caller has checked the name with assertNameFree(). */
	private function make(string $name): IGroup {
		$full = $this->prefixed($name);
		try {
			$group = $this->groups->createGroup($full);
		} catch (\Throwable $e) { // a parallel request created it first
			if ($this->byName($full) !== null) {
				throw new ScimException(409, "Group $name already exists", 'uniqueness');
			}
			throw $e;
		}
		if (!$group instanceof IGroup) {
			throw new ScimException(400, "Cannot create group $name", 'invalidValue');
		}
		return $group;
	}

	public function list(?string $filter, int $startIndex, int $count): array {
		$startIndex = max(1, $startIndex);
		$count = max(0, min($count, UserService::MAX));
		$f = Filter::parse($filter);
		if ($f !== null) {
			$group = match ($f[0]) {
				'displayname' => $this->byName($this->prefixed($f[1])),
				'externalid' => ($gid = $this->store->gidByExternalId($f[1])) !== null ? $this->groups->get($gid) : null,
				default => throw new ScimException(400, "Cannot filter on $f[0]", 'invalidFilter'),
			};
			$stubGid = $f[0] === 'displayname' ? self::stubKey($this->prefixed($f[1])) : $this->store->gidByExternalId($f[1]);
			$all = $group !== null ? ($this->groupVisible($group->getGID()) ? [$group] : [])
				: ($stubGid !== null && $this->store->ignoredGroupRow($stubGid) !== null ? [$stubGid] : []);
		} elseif ($this->settings->managedOnly()) {
			$all = array_values(array_filter(array_map(fn (string $gid) => $this->groups->get($gid), $this->store->managedGroups())));
		} else {
			$all = array_values($this->groups->search(''));
		}
		$page = array_slice($all, $startIndex - 1, $count);
		return [
			'schemas' => ['urn:ietf:params:scim:api:messages:2.0:ListResponse'],
			'totalResults' => count($all),
			'startIndex' => $startIndex,
			'itemsPerPage' => count($page),
			'Resources' => array_map(fn (IGroup|string $g) => is_string($g) ? $this->stub($g) : $this->toScim($g), $page),
		];
	}

	public function create(array $body): array {
		$name = $body['displayName'] ?? null;
		if (!is_string($name) || trim($name) === '') {
			throw new ScimException(400, 'displayName is required', 'invalidValue');
		}
		$this->assertNameFree($name);
		$this->assertExternalIdFree($body['externalId'] ?? null, null);
		if (!$this->settings->groupAllowed($name)) {
			$gid = self::stubKey($this->prefixed($name));
			$this->store->setGroupIgnored($gid, true);
			$this->setExternalId($gid, $body);
			return $this->stub($gid);
		}
		$members = $this->resolve(Patch::memberIds($body['members'] ?? [])); // fail before creating, not after: no empty groups left behind
		$group = $this->make($name);
		$this->store->setGroupManaged($group->getGID());
		$this->setExternalId($group->getGID(), $body);
		$this->syncMembers($group, $members);
		return $this->toScim($group);
	}

	public function replace(string $scimId, array $body): array {
		$name = is_string($body['displayName'] ?? null) && trim($body['displayName']) !== '' ? $body['displayName'] : null;
		if ($name === null && ($gid = $this->stubGid($scimId)) !== null) {
			$name = $this->plain($gid); // the filter may have changed since
		}
		return $this->update($scimId, $name, $body, array_key_exists('members', $body) ? [['replace', Patch::memberIds($body['members'])]] : []);
	}

	public function patch(string $scimId, array $body): array {
		$changes = Patch::groupChanges($body);
		$name = $changes['displayName'] !== null && trim($changes['displayName']) !== '' ? $changes['displayName'] : null;
		return $this->update($scimId, $name, $changes, $changes['members']);
	}

	/**
	 * Everything is checked before the first write, so a refused request changes nothing.
	 * @param array $body only read for externalId
	 * @param list<array{0:string,1:list<string>}> $memberOps
	 */
	private function update(string $scimId, ?string $name, array $body, array $memberOps): array {
		$stub = $this->stubGid($scimId);
		$group = null;
		if ($stub === null) {
			$group = $this->find($scimId);
			$this->guardAdmin($group);
			if ($name !== null && ($this->foreign($group) || $group->getDisplayName() === $this->prefixed($name))) {
				$name = null; // keeps its name
			}
		}
		$this->assertExternalIdFree($body['externalId'] ?? null, $stub ?? $group?->getGID());
		$excluded = $stub !== null && ($name === null || !$this->settings->groupAllowed($name));
		$gid = $name === null ? $stub : self::stubKey($this->prefixed($name));
		if ($name !== null && !($excluded && $gid === $stub)) { // still excluded under the same name: nothing to clash with
			$this->assertNameFree($name, $group, $stub);
		}
		if ($excluded) {
			if ($gid !== $stub) {
				$this->store->moveGroupRow($stub, $gid, true);
			}
			$this->setExternalId($gid, $body);
			return $this->stub($gid);
		}
		// Removing an account that no longer exists is already done; only adding an unknown one is an error.
		$ops = array_map(fn (array $o) => [$o[0], $this->resolve($o[1], $o[0] === 'remove')], $memberOps);
		if ($group === null) { // an excluded group got a name that passes the filter: create it for real, keeping its SCIM id
			$group = $this->make((string)$name);
			if ($group->getGID() !== $stub) {
				$this->store->deleteGroupRow($group->getGID()); // a stale row of the same name must not clash
			}
			$this->store->moveGroupRow((string)$stub, $group->getGID());
			$this->store->setGroupManaged($group->getGID());
		} elseif ($name !== null) {
			$group->setDisplayName($this->prefixed($name)); // the group id stays what it was
		}
		$this->setExternalId($group->getGID(), $body);
		foreach ($ops as [$op, $users]) {
			match ($op) {
				'add' => $this->addMembers($group, $users),
				'remove' => $this->removeMembers($group, $users),
				default => $this->syncMembers($group, $users),
			};
		}
		return $this->toScim($group);
	}

	public function delete(string $scimId): void {
		if (($gid = $this->stubGid($scimId)) !== null) {
			$this->store->deleteGroupRow($gid);
			return;
		}
		$group = $this->find($scimId);
		$this->guardAdmin($group);
		$gid = $group->getGID();
		if ($this->foreign($group)) {
			foreach ($this->members($group) as [$u]) { // only the accounts SCIM manages leave; the group and its other members stay
				$group->removeUser($u);
			}
			$this->store->deleteGroupRow($gid);
			return;
		}
		if (!$group->delete()) { // removes memberships only, never accounts or files
			throw new ScimException(403, "Nextcloud refuses to delete group $gid");
		}
		$this->store->deleteGroupRow($gid);
	}

	private function find(string $scimId): IGroup {
		$gid = $this->store->gidByScimId($scimId);
		$group = $gid === null ? null : $this->groups->get($gid);
		if ($group === null || !$this->groupVisible($group->getGID())) { // rows of groups removed in Nextcloud are cleaned up by CleanupListener
			throw new ScimException(404, "Group $scimId not found");
		}
		return $group;
	}

	/**
	 * Lookup by the name the group has now. The group id is normally that name, but stays the old name when SCIM
	 * renames a group: then it no longer counts, or the IdP would take the renamed group for a new one of the old name.
	 */
	private function byName(string $name): ?IGroup {
		$g = $this->groups->get($name);
		if ($g !== null && (strcasecmp($g->getDisplayName(), $name) === 0 || !$this->store->groupRow($g->getGID())['managed'])) {
			return $g;
		}
		foreach ($this->groups->search($name) as $g) {
			if (strcasecmp($g->getDisplayName(), $name) === 0) {
				return $g;
			}
		}
		return null;
	}

	private function setExternalId(string $gid, array $body): void {
		if (array_key_exists('externalId', $body)) {
			$this->store->setGroupExternalId($gid, is_string($body['externalId']) && $body['externalId'] !== '' ? $body['externalId'] : null);
		}
	}

	private function assertExternalIdFree(mixed $ext, ?string $gid): void {
		if (is_string($ext) && $ext !== '') {
			if (mb_strlen($ext) > 255) {
				throw new ScimException(400, 'externalId is longer than 255 characters', 'invalidValue');
			}
			$owner = $this->store->gidByExternalId($ext);
			if ($owner !== null && $owner !== $gid) {
				throw new ScimException(409, "externalId $ext is used by another group", 'uniqueness');
			}
		}
	}

	/**
	 * @param list<string> $scimIds
	 * @return array<IUser> by uid
	 */
	private function resolve(array $scimIds, bool $skipUnknown = false): array {
		$rows = array_column($this->store->userRows('scim_id', $scimIds), null, 'scim_id');
		$managedOnly = $this->settings->managedOnly();
		$out = [];
		foreach ($scimIds as $id) {
			$row = $rows[$id] ?? null;
			$user = $row === null || ($managedOnly && !$row['managed']) ? null : $this->users->get($row['uid']);
			if ($user !== null) {
				$out[$user->getUID()] = $user;
			} elseif (!$skipUnknown) {
				throw new ScimException(400, "Unknown member $id: no such account was created through SCIM (sync users before groups, or switch off \"only manage accounts and groups created through SCIM\" so existing accounts can be adopted)", 'invalidValue');
			}
		}
		return $out;
	}

	/** @param array<IUser> $users */
	private function addMembers(IGroup $group, array $users): void {
		foreach ($users as $user) {
			$group->addUser($user); // does nothing for a member
		}
	}

	/** @param array<IUser> $users */
	private function removeMembers(IGroup $group, array $users): void {
		foreach ($users as $user) {
			if ($group->inGroup($user)) {
				$group->removeUser($user);
			}
		}
	}

	/** @param array<IUser> $want by uid */
	private function syncMembers(IGroup $group, array $want): void {
		$current = $this->members($group); // members that SCIM cannot see (added in Nextcloud) are left alone
		foreach (array_diff_key($current, $want) as [$u]) {
			$group->removeUser($u);
		}
		$this->addMembers($group, array_diff_key($want, $current));
	}

	private function groupVisible(string $gid): bool {
		return !$this->settings->managedOnly() || $this->store->groupRow($gid)['managed'] || $this->adoptable($gid);
	}

	/** An existing group that the admin allowed SCIM to manage the members of (Settings::adoptRegex). */
	private function adoptable(string $gid): bool {
		return $this->settings->groupAdoptable($this->plain($gid));
	}

	/**
	 * A group SCIM did not create and may only manage the members of: it keeps its name and is never deleted,
	 * because deleting a group also deletes its shares and permissions for members that SCIM does not manage.
	 */
	private function foreign(IGroup $group): bool {
		return $this->settings->managedOnly() && !$this->store->groupRow($group->getGID())['managed'];
	}

	private function guardAdmin(IGroup $group): void {
		if ($this->settings->protectAdmins() && $group->getGID() === 'admin') {
			throw new ScimException(403, 'The admin group is protected from SCIM (see the app settings)');
		}
		if (in_array($group->getGID(), $this->settings->protectedGroups(), true)) {
			throw new ScimException(403, 'This group is protected from SCIM (app config protected_groups)');
		}
	}
}
