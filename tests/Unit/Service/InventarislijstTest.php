<?php

/**
 * Unit tests for Inventarislijst::buildInventarislijst(): one row per assessment.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\Inventarislijst;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for Inventarislijst.
 */
#[CoversClass(Inventarislijst::class)]
final class InventarislijstTest extends TestCase {

	public function testGroundsThatAreNoListAreLeftEmpty(): void {
		$asked = [];
		$list = new Inventarislijst(
			batch: static function (string $id) use (&$asked): array {
				$asked[] = $id;
				return ['id' => $id];
			},
			assessments: static fn (array $batch): array => [
				['fileName' => 'a.pdf', 'assessment' => 'custom', 'weigeringsgronden' => 'not-a-list', 'assessedAt' => '2026-11-02T10:00:00Z'],
				['documentReference' => 'ref-2', 'weigeringsgronden' => ['5.1.1c', '5.1.2e']],
			]
		);

		$rows = $list->buildInventarislijst(batchId: 'batch-1');

		$this->assertSame(['batch-1'], $asked);
		$this->assertSame(
			['volgnummer' => '1', 'document' => 'a.pdf', 'datum' => '2026-11-02', 'beoordeling' => 'custom', 'weigeringsgronden' => ''],
			$rows[0]
		);
		$this->assertSame('2', $rows[1]['volgnummer']);
		$this->assertSame('ref-2', $rows[1]['document']);
		$this->assertSame('Te beoordelen', $rows[1]['beoordeling']);
		$this->assertSame('5.1.1c; 5.1.2e', $rows[1]['weigeringsgronden']);
	}
}//end class
