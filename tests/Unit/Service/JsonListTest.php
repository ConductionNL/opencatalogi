<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\JsonList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(JsonList::class)]
class JsonListTest extends TestCase {
	public function testAnArrayIsReturnedAsIs(): void {
		$this->assertSame(['a', 'b'], JsonList::fromField(['a', 'b']));
	}

	public function testJsonTextIsDecoded(): void {
		$this->assertSame(['x' => 1], JsonList::fromField('{"x":1}'));
	}

	public function testAnythingElseIsAnEmptyList(): void {
		$this->assertSame([], JsonList::fromField(null));
		$this->assertSame([], JsonList::fromField(42));
		$this->assertSame([], JsonList::fromField('not json'));
		$this->assertSame([], JsonList::fromField('"a scalar"'));
	}
}
