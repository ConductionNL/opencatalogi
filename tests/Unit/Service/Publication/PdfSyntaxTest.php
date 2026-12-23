<?php

/**
 * Unit tests for PdfSyntax.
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
 *
 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-the-published-file-carries-its-official-title-req-pff-002
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\PdfSyntax;
use OCA\OpenCatalogi\Service\Publication\TitleNotWritten;
use PHPUnit\Framework\TestCase;

/**
 * Tests for PdfSyntax.
 *
 * @covers \OCA\OpenCatalogi\Service\Publication\PdfSyntax
 */
class PdfSyntaxTest extends TestCase {

	/**
	 * A literal string keeps nested and escaped parentheses inside its value.
	 *
	 * @return void
	 */
	public function testALiteralStringKeepsNestedAndEscapedParentheses(): void {
		$bytes = '<< /Title (a (b) \\) c) /Producer (x) >>';

		[$entries, $end] = (new PdfSyntax())->dictionaryAt($bytes, 0);

		self::assertSame('(a (b) \\) c)', $entries['/Title']);
		self::assertSame('(x)', $entries['/Producer']);
		self::assertSame(strlen($bytes), $end);
	}//end testALiteralStringKeepsNestedAndEscapedParentheses()

	/**
	 * A key that does not start with a slash, and a missing opening, cannot be read.
	 *
	 * @return void
	 */
	public function testAnEntryWithoutASlashKeyAndAMissingOpeningAreRefused(): void {
		$syntax = new PdfSyntax();

		foreach (['<< Title (a) >>', 'xx/Title (a) >>'] as $bytes) {
			try {
				$syntax->dictionaryAt($bytes, 0);
				self::fail('Expected TitleNotWritten for: ' . $bytes);
			} catch (TitleNotWritten $e) {
				self::assertNotSame('', $e->getMessage());
			}
		}
	}//end testAnEntryWithoutASlashKeyAndAMissingOpeningAreRefused()

	/**
	 * A literal string that is never closed cannot be read.
	 *
	 * @return void
	 */
	public function testAnUnclosedLiteralStringIsRefused(): void {
		$this->expectException(TitleNotWritten::class);

		(new PdfSyntax())->dictionaryAt('<< /Title (a \\) >>', 0);
	}//end testAnUnclosedLiteralStringIsRefused()
}//end class
