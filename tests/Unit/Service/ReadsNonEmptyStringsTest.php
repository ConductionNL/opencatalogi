<?php

/**
 * Tests for the trait that reads a value as a non-empty string or none.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\ReadsNonEmptyStrings;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Service\ReadsNonEmptyStrings
 */
class ReadsNonEmptyStringsTest extends TestCase {

	/**
	 * A text with content is answered as it is, untrimmed; blank text and anything not a string is none.
	 *
	 * @return void
	 */
	public function testOnlyAStringWithContentIsAnswered(): void {
		$reader = new class {
			use ReadsNonEmptyStrings;

			/**
			 * @param mixed $value The value.
			 *
			 * @return string|null
			 */
			public function read(mixed $value): ?string {
				return $this->stringOrNull($value);
			}
		};

		$this->assertSame('Gemeente Zuiddrecht', $reader->read('Gemeente Zuiddrecht'));
		$this->assertSame(' 0 ', $reader->read(' 0 '));
		$this->assertNull($reader->read(''));
		$this->assertNull($reader->read(" \t\n"));
		$this->assertNull($reader->read(null));
		$this->assertNull($reader->read(42));
		$this->assertNull($reader->read(['x']));
	}//end testOnlyAStringWithContentIsAnswered()
}//end class
