<?php

/**
 * Unit tests for PlainSummaryProvenance and PlainSummaryRefusal.
 *
 * Covers who accepts a plain summary and when, the provider kept only on an ai
 * draft, the provenance held for one save of exactly that text, and the
 * refusal's reason and status accessors.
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

namespace Unit\Service\Publication;

use DateTime;
use OCA\OpenCatalogi\Service\Publication\PlainSummaryProvenance;
use OCA\OpenCatalogi\Service\Publication\PlainSummaryRefusal;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for PlainSummaryProvenance and PlainSummaryRefusal.
 *
 * @covers \OCA\OpenCatalogi\Service\Publication\PlainSummaryProvenance
 * @covers \OCA\OpenCatalogi\Service\Publication\PlainSummaryRefusal
 */
class PlainSummaryProvenanceTest extends TestCase {

	/**
	 * The provenance keeper with a fixed clock and the given user.
	 *
	 * @param string|null $uid The signed-in user, or null for none.
	 *
	 * @return PlainSummaryProvenance
	 */
	private function provenance(?string $uid): PlainSummaryProvenance {
		$session = $this->createMock(IUserSession::class);
		$user    = null;
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}

		$session->method('getUser')->willReturn($user);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime('2026-12-01T09:30:00+00:00'));

		return new PlainSummaryProvenance($session, $time);
	}

	public function testAnAiDraftNamesItsProviderAndTheAcceptingUser(): void {
		$this->assertSame(
			['generatedBy' => 'ai', 'provider' => 'llm-x', 'at' => '2026-12-01T09:30:00+00:00', 'acceptedBy' => 'alice'],
			$this->provenance('alice')->acceptedNow('ai', 'llm-x')
		);
	}

	public function testAPersonsTextCarriesNoProviderAndWithoutAUserTheSystemAccepts(): void {
		$this->assertSame(
			['generatedBy' => 'person', 'at' => '2026-12-01T09:30:00+00:00', 'acceptedBy' => 'system'],
			$this->provenance(null)->acceptedNow('person', 'llm-x')
		);
		$this->assertSame(
			['generatedBy' => 'ai', 'at' => '2026-12-01T09:30:00+00:00', 'acceptedBy' => 'bob'],
			$this->provenance('bob')->acceptedNow('ai', '')
		);
	}

	public function testHeldProvenanceIsTakenOnceForTheSameTrimmedText(): void {
		$keeper = $this->provenance('alice');
		$keeper->expect('  Een korte samenvatting.  ', ['generatedBy' => 'person']);

		$this->assertNull($keeper->take('Een andere tekst.'));
		$this->assertSame(['generatedBy' => 'person'], $keeper->take('Een korte samenvatting.'));
		$this->assertNull($keeper->take('Een korte samenvatting.'));
	}

	public function testForgottenProvenanceIsNotTaken(): void {
		$keeper = $this->provenance('alice');
		$keeper->expect('Tekst', ['generatedBy' => 'ai']);
		$keeper->forget(' Tekst ');

		$this->assertNull($keeper->take('Tekst'));
	}

	public function testTheRefusalCarriesItsReasonStatusAndMessage(): void {
		$refusal = new PlainSummaryRefusal('no-provider', 503, 'No text assistant is set up.');

		$this->assertSame('no-provider', $refusal->reason());
		$this->assertSame(503, $refusal->status());
		$this->assertSame('No text assistant is set up.', $refusal->getMessage());
	}
}//end class
