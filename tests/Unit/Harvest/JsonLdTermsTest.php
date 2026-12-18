<?php

/**
 * Tests for the JSON-LD term expansion and the schema.org node lookup of a harvested page.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Harvest
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

use DOMDocument;
use DOMXPath;
use OCA\OpenCatalogi\Harvest\JsonLdTerms;
use OCA\OpenCatalogi\Harvest\SchemaOrgNodes;
use PHPUnit\Framework\TestCase;

/**
 * A context entry that is no term, an unknown prefix, and a node whose type is no list.
 *
 * @covers \OCA\OpenCatalogi\Harvest\JsonLdTerms
 * @covers \OCA\OpenCatalogi\Harvest\SchemaOrgNodes
 */
class JsonLdTermsTest extends TestCase {

	/**
	 * A context entry that is neither an IRI nor a definition with `@id` defines nothing.
	 *
	 * @return void
	 */
	public function testAContextEntryWithoutAnIdDefinesNothing(): void {
		$terms = new JsonLdTerms(
			context: [
				'ex' => 'https://example.org/ns#',
				'broken' => ['@type' => '@id'],
				'count' => 42,
				'home' => ['@id' => 'ex:home', '@type' => '@id'],
			]
		);

		$this->assertNull($terms->expand(name: 'broken'));
		$this->assertNull($terms->expand(name: 'count'));
		$this->assertSame(['https://example.org/ns#home', true], $terms->expand(name: 'home'));
	}//end testAContextEntryWithoutAnIdDefinesNothing()

	/**
	 * A prefixed name whose prefix neither the document nor DCAT knows is not expanded.
	 *
	 * @return void
	 */
	public function testAnUnknownPrefixIsNotExpanded(): void {
		$terms = new JsonLdTerms(context: ['ex' => 'https://example.org/ns#']);

		$this->assertNull($terms->expand(name: 'nope:thing'));
		$this->assertNull($terms->expandKey(key: 'nope:thing'));
		$this->assertSame(['https://example.org/ns#thing', false], $terms->expand(name: 'ex:thing'));
	}//end testAnUnknownPrefixIsNotExpanded()

	/**
	 * A node whose `@type` is neither a string nor a list is skipped for the next one that matches.
	 *
	 * @return void
	 */
	public function testANodeWithAnUnreadableTypeIsSkipped(): void {
		$html = '<html><head>'
			. '<script type="application/ld+json">{"@type": 7, "name": "Odd"}</script>'
			. '<script type="application/ld+json">{"@type": ["Thing", "schema:Article"], "name": "Artikel"}</script>'
			. '</head><body></body></html>';
		$document = new DOMDocument();
		$document->loadHTML($html);

		$node = (new SchemaOrgNodes())->first(xpath: new DOMXPath($document), types: ['Article']);

		$this->assertSame('Artikel', $node['name'] ?? null);
	}//end testANodeWithAnUnreadableTypeIsSkipped()
}//end class
