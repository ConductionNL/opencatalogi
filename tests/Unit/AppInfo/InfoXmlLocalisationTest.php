<?php

/**
 * The App Store listing carries a Dutch summary and description of its own.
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
 * @spec openspec/specs/beta-alignment/spec.md
 */

declare(strict_types=1);

namespace Unit\AppInfo;

use PHPUnit\Framework\TestCase;

/**
 * Tests for the localised elements of appinfo/info.xml.
 */
class InfoXmlLocalisationTest extends TestCase {

	/**
	 * The text of an info.xml element in one language.
	 *
	 * @param string $element The element name.
	 * @param string $lang The language attribute.
	 *
	 * @return string The trimmed text, empty when the element is absent.
	 */
	private function text(string $element, string $lang): string {
		$xml = simplexml_load_string(data: (string)file_get_contents(filename: __DIR__ . '/../../../appinfo/info.xml'));
		foreach ($xml->{$element} as $node) {
			if ((string)$node['lang'] === $lang) {
				return trim((string)$node);
			}
		}

		return '';
	}//end text()

	public function testTheListingHasADutchSummaryAndDescriptionOfItsOwn(): void {
		foreach (['summary', 'description'] as $element) {
			$dutch = $this->text(element: $element, lang: 'nl');

			$this->assertNotSame('', $dutch, 'the Dutch ' . $element . ' exists');
			$this->assertNotSame($this->text(element: $element, lang: 'en'), $dutch, 'the Dutch ' . $element . ' is not the English one');
		}
	}//end testTheListingHasADutchSummaryAndDescriptionOfItsOwn()
}//end class
