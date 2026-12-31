<?php

/**
 * Unit tests for XmpPacket: the XMP packet a published PDF carries.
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

use OCA\OpenCatalogi\Service\Publication\EmbeddedTitle;
use OCA\OpenCatalogi\Service\Publication\XmpPacket;
use PHPUnit\Framework\TestCase;

/**
 * The packet carries the title and identifier, and the publisher and RSIN only when known.
 */
class XmpPacketTest extends TestCase {
	/**
	 * Title and identifier are escaped, and an unknown publisher and RSIN leave no element.
	 *
	 * @return void
	 */
	public function testTitleAndIdentifierAreEscapedAndUnknownFactsAreLeftOut(): void {
		$packet = (new XmpPacket())->packet(facts: new EmbeddedTitle('A & B <besluit>', 'ID-1'));

		$this->assertStringContainsString('<rdf:li xml:lang="x-default">A &amp; B &lt;besluit&gt;</rdf:li>', $packet);
		$this->assertStringContainsString('<dc:identifier>ID-1</dc:identifier>', $packet);
		$this->assertStringContainsString('xmlns:oc="' . XmpPacket::NAMESPACE_URI . '"', $packet);
		$this->assertStringNotContainsString('dc:publisher', $packet);
		$this->assertStringNotContainsString('oc:rsin', $packet);
	}//end testTitleAndIdentifierAreEscapedAndUnknownFactsAreLeftOut()

	/**
	 * A known publisher and RSIN each get their element; an empty one does not.
	 *
	 * @return void
	 */
	public function testAKnownPublisherAndRsinGetTheirElements(): void {
		$full = (new XmpPacket())->packet(facts: new EmbeddedTitle('T', 'ID', 'Gemeente <X>', '001234567'));
		$empty = (new XmpPacket())->packet(facts: new EmbeddedTitle('T', 'ID', '', ''));

		$this->assertStringContainsString('<dc:publisher><rdf:Bag><rdf:li>Gemeente &lt;X&gt;</rdf:li></rdf:Bag></dc:publisher>', $full);
		$this->assertStringContainsString('<oc:rsin>001234567</oc:rsin>', $full);
		$this->assertStringNotContainsString('dc:publisher', $empty);
		$this->assertStringNotContainsString('oc:rsin', $empty);
	}//end testAKnownPublisherAndRsinGetTheirElements()
}//end class
