<?php

/**
 * Unit tests for PublicReadShape: the audience decides how much `@self` a
 * public read carries, never which files; an entity and an array read alike.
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
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use JsonSerializable;
use OCA\OpenCatalogi\Service\Publication\PublicReadShape;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Service\Publication\PublicReadShape
 * @uses \OCA\OpenCatalogi\Service\Publication\PublicationLinkRules
 */
final class PublicReadShapeTest extends TestCase {

	/**
	 * A signed-in caller keeps the full envelope but still loses the files without `published`; a signed-out caller loses both.
	 *
	 * @return void
	 */
	public function testTheAudienceTrimsTheEnvelopeButNeverKeepsAnUnpublishedFile(): void {
		$files  = [['name' => 'a.pdf', 'published' => '2026-01-01'], ['name' => 'b.pdf']];
		$object = ['title' => 'A', '@self' => ['owner' => 'admin', 'files' => $files]];
		$shape  = new PublicReadShape();

		$signedIn = $shape->shape(object: $object, isAnonymous: false);
		self::assertSame(expected: 'admin', actual: $signedIn['@self']['owner']);
		self::assertSame(expected: ['a.pdf'], actual: array_column($signedIn['@self']['files'], 'name'));

		$anonymous = $shape->shape(object: $object, isAnonymous: true);
		self::assertArrayNotHasKey(key: 'owner', array: $anonymous['@self']);
		self::assertSame(expected: ['a.pdf'], actual: array_column($anonymous['@self']['files'], 'name'));
		self::assertSame(expected: 'A', actual: $anonymous['title']);
	}//end testTheAudienceTrimsTheEnvelopeButNeverKeepsAnUnpublishedFile()

	/**
	 * An entity is read through jsonSerialize(), and an object without `@self` passes untouched.
	 *
	 * @return void
	 */
	public function testAnEntityIsReadAndAnObjectWithoutSelfPassesUntouched(): void {
		$entity = new class implements JsonSerializable {
			/**
			 * @return array<string, mixed> The serialised entity.
			 */
			public function jsonSerialize(): array {
				return ['title' => 'Entity', '@self' => ['owner' => 'admin', 'id' => 'e-1']];
			}
		};
		$shape  = new PublicReadShape();

		self::assertSame(expected: ['id' => 'e-1'], actual: $shape->shape(object: $entity, isAnonymous: true)['@self']);
		self::assertSame(expected: ['title' => 'Plain'], actual: $shape->shape(object: ['title' => 'Plain'], isAnonymous: true));
	}//end testAnEntityIsReadAndAnObjectWithoutSelfPassesUntouched()
}//end class
