<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service\Redaction;

use OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor;
use OCA\OpenCatalogi\Service\Redaction\RedactionLogs;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RedactionLogs::class)]
final class RedactionLogsTest extends TestCase {

	public function testRowsThatAreNotArraysAreSkippedAndEmptyGroundsDropped(): void {
		$log = (new RedactionLogs())->entries([
			'not a row',
			['relation_id' => '4', 'entity_type' => 'PERSON', 'position_start' => 1, 'position_end' => 5, 'entity_value' => 'Jan', 'bases' => ['5.1.2e', '', null, []]],
		]);

		self::assertSame([[
			'relationId' => 4,
			'entityType' => 'PERSON',
			'positionStart' => 1,
			'positionEnd' => 5,
			'value' => 'Jan',
			'grounds' => ['5.1.2e'],
		]], $log);
	}

	public function testTheStateOfALog(): void {
		$logs = new RedactionLogs();
		self::assertSame(DocumentRedactor::LOG_UNREADABLE, $logs->state('x'));
		self::assertSame(DocumentRedactor::LOG_EMPTY, $logs->state([]));
		self::assertSame(DocumentRedactor::LOG_UNGROUNDED, $logs->state([['grounds' => []]]));
		self::assertSame(DocumentRedactor::LOG_GROUNDED, $logs->state([['grounds' => ['5.1.2e']]]));
	}
}
