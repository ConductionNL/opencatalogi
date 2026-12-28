<?php

/**
 * Unit tests for PreviewsSeen: the record of which documents a reviewer opened.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Review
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
 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-reviewer-sees-each-document-as-the-public-will-req-wrv-001
 */

declare(strict_types=1);

namespace Unit\Service\Review;

use OCA\OpenCatalogi\Service\Review\PreviewsSeen;
use PHPUnit\Framework\TestCase;

/**
 * The reviewer's opened previews are kept once each, and only previewed kinds need one.
 */
class PreviewsSeenTest extends TestCase {
	/**
	 * A document new to the list goes last; one already in it is not added twice.
	 *
	 * @return void
	 */
	public function testADocumentIsAddedOnceAndLast(): void {
		$previews = new PreviewsSeen();

		$this->assertSame(expected: ['a', 'b'], actual: $previews->including(seen: ['a'], documentId: 'b'));
		$this->assertSame(expected: ['a', 'b'], actual: $previews->including(seen: ['a', 'b'], documentId: 'a'));
		$this->assertSame(expected: ['a'], actual: $previews->including(seen: [], documentId: 'a'));
	}//end testADocumentIsAddedOnceAndLast()

	/**
	 * The batch's record is returned as it is, and is empty when absent or not a list.
	 *
	 * @return void
	 */
	public function testTheRecordIsEmptyWhenAbsentOrMalformed(): void {
		$previews = new PreviewsSeen();

		$this->assertSame(expected: ['u1' => ['a']], actual: $previews->recordOf(batch: ['previewsSeen' => ['u1' => ['a']]]));
		$this->assertSame(expected: [], actual: $previews->recordOf(batch: []));
		$this->assertSame(expected: [], actual: $previews->recordOf(batch: ['previewsSeen' => 'text']));
	}//end testTheRecordIsEmptyWhenAbsentOrMalformed()

	/**
	 * An assessment of a kind the public never sees needs no preview; a previewed kind or no assessment does.
	 *
	 * @return void
	 */
	public function testOnlyAKindThePublicNeverSeesIsHidden(): void {
		$previews = new PreviewsSeen();

		$this->assertTrue(condition: $previews->hiddenFromPublic(assessment: ['assessment' => 'niet_openbaar']));
		$this->assertTrue(condition: $previews->hiddenFromPublic(assessment: []));
		$this->assertFalse(condition: $previews->hiddenFromPublic(assessment: ['assessment' => 'openbaar']));
		$this->assertFalse(condition: $previews->hiddenFromPublic(assessment: ['assessment' => 'deels_openbaar']));
		$this->assertFalse(condition: $previews->hiddenFromPublic(assessment: null));
	}//end testOnlyAKindThePublicNeverSeesIsHidden()
}//end class
