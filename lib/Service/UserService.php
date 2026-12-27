<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 SCIM Server contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ScimServer\Service;

use OCA\ScimServer\Db\Store;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\HintException;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

class UserService {
	public const SCHEMA = 'urn:ietf:params:scim:schemas:core:2.0:User';
	public const MAX = 200;

	public function __construct(
		private IUserManager $users,
		private IGroupManager $groups,
		private Store $store,
		private Settings $settings,
		private ITimeFactory $time,
		private ISecureRandom $random,
		private IURLGenerator $urls,
		private IMailer $mailer,
		private LoggerInterface $logger,
	) {
	}

	public function toScim(IUser $user, ?array $row = null): array {
		$uid = $user->getUID();
		$row ??= $this->store->userRow($uid);
		$res = [
			'schemas' => [self::SCHEMA],
			'id' => $row['scim_id'],
			'userName' => $uid,
			'displayName' => $user->getDisplayName(),
			'active' => $user->isEnabled(),
			'meta' => [
				'resourceType' => 'User',
				'created' => gmdate('c', $row['created_at']),
				'location' => $this->urls->linkToRouteAbsolute('scim_server.scim.getUser', ['id' => $row['scim_id']]),
			],
		];
		if ($row['external_id'] !== null) {
			$res['externalId'] = $row['external_id'];
		}
		$mail = $user->getSystemEMailAddress();
		if ($mail) {
			$res['emails'] = [['value' => $mail, 'primary' => true]];
		}
		return $res;
	}

	public function get(string $scimId): array {
		return $this->toScim($this->find($scimId));
	}

	public function list(?string $filter, int $startIndex, int $count): array {
		$startIndex = max(1, $startIndex);
		$count = max(0, min($count, self::MAX));
		$f = Filter::parse($filter);
		if ($f !== null) {
			$candidates = match ($f[0]) {
				'username' => [$this->users->get($f[1])],
				'externalid' => [($uid = $this->store->uidByExternalId($f[1])) !== null ? $this->users->get($uid) : null],
				'emails.value', 'emails' => $this->users->getByEmail($f[1]), // Entra ID: matching attribute is an email
				default => throw new ScimException(400, "Cannot filter on $f[0]", 'invalidFilter'),
			};
			$found = array_values(array_filter($candidates, fn ($u) => $u !== null && $this->visible($u->getUID())));
			$total = count($found);
			$page = $startIndex === 1 ? array_slice($found, 0, $count) : [];
		} elseif ($this->settings->managedOnly()) {
			$total = $this->store->countManagedUsers();
			$uids = $count === 0 ? [] : $this->store->managedUsers($count, $startIndex - 1);
			$page = array_values(array_filter(array_map(fn (string $uid) => $this->users->get($uid), $uids)));
		} else {
			$total = array_sum($this->users->countUsers());
			$page = $count === 0 ? [] : array_values($this->users->search('', $count, $startIndex - 1));
		}
		$rows = array_column($this->store->userRows('uid', array_map(fn (IUser $u) => $u->getUID(), $page)), null, 'uid');
		return [
			'schemas' => ['urn:ietf:params:scim:api:messages:2.0:ListResponse'],
			'totalResults' => $total,
			'startIndex' => $startIndex,
			'itemsPerPage' => count($page),
			'Resources' => array_map(fn (IUser $u) => $this->toScim($u, $rows[$u->getUID()] ?? null), $page),
		];
	}

	public function create(array $body): array {
		$uid = $body['userName'] ?? null;
		if (!is_string($uid) || trim($uid) === '') {
			throw new ScimException(400, 'userName is required', 'invalidValue');
		}
		if ($this->users->userExists($uid)) {
			throw new ScimException(409, "User $uid already exists", 'uniqueness');
		}
		$changes = $this->validate($body, null); // before creating: a refused request must not leave an account behind
		// Login happens through the IdP; the password only has to satisfy any password policy.
		$password = $this->random->generate(32) . 'Aa1!';
		try {
			$user = $this->users->createUser($uid, $password);
		} catch (\InvalidArgumentException|HintException $e) { // invalid user id, or a password policy rejecting the password
			throw new ScimException(400, $e->getMessage(), 'invalidValue');
		} catch (\Throwable $e) {
			// Two parallel requests for the same account (an IdP's workers do this) both pass the check above and the
			// second one fails in the database: that is a conflict, not a server error.
			if ($this->users->userExists($uid)) {
				throw new ScimException(409, "User $uid already exists", 'uniqueness');
			}
			throw $e;
		}
		if (!$user instanceof IUser) {
			throw new ScimException(400, "Cannot create user $uid", 'invalidValue');
		}
		$this->store->setUserManaged($user->getUID());
		$this->apply($user, $changes);
		return $this->toScim($user);
	}

	/** PUT: attributes that are present replace the current ones. */
	public function replace(string $scimId, array $body): array {
		$user = $this->find($scimId);
		$this->guardAdmin($user); // every change, not only disabling: a changed email is a password reset away from a takeover
		$this->apply($user, $this->validate($body, $user->getUID()));
		return $this->toScim($user);
	}

	public function patch(string $scimId, array $body): array {
		$user = $this->find($scimId);
		$this->guardAdmin($user);
		$attrs = Patch::userAttrs($body);
		if (!isset($attrs['name']['formatted']) && !isset($attrs['name']['givenName'], $attrs['name']['familyName'])) {
			unset($attrs['name']); // only a first or last name: Nextcloud has one display name and must not lose the other half
		}
		$this->apply($user, $this->validate($attrs, $user->getUID()));
		return $this->toScim($user);
	}

	public function delete(string $scimId): void {
		$user = $this->find($scimId);
		$uid = $user->getUID();
		$this->guardAdmin($user);
		switch ($this->settings->deleteMode()) {
			case 'delete':
				if (!$user->delete()) {
					throw new ScimException(500, "Nextcloud could not delete user $uid");
				}
				$this->store->deleteUserRow($uid);
				return;
			case 'disable_purge':
				if ($this->store->userRow($uid)['pending_delete_at'] === null) {
					$this->store->setPendingDelete($uid, $this->time->getTime() + $this->settings->purgeDays() * 86400);
				}
				// no break: disabled as well
			default:
				$user->setEnabled(false);
		}
	}

	/** Hard-delete accounts whose purge date has passed (background job). Returns how many. */
	public function purgeDue(): int {
		if ($this->settings->deleteMode() !== 'disable_purge') {
			return 0; // ponytail: pending dates are only honoured while the purge mode is selected
		}
		$n = 0;
		foreach ($this->store->duePurges($this->time->getTime()) as $uid) {
			$user = $this->users->get($uid);
			if ($user === null) {
				$this->store->deleteUserRow($uid);
			} elseif ($user->isEnabled() || ($this->settings->protectAdmins() && $this->groups->isAdmin($uid))) {
				$this->store->clearPendingDelete($uid); // enabled again or an administrator by now: keep the account and its SCIM id
			} else {
				try { // one account that cannot be deleted must not block the others; it is tried again on the next run
					if (!$user->delete()) {
						throw new \RuntimeException('the user backend refused');
					}
					$this->store->deleteUserRow($uid);
					$n++;
				} catch (\Throwable $e) {
					$this->logger->error('SCIM: could not delete account {uid}', ['app' => 'scim_server', 'uid' => $uid, 'exception' => $e]);
				}
			}
		}
		return $n;
	}

	private function find(string $scimId): IUser {
		$uid = $this->store->uidByScimId($scimId);
		$user = $uid === null ? null : $this->users->get($uid);
		if ($user === null || !$this->visible($user->getUID())) { // rows of accounts removed in Nextcloud are cleaned up by CleanupListener
			throw new ScimException(404, "User $scimId not found");
		}
		return $user;
	}

	/** With "only SCIM-created" on, other accounts do not exist as far as SCIM is concerned. */
	private function visible(string $uid): bool {
		return !$this->settings->managedOnly() || $this->store->userRow($uid)['managed'];
	}

	/**
	 * Check a whole request before anything is written, so a refused one changes nothing.
	 * @param ?string $uid the account that is changed, null when creating
	 * @return array{externalId?:?string,display?:string,mail?:string,active?:bool} only what the request changes
	 */
	private function validate(array $a, ?string $uid): array {
		$out = [];
		if ($uid !== null && isset($a['userName']) && is_string($a['userName']) && strcasecmp($a['userName'], $uid) !== 0) {
			throw new ScimException(400, "userName cannot be changed (Nextcloud user ids are permanent): the account is '$uid', the request sent '{$a['userName']}'", 'mutability');
		}
		if (array_key_exists('active', $a)) {
			// Entra: "False". null (also a PATCH remove) is not a boolean, and filter_var would read it as false.
			$active = $a['active'] === null ? null : filter_var($a['active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
			if (!is_bool($active)) {
				throw new ScimException(400, 'active must be a boolean', 'invalidValue');
			}
			$out['active'] = $active;
		}
		if (array_key_exists('externalId', $a)) {
			$out['externalId'] = is_string($a['externalId']) && $a['externalId'] !== '' ? $a['externalId'] : null;
			$this->assertExternalIdFree($out['externalId'], $uid);
		}
		$name = array_filter(is_array($a['name'] ?? null) ? $a['name'] : [], 'is_string');
		$display = $a['displayName'] ?? $name['formatted'] ?? trim(($name['givenName'] ?? '') . ' ' . ($name['familyName'] ?? ''));
		if (is_string($display) && trim($display) !== '') {
			$out['display'] = mb_substr(trim($display), 0, 64); // Nextcloud refuses longer ones; better a cut name than no account
		}
		if (is_array($a['emails'] ?? null)) {
			$out['mail'] = $this->primaryEmail($a['emails']);
			if ($out['mail'] !== '' && !$this->mailer->validateMailAddress($out['mail'])) {
				throw new ScimException(400, 'Invalid email address', 'invalidValue');
			}
		}
		return $out;
	}

	/** @param array{externalId?:?string,display?:string,mail?:string,active?:bool} $changes from validate() */
	private function apply(IUser $user, array $changes): void {
		$uid = $user->getUID();
		if (array_key_exists('externalId', $changes)) {
			$this->store->setUserExternalId($uid, $changes['externalId']);
		}
		if (isset($changes['display'])) {
			$user->setDisplayName($changes['display']);
		}
		if (isset($changes['mail'])) {
			$user->setSystemEMailAddress($changes['mail']);
		}
		if (isset($changes['active'])) {
			$user->setEnabled($changes['active']);
			if ($changes['active']) {
				$this->store->setPendingDelete($uid, null);
			}
		}
	}

	private function primaryEmail(array $emails): string {
		$first = null;
		foreach ($emails as $e) {
			if (is_array($e) && is_string($e['value'] ?? null)) {
				if (!empty($e['primary'])) {
					return $e['value'];
				}
				$first ??= $e['value'];
			}
		}
		return $first ?? '';
	}

	private function assertExternalIdFree(mixed $ext, ?string $uid): void {
		if (is_string($ext) && $ext !== '') {
			if (mb_strlen($ext) > 255) {
				throw new ScimException(400, 'externalId is longer than 255 characters', 'invalidValue');
			}
			$owner = $this->store->uidByExternalId($ext);
			if ($owner !== null && $owner !== $uid) {
				throw new ScimException(409, "externalId $ext is used by another user", 'uniqueness');
			}
		}
	}

	private function guardAdmin(IUser $user): void {
		if ($this->settings->protectAdmins() && $this->groups->isAdmin($user->getUID())) {
			throw new ScimException(403, 'Administrators are protected from SCIM (see the app settings)');
		}
	}
}
