<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\DcatValues;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DcatValues::class)]
final class DcatValuesTest extends TestCase {

	public function testAListOrEmptyValueIsNotLanguageKeyedAndIsLeftAsItIs(): void {
		$values = new DcatValues();
		self::assertSame(['a', 'b'], $values->languageTaggedLiterals(['a', 'b']));
		self::assertSame([], $values->languageTaggedLiterals([]));
	}

	public function testALanguageKeyedValueBecomesLiteralsDutchFirst(): void {
		self::assertSame(
			[['@value' => 'Hallo', '@language' => 'nl'], ['@value' => 'Hello', '@language' => 'en']],
			(new DcatValues())->languageTaggedLiterals(['en' => 'Hello', 'nl' => 'Hallo'])
		);
	}

	public function testAPathThroughAScalarResolvesToNull(): void {
		$values = new DcatValues();
		self::assertNull($values->extractValue(['title' => 'x'], 'title.nl'));
		self::assertSame('y', $values->extractValue(['meta' => ['summary' => 'y']], 'meta.summary'));
	}
}
