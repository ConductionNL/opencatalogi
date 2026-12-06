<?php

/**
 * Unit tests for CallerRights.
 *
 * @category Test
 * @package  Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\CallerRights;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Unit\Support\AllowingCapabilityRights;

/**
 * The signed-in caller and the capabilities they hold, failing closed (REQ-WAB-004).
 *
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
 */
#[CoversClass(CallerRights::class)]
class CallerRightsTest extends TestCase {

	/**
	 * A session whose user has the given id, or no user for null.
	 *
	 * @param string|null $uid The user id, null for an anonymous session.
	 *
	 * @return IUserSession The session.
	 */
	private function session(?string $uid): IUserSession {
		$user = null;
		if ($uid !== null) {
			$user = $this->createMock(originalClassName: IUser::class);
			$user->method('getUID')->willReturn($uid);
		}

		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return $session;

	}//end session()

	/**
	 * Without a session the caller is anonymous and holds nothing.
	 *
	 * @return void
	 */
	public function testWithoutASessionTheCallerIsAnonymous(): void {
		$rights = new AllowingCapabilityRights(verdict: false);
		$caller = new CallerRights(capabilities: $rights);

		self::assertNull(actual: $caller->user());
		self::assertFalse(condition: $caller->may(verb: 'depublish'));
		self::assertSame(expected: [['depublish', null]], actual: $rights->asked);

	}//end testWithoutASessionTheCallerIsAnonymous()

	/**
	 * The session's user is the caller, and the capability is asked for that user's id.
	 *
	 * @return void
	 */
	public function testTheCapabilityIsAskedForTheSignedInUser(): void {
		$rights = new AllowingCapabilityRights(verdict: true);
		$caller = new CallerRights(userSession: $this->session(uid: 'alice'), capabilities: $rights);

		self::assertSame(expected: 'alice', actual: $caller->user()?->getUID());
		self::assertTrue(condition: $caller->may(verb: 'openInspection'));
		self::assertSame(expected: [['openInspection', 'alice']], actual: $rights->asked);

	}//end testTheCapabilityIsAskedForTheSignedInUser()

	/**
	 * Without capability rights every capability is refused, even for a signed-in user.
	 *
	 * @return void
	 */
	public function testWithoutCapabilityRightsEveryCapabilityIsRefused(): void {
		$caller = new CallerRights(userSession: $this->session(uid: 'alice'));

		self::assertSame(expected: 'alice', actual: $caller->user()?->getUID());
		self::assertFalse(condition: $caller->may(verb: 'openInspection'));

	}//end testWithoutCapabilityRightsEveryCapabilityIsRefused()

	/**
	 * A session without a user leaves the caller anonymous; the refusal is the rights' own.
	 *
	 * @return void
	 */
	public function testASessionWithoutAUserAsksForNoUser(): void {
		$rights = new AllowingCapabilityRights(verdict: false);
		$caller = new CallerRights(userSession: $this->session(uid: null), capabilities: $rights);

		self::assertNull(actual: $caller->user());
		self::assertFalse(condition: $caller->may(verb: 'publishWooBatch'));
		self::assertSame(expected: [['publishWooBatch', null]], actual: $rights->asked);

	}//end testASessionWithoutAUserAsksForNoUser()
}//end class
