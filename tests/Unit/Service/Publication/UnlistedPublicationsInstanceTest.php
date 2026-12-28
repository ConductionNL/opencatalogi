<?php

/**
 * Unit tests for the instance form of UnlistedPublications: a page without its unlisted rows.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Publication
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
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-public-publication-can-be-unlisted-and-put-back-req-plc-006
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\UnlistedPublications;
use PHPUnit\Framework\TestCase;

/**
 * The instance form drops the unlisted rows and lowers the total, like the static form.
 */
class UnlistedPublicationsInstanceTest extends TestCase {
	/**
	 * Unlisted rows leave the page and the total drops by as many.
	 *
	 * @return void
	 */
	public function testUnlistedRowsLeaveThePageAndTheTotalDrops(): void {
		$page = ['results' => [['id' => 1], ['id' => 2, 'unlisted' => true], ['id' => 3, 'unlisted' => '1']], 'total' => 10];

		$listed = (new UnlistedPublications())->listedOnly(page: $page);

		$this->assertSame(expected: [['id' => 1]], actual: $listed['results']);
		$this->assertSame(expected: 8, actual: $listed['total']);
		$this->assertSame(expected: UnlistedPublications::withoutUnlisted(page: $page), actual: $listed);
	}//end testUnlistedRowsLeaveThePageAndTheTotalDrops()

	/**
	 * A page without a results list comes back unchanged.
	 *
	 * @return void
	 */
	public function testAPageWithoutResultsIsUnchanged(): void {
		$page = ['total' => 3];

		$this->assertSame(expected: $page, actual: (new UnlistedPublications())->listedOnly(page: $page));
	}//end testAPageWithoutResultsIsUnchanged()
}//end class
