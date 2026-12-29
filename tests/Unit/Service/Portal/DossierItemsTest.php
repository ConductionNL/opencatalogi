<?php

/**
 * Unit tests for DossierItems: the rules a dossier applies to its own item list.
 *
 * @category Test
 * @package  Unit\Service\Portal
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
 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-resident-removes-items-and-writes-notes-req-ccol-003
 */

declare(strict_types=1);

namespace Unit\Service\Portal;

use OCA\OpenCatalogi\Exception\PortalNotFoundException;
use OCA\OpenCatalogi\Service\Portal\DossierItems;
use PHPUnit\Framework\TestCase;

/**
 * An item is held when publication and document match; a note lands on the dossier or on one item.
 */
class DossierItemsTest extends TestCase {
	/**
	 * The same publication and document is held; another document or publication is not.
	 *
	 * @return void
	 */
	public function testAnItemIsHeldWhenPublicationAndDocumentMatch(): void {
		$items = [['publication' => 'p1', 'attachment' => null], ['publication' => 'p1', 'attachment' => 'a1']];
		$rules = new DossierItems();

		$this->assertTrue(condition: $rules->holds(items: $items, entry: ['publication' => 'p1', 'attachment' => null]));
		$this->assertTrue(condition: $rules->holds(items: $items, entry: ['publication' => 'p1', 'attachment' => 'a1']));
		$this->assertFalse(condition: $rules->holds(items: $items, entry: ['publication' => 'p1', 'attachment' => 'a2']));
		$this->assertFalse(condition: $rules->holds(items: $items, entry: ['publication' => 'p2', 'attachment' => null]));
		$this->assertFalse(condition: $rules->holds(items: [], entry: ['publication' => 'p1', 'attachment' => null]));
	}//end testAnItemIsHeldWhenPublicationAndDocumentMatch()

	/**
	 * A note without an item becomes the dossier's description; with an item it lands on that item only.
	 *
	 * @return void
	 */
	public function testANoteLandsOnTheDossierOrOnOneItem(): void {
		$rules   = new DossierItems();
		$dossier = ['description' => 'old', 'items' => [['id' => 'i1', 'note' => ''], ['id' => 'i2', 'note' => '']]];

		$this->assertSame(expected: 'new', actual: $rules->noted(dossier: $dossier, note: ['itemId' => '', 'text' => 'new'])['description']);

		$noted = $rules->noted(dossier: $dossier, note: ['itemId' => 'i2', 'text' => 'hello']);
		$this->assertSame(expected: ['', 'hello'], actual: array_column($noted['items'], 'note'));
		$this->assertSame(expected: 'old', actual: $noted['description']);
	}//end testANoteLandsOnTheDossierOrOnOneItem()

	/**
	 * A note on an item the dossier does not hold is refused as not found.
	 *
	 * @return void
	 */
	public function testANoteOnAnUnknownItemIsNotFound(): void {
		$this->expectException(PortalNotFoundException::class);

		(new DossierItems())->noted(dossier: ['items' => [['id' => 'i1']]], note: ['itemId' => 'zz', 'text' => 'x']);
	}//end testANoteOnAnUnknownItemIsNotFound()
}//end class
