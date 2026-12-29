<?php

/**
 * Unit tests for the instance forms the sitemap service calls: document relations and unlisted publications.
 *
 * @category Test
 * @package  Unit\Service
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
 * @spec openspec/changes/archive/2026-11-25-woo-sitemap-document-signals/specs/woo-compliance/spec.md#requirement-documents-of-one-publication-say-they-belong-together-req-wsd-002
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\Publication\UnlistedPublications;
use OCA\OpenCatalogi\Service\SitemapDocumentRelations;
use PHPUnit\Framework\TestCase;

/**
 * Each instance form answers what its static form answers.
 */
class SitemapInstanceFormsTest extends TestCase {
	/**
	 * A publication with no files has no document relations and no main-document violation.
	 *
	 * @return void
	 */
	public function testAPublicationWithoutFilesHasNoRelationsOrViolation(): void {
		$relations = new SitemapDocumentRelations();
		$publication = ['id' => 'p1', '@self' => ['files' => []]];

		$this->assertSame(
			expected: SitemapDocumentRelations::forPublication(publication: $publication, apiBase: 'https://x/api/c'),
			actual: $relations->relationsOf(publication: $publication, apiBase: 'https://x/api/c')
		);
		$this->assertSame(expected: [], actual: $relations->relationsOf(publication: $publication, apiBase: 'https://x/api/c'));
		$this->assertNull(actual: $relations->violationOf(publication: $publication));
	}//end testAPublicationWithoutFilesHasNoRelationsOrViolation()

	/**
	 * Only a true flag makes a row unlisted, as an array or a serialisable entity.
	 *
	 * @return void
	 */
	public function testOnlyATrueFlagMakesARowUnlisted(): void {
		$unlisted = new UnlistedPublications();
		$entity = new class implements \JsonSerializable {
			/**
			 * The entity as OpenRegister returns it.
			 *
			 * @return array<string, bool>
			 */
			public function jsonSerialize(): array {
				return ['unlisted' => true];
			}//end jsonSerialize()
		};

		$this->assertTrue(condition: $unlisted->unlisted(row: ['unlisted' => true]));
		$this->assertTrue(condition: $unlisted->unlisted(row: ['unlisted' => '1']));
		$this->assertTrue(condition: $unlisted->unlisted(row: $entity));
		$this->assertFalse(condition: $unlisted->unlisted(row: ['unlisted' => false]));
		$this->assertFalse(condition: $unlisted->unlisted(row: ['title' => 'x']));
		$this->assertFalse(condition: $unlisted->unlisted(row: 'text'));
	}//end testOnlyATrueFlagMakesARowUnlisted()
}//end class
