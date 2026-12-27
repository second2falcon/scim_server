<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 SCIM Server contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ScimServer\Tests;

use OCA\ScimServer\Db\Store;
use OCA\ScimServer\Service\ScimException;
use OCA\ScimServer\Service\Settings;
use OCA\ScimServer\Service\UserService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class UserServiceTest extends TestCase {
	private IUserManager&MockObject $um;
	private IGroupManager&MockObject $gm;
	private Store&MockObject $store;
	private Settings&MockObject $settings;
	private UserService $svc;

	protected function setUp(): void {
		$this->um = $this->createMock(IUserManager::class);
		$this->gm = $this->createMock(IGroupManager::class);
		$this->store = $this->createMock(Store::class);
		$this->settings = $this->createMock(Settings::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturn('r');
		$this->store->method('userRow')->willReturn(['scim_id' => 'sid', 'external_id' => null, 'created_at' => 1, 'pending_delete_at' => null, 'managed' => false]);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('validateMailAddress')->willReturnCallback(fn (string $m) => str_contains($m, '@'));
		$this->svc = new UserService($this->um, $this->gm, $this->store, $this->settings, $time, $random, $this->createMock(IURLGenerator::class), $mailer, $this->createMock(LoggerInterface::class));
	}

	private function user(string $uid = 'ann', bool $enabled = true): IUser&MockObject {
		$u = $this->createMock(IUser::class);
		$u->method('getUID')->willReturn($uid);
		$u->method('isEnabled')->willReturn($enabled);
		$this->store->method('uidByScimId')->with('sid')->willReturn($uid);
		$this->um->method('get')->with($uid)->willReturn($u);
		return $u;
	}

	public function testCreate(): void {
		$u = $this->createMock(IUser::class);
		$u->method('getUID')->willReturn('ann');
		$this->um->method('userExists')->willReturn(false);
		$this->um->expects($this->once())->method('createUser')->with('ann', 'rAa1!')->willReturn($u);
		$u->expects($this->once())->method('setDisplayName')->with('Ann B');
		$u->expects($this->once())->method('setSystemEMailAddress')->with('a@example.com');
		$this->store->expects($this->once())->method('setUserExternalId')->with('ann', 'ext1');
		$this->store->expects($this->once())->method('setUserManaged')->with('ann');
		$res = $this->svc->create([
			'userName' => 'ann', 'externalId' => 'ext1', 'name' => ['givenName' => 'Ann', 'familyName' => 'B'],
			'emails' => [['value' => 'a@example.com', 'primary' => true]],
		]);
		$this->assertSame('sid', $res['id']);
		$this->assertSame('ann', $res['userName']);
	}

	public function testCreateConflict(): void {
		$this->um->method('userExists')->willReturn(true);
		$this->expectException(ScimException::class);
		$this->expectExceptionCode(0);
		try {
			$this->svc->create(['userName' => 'ann']);
		} catch (ScimException $e) {
			$this->assertSame(409, $e->status);
			throw $e;
		}
	}

	public function testDeactivateDisablesAndKeepsData(): void {
		$u = $this->user();
		$this->gm->method('isAdmin')->willReturn(false);
		$u->expects($this->once())->method('setEnabled')->with(false);
		$u->expects($this->never())->method('delete');
		$this->svc->patch('sid', ['Operations' => [['op' => 'replace', 'path' => 'active', 'value' => 'False']]]);
	}

	public function testReactivateClearsPendingDelete(): void {
		$u = $this->user('ann', false);
		$u->expects($this->once())->method('setEnabled')->with(true);
		$this->store->expects($this->once())->method('setPendingDelete')->with('ann', null);
		$this->svc->replace('sid', ['userName' => 'ann', 'active' => true]);
	}

	public function testDeleteDisablePurgeSchedulesDeletion(): void {
		$u = $this->user();
		$this->gm->method('isAdmin')->willReturn(false);
		$this->settings->method('deleteMode')->willReturn('disable_purge');
		$this->settings->method('purgeDays')->willReturn(7);
		$u->expects($this->once())->method('setEnabled')->with(false);
		$u->expects($this->never())->method('delete');
		$this->store->expects($this->once())->method('setPendingDelete')->with('ann', 1000 + 7 * 86400);
		$this->svc->delete('sid');
	}

	public function testDeleteDisableOnly(): void {
		$u = $this->user();
		$this->gm->method('isAdmin')->willReturn(false);
		$this->settings->method('deleteMode')->willReturn('disable');
		$u->expects($this->once())->method('setEnabled')->with(false);
		$u->expects($this->never())->method('delete');
		$this->store->expects($this->never())->method('setPendingDelete');
		$this->svc->delete('sid');
	}

	public function testDeleteImmediately(): void {
		$u = $this->user();
		$this->gm->method('isAdmin')->willReturn(false);
		$this->settings->method('deleteMode')->willReturn('delete');
		$u->expects($this->once())->method('delete')->willReturn(true);
		$this->store->expects($this->once())->method('deleteUserRow')->with('ann');
		$this->svc->delete('sid');
	}

	public function testAdminsAreProtected(): void {
		$u = $this->user('root');
		$this->gm->method('isAdmin')->with('root')->willReturn(true);
		$this->settings->method('protectAdmins')->willReturn(true);
		$u->expects($this->never())->method('setEnabled');
		try {
			$this->svc->delete('sid');
			$this->fail('expected 403');
		} catch (ScimException $e) {
			$this->assertSame(403, $e->status);
		}
	}

	public function testAdminsCannotBeChangedAtAll(): void {
		$u = $this->user('root');
		$this->gm->method('isAdmin')->with('root')->willReturn(true);
		$this->settings->method('protectAdmins')->willReturn(true);
		$u->expects($this->never())->method('setSystemEMailAddress'); // a changed email + password reset = takeover
		$u->expects($this->never())->method('setDisplayName');
		$this->store->expects($this->never())->method('setUserExternalId');
		$bodies = [
			fn () => $this->svc->replace('sid', ['userName' => 'root', 'displayName' => 'X', 'externalId' => 'e', 'emails' => [['value' => 'evil@example.org']]]),
			fn () => $this->svc->patch('sid', ['Operations' => [['op' => 'replace', 'path' => 'emails[type eq "work"].value', 'value' => 'evil@example.org']]]),
		];
		foreach ($bodies as $call) {
			try {
				$call();
				$this->fail('expected 403');
			} catch (ScimException $e) {
				$this->assertSame(403, $e->status);
			}
		}
	}

	public function testInvalidValuesAreRejected(): void {
		$u = $this->user();
		$u->expects($this->never())->method('setSystemEMailAddress');
		$u->expects($this->never())->method('setEnabled');
		foreach ([['emails' => [['value' => 'not-an-email']]], ['active' => null], ['externalId' => str_repeat('x', 256)]] as $body) {
			try {
				$this->svc->replace('sid', $body);
				$this->fail('expected 400');
			} catch (ScimException $e) {
				$this->assertSame(400, $e->status);
			}
		}
	}

	public function testAccountsNotCreatedThroughScimAreInvisible(): void {
		$u = $this->user('old'); // the mocked row has no "managed" flag
		$this->settings->method('managedOnly')->willReturn(true);
		$u->expects($this->never())->method('setEnabled');
		$u->expects($this->never())->method('setSystemEMailAddress');
		$this->assertSame(0, $this->svc->list('userName eq "old"', 1, 100)['totalResults']);
		foreach ([
			fn () => $this->svc->get('sid'),
			fn () => $this->svc->replace('sid', ['emails' => [['value' => 'evil@example.org']]]),
			fn () => $this->svc->delete('sid'),
		] as $call) {
			try {
				$call();
				$this->fail('expected 404');
			} catch (ScimException $e) {
				$this->assertSame(404, $e->status);
			}
		}
	}

	public function testUnknownUser(): void {
		$this->store->method('uidByScimId')->willReturn(null);
		try {
			$this->svc->get('nope');
			$this->fail('expected 404');
		} catch (ScimException $e) {
			$this->assertSame(404, $e->status);
		}
	}

	public function testUserNameCannotChange(): void {
		$this->user();
		$this->expectException(ScimException::class);
		$this->svc->replace('sid', ['userName' => 'other']);
	}

	public function testFilterByUserNameReturnsListResponse(): void {
		$u = $this->createMock(IUser::class);
		$u->method('getUID')->willReturn('ann');
		$this->um->method('get')->with('ann')->willReturn($u);
		$res = $this->svc->list('userName eq "ann"', 1, 100);
		$this->assertSame(1, $res['totalResults']);
		$this->assertCount(1, $res['Resources']);
		$this->um->method('get')->with('zed')->willReturn(null);
	}

	public function testPurgeOnlyDisabledAccountsPastDeadline(): void {
		$this->settings->method('deleteMode')->willReturn('disable_purge');
		$this->store->method('duePurges')->with(1000)->willReturn(['stuck', 'off', 'back', 'boss', 'gone']);
		$stuck = $this->createMock(IUser::class); // fails to delete: keeps its row and does not stop the others
		$stuck->method('isEnabled')->willReturn(false);
		$stuck->method('delete')->willThrowException(new \RuntimeException('disk error'));
		$this->settings->method('protectAdmins')->willReturn(true);
		$this->gm->method('isAdmin')->willReturnCallback(fn (string $uid) => $uid === 'boss');
		$off = $this->createMock(IUser::class);
		$off->method('isEnabled')->willReturn(false);
		$back = $this->createMock(IUser::class);
		$back->method('isEnabled')->willReturn(true);
		$boss = $this->createMock(IUser::class);
		$boss->method('isEnabled')->willReturn(false);
		$this->um->method('get')->willReturnMap([['stuck', $stuck], ['off', $off], ['back', $back], ['boss', $boss], ['gone', null]]);
		$off->expects($this->once())->method('delete')->willReturn(true);
		$back->expects($this->never())->method('delete');
		$boss->expects($this->never())->method('delete');
		// Kept accounts keep their row (and SCIM id); only the date goes.
		$cleared = [];
		$this->store->method('clearPendingDelete')->willReturnCallback(function (?string $uid) use (&$cleared): void {
			$cleared[] = $uid;
		});
		$rows = [];
		$this->store->method('deleteUserRow')->willReturnCallback(function (string $uid) use (&$rows): void {
			$rows[] = $uid;
		});
		$this->assertSame(1, $this->svc->purgeDue());
		$this->assertSame(['back', 'boss'], $cleared);
		$this->assertSame(['off', 'gone'], $rows);
	}

	public function testNoPurgeWhenModeChanged(): void {
		$this->settings->method('deleteMode')->willReturn('disable');
		$this->store->expects($this->never())->method('duePurges');
		$this->assertSame(0, $this->svc->purgeDue());
	}

	public function testParallelCreateOfTheSameAccountIsAConflictNotAServerError(): void {
		$this->um->method('userExists')->willReturnOnConsecutiveCalls(false, true); // free at first, taken once ours failed
		$this->um->method('createUser')->willThrowException(new \RuntimeException('UNIQUE constraint failed: oc_users.uid'));
		try {
			$this->svc->create(['userName' => 'ann']);
			$this->fail('expected 409');
		} catch (ScimException $e) {
			$this->assertSame(409, $e->status);
		}
	}

	public function testOtherCreateFailuresStayErrors(): void {
		$this->um->method('userExists')->willReturn(false);
		$this->um->method('createUser')->willThrowException(new \RuntimeException('disk full'));
		$this->expectException(\RuntimeException::class);
		$this->svc->create(['userName' => 'ann']);
	}

	public function testARefusedCreateLeavesNoAccountBehind(): void {
		$this->um->method('userExists')->willReturn(false);
		$this->um->expects($this->never())->method('createUser');
		foreach ([['emails' => [['value' => 'nope']]], ['active' => 'maybe'], ['externalId' => str_repeat('x', 256)]] as $body) {
			try {
				$this->svc->create(['userName' => 'ann'] + $body);
				$this->fail('expected 400');
			} catch (ScimException $e) {
				$this->assertSame(400, $e->status);
			}
		}
	}

	public function testARefusedChangeChangesNothing(): void {
		$u = $this->user();
		$u->expects($this->never())->method('setDisplayName');
		$this->store->expects($this->never())->method('setUserExternalId');
		$this->expectException(ScimException::class);
		$this->svc->replace('sid', ['displayName' => 'New', 'externalId' => 'e', 'emails' => [['value' => 'nope']]]);
	}

	public function testHalfANameDoesNotReplaceTheDisplayName(): void {
		$u = $this->user();
		$u->expects($this->once())->method('setDisplayName')->with('Ann Jones');
		$this->svc->patch('sid', ['Operations' => [['op' => 'replace', 'path' => 'name.familyName', 'value' => 'Jones']]]);
		$this->svc->patch('sid', ['Operations' => [['op' => 'replace', 'value' => ['name.givenName' => 'Ann', 'name.familyName' => 'Jones']]]]);
	}

	public function testLongDisplayNameIsCut(): void {
		$u = $this->user();
		$u->expects($this->once())->method('setDisplayName')->with(str_repeat('é', 64));
		$this->svc->replace('sid', ['displayName' => str_repeat('é', 70)]);
	}
}
