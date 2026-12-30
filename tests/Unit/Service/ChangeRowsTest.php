<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use JsonSerializable;
use OCA\OpenCatalogi\Service\ChangeRows;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the helpers that read a change row.
 *
 * @covers \OCA\OpenCatalogi\Service\ChangeRows
 */
class ChangeRowsTest extends TestCase {

	/**
	 * The update moment is read from the row's own metadata, in UTC.
	 *
	 * @return void
	 */
	public function testUpdatedAtReadsTheMetadataMomentInUtc(): void {
		$moment = (new ChangeRows())->updatedAt(['@self' => ['updated' => '2026-12-29T10:30:00+01:00']]);

		$this->assertNotNull($moment);
		$this->assertSame('2026-12-29T09:30:00+00:00', $moment->format('c'));
	}

	/**
	 * A row without a readable update moment has none.
	 *
	 * @return void
	 */
	public function testUpdatedAtIsNullWithoutAReadableMoment(): void {
		$rows = new ChangeRows();

		$this->assertNull($rows->updatedAt([]));
		$this->assertNull($rows->updatedAt(['@self' => ['updated' => '']]));
		$this->assertNull($rows->updatedAt(['@self' => ['updated' => 'not a date at all']]));
	}

	/**
	 * The uuid wins over the plain id, and a row with neither has an empty id.
	 *
	 * @return void
	 */
	public function testRowIdPrefersTheUuidThenTheId(): void {
		$rows = new ChangeRows();

		$this->assertSame('uuid-1', $rows->rowId(['@self' => ['uuid' => 'uuid-1'], 'id' => 'plain']));
		$this->assertSame('plain', $rows->rowId(['id' => 'plain']));
		$this->assertSame('7', $rows->rowId(['id' => 7]));
		$this->assertSame('', $rows->rowId([]));
	}

	/**
	 * An array passes through, and a serialisable object becomes its array.
	 *
	 * @return void
	 */
	public function testToArrayAcceptsArraysAndSerialisableObjects(): void {
		$rows = new ChangeRows();
		$object = new class implements JsonSerializable {

			/**
			 * The data the object serialises to.
			 *
			 * @return array<string, string>
			 */
			public function jsonSerialize(): array {
				return ['id' => 'from-object'];
			}
		};

		$this->assertSame(['a' => 1], $rows->toArray(['a' => 1]));
		$this->assertSame(['id' => 'from-object'], $rows->toArray($object));
	}

	/**
	 * Anything else is an empty row.
	 *
	 * @return void
	 */
	public function testToArrayIsEmptyForOtherValues(): void {
		$rows = new ChangeRows();

		$this->assertSame([], $rows->toArray('text'));
		$this->assertSame([], $rows->toArray(null));
		$this->assertSame([], $rows->toArray(new \stdClass()));
	}
}
