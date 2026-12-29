<?php

/**
 * The facts written into a published file: title, identifier, publisher and RSIN.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-the-published-file-carries-its-official-title-req-pff-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\EmbeddedTitle;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Service\Publication\EmbeddedTitle
 */
class EmbeddedTitleTest extends TestCase {

	/**
	 * Publisher and RSIN are unknown unless given.
	 *
	 * @return void
	 */
	public function testPublisherAndRsinDefaultToUnknown(): void {
		$title = new EmbeddedTitle('Annual report 2025', 'PUB-1');

		$this->assertSame('Annual report 2025', $title->title);
		$this->assertSame('PUB-1', $title->identifier);
		$this->assertNull($title->publisher);
		$this->assertNull($title->rsin);
	}//end testPublisherAndRsinDefaultToUnknown()

	/**
	 * Every fact given is kept as given.
	 *
	 * @return void
	 */
	public function testKeepsEveryFactGiven(): void {
		$title = new EmbeddedTitle('Budget', 'PUB-2', 'Gemeente Baarn', '123456782');

		$this->assertSame('Gemeente Baarn', $title->publisher);
		$this->assertSame('123456782', $title->rsin);
	}//end testKeepsEveryFactGiven()
}//end class
