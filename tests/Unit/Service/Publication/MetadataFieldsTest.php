<?php

/**
 * Unit tests for MetadataFields: the Dublin Core and ODF fields of an office document's metadata part.
 *
 * @category Test
 * @package  Unit\Service\Publication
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
 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2c
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use DOMDocument;
use DOMElement;
use OCA\OpenCatalogi\Service\Publication\MetadataFields;
use PHPUnit\Framework\TestCase;

/**
 * An existing element or field is changed in place; a missing one is added once.
 */
class MetadataFieldsTest extends TestCase {
	private const META_NS = 'urn:oasis:names:tc:opendocument:xmlns:meta:1.0';

	/**
	 * A meta element in an ODF document.
	 *
	 * @param string $inner Markup placed inside it.
	 *
	 * @return DOMElement
	 */
	private function meta(string $inner = ''): DOMElement {
		$doc = new DOMDocument();
		$doc->loadXML('<office:meta xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:meta="' . self::META_NS . '" xmlns:dc="http://purl.org/dc/elements/1.1/">' . $inner . '</office:meta>');

		return $doc->documentElement;
	}//end meta()

	/**
	 * A missing field is added with its name and value; an existing one is changed, not duplicated.
	 *
	 * @return void
	 */
	public function testAFieldIsAddedOnceAndThenChanged(): void {
		$meta   = $this->meta();
		$fields = new MetadataFields();

		$fields->odfField(meta: $meta, name: 'rsin')->textContent = '1';
		$fields->odfField(meta: $meta, name: 'rsin')->textContent = '2';

		$found = $meta->getElementsByTagNameNS(self::META_NS, 'user-defined');
		$this->assertSame(expected: 1, actual: $found->length);
		$this->assertSame(expected: '2', actual: $found->item(0)->textContent);
		$this->assertSame(expected: 'rsin', actual: $found->item(0)->getAttributeNS(self::META_NS, 'name'));
	}//end testAFieldIsAddedOnceAndThenChanged()

	/**
	 * A Dublin Core element is created when absent and found again afterwards.
	 *
	 * @return void
	 */
	public function testADublinCoreElementIsMadeOnceAndFoundAgain(): void {
		$meta   = $this->meta();
		$fields = new MetadataFields();

		$first = $fields->dcElement(parent: $meta, name: 'dc:title');
		$first->textContent = 'Besluit';
		$again = $fields->dcElement(parent: $meta, name: 'dc:title');

		$this->assertSame(expected: $first, actual: $again);
		$this->assertSame(expected: 1, actual: $meta->getElementsByTagNameNS('http://purl.org/dc/elements/1.1/', 'title')->length);
		$this->assertSame(expected: 'Besluit', actual: $again->textContent);
	}//end testADublinCoreElementIsMadeOnceAndFoundAgain()
}//end class
