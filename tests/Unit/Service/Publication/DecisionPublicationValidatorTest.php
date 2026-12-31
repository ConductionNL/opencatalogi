<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use DomainException;
use OCA\OpenCatalogi\Service\Publication\DecisionPublicationValidator;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the check that a decision may be published.
 *
 * @covers \OCA\OpenCatalogi\Service\Publication\DecisionPublicationValidator
 */
class DecisionPublicationValidatorTest extends TestCase {

	/**
	 * A decision type without a publication obligation is publishable as it stands.
	 *
	 * @return void
	 */
	public function testDecisionWithoutObligationIsPublishable(): void {
		$verdict = (new DecisionPublicationValidator())->validate([], ['publicationText' => '  Read more  ']);

		$this->assertTrue($verdict['publishable']);
		$this->assertSame([], $verdict['reasons']);
		$this->assertNull($verdict['responseDate']);
		$this->assertSame('Read more', $verdict['publicationText']);
	}

	/**
	 * An obliged decision with a date and a term gets its response date.
	 *
	 * @return void
	 */
	public function testObligedDecisionGetsItsResponseDate(): void {
		$verdict = (new DecisionPublicationValidator())->validate(
			['publicationDate' => '2026-12-01T00:00:00+00:00'],
			['publicationObligation' => true, 'responseTermDays' => 30]
		);

		$this->assertTrue($verdict['publishable']);
		$this->assertSame('2026-12-31T00:00:00+00:00', $verdict['responseDate']);
		$this->assertNull($verdict['publicationText']);
	}

	/**
	 * Without a publication date an obliged decision is refused and has no response date.
	 *
	 * @return void
	 */
	public function testObligedDecisionWithoutDateIsRefused(): void {
		$verdict = (new DecisionPublicationValidator())->validate(
			[],
			['publicationObligation' => true, 'responseTermDays' => 30]
		);

		$this->assertFalse($verdict['publishable']);
		$this->assertCount(1, $verdict['reasons']);
		$this->assertStringContainsString('no publication date', $verdict['reasons'][0]);
		$this->assertNull($verdict['responseDate']);
	}

	/**
	 * A date that cannot be read is named in the refusal.
	 *
	 * @return void
	 */
	public function testObligedDecisionWithUnreadableDateIsRefused(): void {
		$verdict = (new DecisionPublicationValidator())->validate(
			['publicationDate' => 'someday soon'],
			['publicationObligation' => true, 'responseTermDays' => 30]
		);

		$this->assertFalse($verdict['publishable']);
		$this->assertStringContainsString('"someday soon"', $verdict['reasons'][0]);
	}

	/**
	 * A missing statutory term is refused too, and gives no response date.
	 *
	 * @return void
	 */
	public function testObligedDecisionWithoutTermIsRefused(): void {
		$verdict = (new DecisionPublicationValidator())->validate(
			['publicationDate' => '2026-12-01'],
			['publicationObligation' => true]
		);

		$this->assertFalse($verdict['publishable']);
		$this->assertStringContainsString('no statutory response term', $verdict['reasons'][0]);
		$this->assertNull($verdict['responseDate']);
	}

	/**
	 * A blank publication text is none.
	 *
	 * @return void
	 */
	public function testBlankPublicationTextIsNull(): void {
		$validator = new DecisionPublicationValidator();

		$this->assertNull($validator->publicationText(['publicationText' => '   ']));
		$this->assertNull($validator->publicationText([]));
		$this->assertSame('Text', $validator->publicationText(['publicationText' => ' Text ']));
	}

	/**
	 * A publishable verdict puts the response date and text on the decision.
	 *
	 * @return void
	 */
	public function testApplyValidatedSetsResponseDateAndText(): void {
		$decision = (new DecisionPublicationValidator())->applyValidated(
			['title' => 'D1'],
			['publishable' => true, 'reasons' => [], 'responseDate' => '2026-12-31T00:00:00+00:00', 'publicationText' => 'Text']
		);

		$this->assertSame(
			['title' => 'D1', 'responseDate' => '2026-12-31T00:00:00+00:00', 'publicationText' => 'Text'],
			$decision
		);
	}

	/**
	 * A verdict with nothing to add leaves the decision as it was.
	 *
	 * @return void
	 */
	public function testApplyValidatedLeavesTheDecisionWhenThereIsNothingToAdd(): void {
		$decision = (new DecisionPublicationValidator())->applyValidated(
			['title' => 'D1'],
			['publishable' => true, 'reasons' => [], 'responseDate' => null, 'publicationText' => null]
		);

		$this->assertSame(['title' => 'D1'], $decision);
	}

	/**
	 * A refused verdict cannot be applied; the reasons are the message.
	 *
	 * @return void
	 */
	public function testApplyValidatedThrowsTheReasonsWhenRefused(): void {
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage('First reason. Second reason.');

		(new DecisionPublicationValidator())->applyValidated(
			['title' => 'D1'],
			['publishable' => false, 'reasons' => ['First reason.', 'Second reason.'], 'responseDate' => null, 'publicationText' => null]
		);
	}
}
