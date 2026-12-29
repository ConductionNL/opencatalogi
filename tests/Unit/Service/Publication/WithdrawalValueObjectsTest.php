<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\PublicationTakeDownRequest;
use OCA\OpenCatalogi\Service\Publication\WithdrawalReason;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WithdrawalReason::class)]
#[CoversClass(PublicationTakeDownRequest::class)]
class WithdrawalValueObjectsTest extends TestCase {
	public function testTheReasonHoldsWhyWhoAndTheTombstoneChoices(): void {
		$reason = new WithdrawalReason(
			reason: 'Published by mistake.',
			actor: 'alice',
			tombstone: ['publicReason' => 'Withdrawn', 'tombstoneShowsTitle' => false],
		);

		$this->assertSame('Published by mistake.', $reason->reason);
		$this->assertSame('alice', $reason->actor);
		$this->assertSame(['publicReason' => 'Withdrawn', 'tombstoneShowsTitle' => false], $reason->tombstone);
	}

	public function testTheTombstoneDefaultsToEmptySoTheSchemaDefaultsApply(): void {
		$reason = new WithdrawalReason(reason: 'Duplicate.', actor: 'bob');

		$this->assertSame([], $reason->tombstone);
	}

	public function testTheRequestCarriesTheIdThePropertiesAndTheReason(): void {
		$why = new WithdrawalReason(reason: 'Duplicate.', actor: 'bob');
		$request = new PublicationTakeDownRequest(id: 'pub-9', properties: ['title' => 'Plan'], why: $why);

		$this->assertSame('pub-9', $request->id);
		$this->assertSame(['title' => 'Plan'], $request->properties);
		$this->assertSame($why, $request->why);
	}
}
