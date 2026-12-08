<?php

/**
 * Unit tests for OoapiConsumerGate.
 *
 * Covers the OOAPI-008 consumer gate on its own: a feed consumer key serves the
 * request as the key's account and keeps it to its own catalogue, a wrong key is
 * refused 401, and a session caller must be an authorised consumer.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\FeedConsumerServiceInterface;
use OCA\OpenCatalogi\Contract\OoapiServiceInterface;
use OCA\OpenCatalogi\Controller\OoapiConsumerGate;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for OoapiConsumerGate.
 *
 * @covers \OCA\OpenCatalogi\Controller\OoapiConsumerGate
 */
class OoapiConsumerGateTest extends TestCase {

	/**
	 * A gate over the given session user and feed consumers.
	 *
	 * @param IUserSession                      $session   The session.
	 * @param FeedConsumerServiceInterface|null $consumers The key verifier.
	 * @param bool                              $allowed   Whether the session account is an authorised consumer.
	 *
	 * @return OoapiConsumerGate
	 */
	private function gate(IUserSession $session, ?FeedConsumerServiceInterface $consumers, bool $allowed = true): OoapiConsumerGate {
		$ooapi = $this->createMock(OoapiServiceInterface::class);
		$ooapi->method('isConsumerAllowed')->willReturn($allowed);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new OoapiConsumerGate($ooapi, $session, $l10n, $consumers);
	}

	public function testAValidKeyServesAsItsAccountAndReadsOnlyItsCatalogue(): void {
		$account = $this->createMock(IUser::class);
		$session = $this->createMock(IUserSession::class);
		$session->expects($this->once())->method('setVolatileActiveUser')->with($account);
		$session->expects($this->never())->method('getUser');
		$consumers = $this->createMock(FeedConsumerServiceInterface::class);
		$consumers->expects($this->once())->method('authenticate')->with('oc_secret123')
			->willReturn(['consumer' => ['id' => 'c-1', 'catalog' => 'cat-7'], 'user' => $account]);

		$gate = $this->gate($session, $consumers);

		$this->assertNull($gate->requireAuthenticatedConsumer('  bearer oc_secret123 '));
		$this->assertNull($gate->refuseOtherCatalog(['id' => 'cat-7']));
		$this->assertNull($gate->refuseOtherCatalog(['@self' => ['id' => 'cat-7']]));

		$other = $gate->refuseOtherCatalog(['id' => 'cat-8']);
		$this->assertSame(403, $other->getStatus());
		$this->assertSame(['error' => 'This key does not read this catalog'], $other->getData());
		$this->assertSame(403, $gate->refuseOtherCatalog([])->getStatus());
	}

	public function testAWrongKeyIsRefused401(): void {
		$session = $this->createMock(IUserSession::class);
		$session->expects($this->never())->method('setVolatileActiveUser');
		$consumers = $this->createMock(FeedConsumerServiceInterface::class);
		$consumers->method('authenticate')->willReturn(null);

		$response = $this->gate($session, $consumers)->requireAuthenticatedConsumer('Bearer oc_wrong');

		$this->assertSame(401, $response->getStatus());
		$this->assertSame(['error' => 'Invalid, revoked or expired key'], $response->getData());
	}

	public function testASessionCallerIsNotKeptToOneCatalogue(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('reader');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$consumers = $this->createMock(FeedConsumerServiceInterface::class);
		$consumers->expects($this->never())->method('authenticate');

		$gate = $this->gate($session, $consumers);

		// A non-feed bearer token is left to Nextcloud's own login.
		$this->assertNull($gate->requireAuthenticatedConsumer('Bearer nc-app-token'));
		$this->assertNull($gate->refuseOtherCatalog(['id' => 'any']));
	}

	public function testWithoutFeedConsumersAKeyFallsBackToTheSession(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);

		$response = $this->gate($session, null)->requireAuthenticatedConsumer('Bearer oc_secret');

		$this->assertSame(401, $response->getStatus());
		$this->assertSame(['error' => 'Authentication required'], $response->getData());
	}

	public function testASessionAccountThatIsNoConsumerIsRefused403(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('stranger');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$response = $this->gate($session, null, false)->requireAuthenticatedConsumer('');

		$this->assertSame(403, $response->getStatus());
		$this->assertSame(['error' => 'This account is not an authorized OOAPI consumer'], $response->getData());
	}
}//end class
