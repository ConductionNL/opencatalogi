<?php

/**
 * How the properties of an object are read, from an entity or from a plain object.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\ObjectProperties;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Service\Publication\ObjectProperties
 */
class ObjectPropertiesTest extends TestCase {

	/**
	 * An object with a serialisation answers that serialisation, not its fields.
	 *
	 * @return void
	 */
	public function testAnswersTheSerialisationWhenTheObjectHasOne(): void {
		$object = new class () implements \JsonSerializable {

			public string $hidden = 'field';

			/**
			 * @return array<string, string>
			 */
			public function jsonSerialize(): array {
				return ['title' => 'Annual report'];
			}//end jsonSerialize()
		};

		$this->assertSame(['title' => 'Annual report'], ObjectProperties::fromObject($object));
	}//end testAnswersTheSerialisationWhenTheObjectHasOne()

	/**
	 * A plain object answers its public fields.
	 *
	 * @return void
	 */
	public function testAnswersThePublicFieldsOfAPlainObject(): void {
		$object = new \stdClass();
		$object->title = 'Budget';
		$object->status = 'draft';

		$this->assertSame(['title' => 'Budget', 'status' => 'draft'], ObjectProperties::fromObject($object));
	}//end testAnswersThePublicFieldsOfAPlainObject()

	/**
	 * A serialisation that is not an array falls back to the public fields.
	 *
	 * @return void
	 */
	public function testFallsBackToFieldsWhenTheSerialisationIsNotAnArray(): void {
		$object = new class () {

			public string $title = 'Memo';

			/**
			 * @return string
			 */
			public function jsonSerialize(): string {
				return 'not an array';
			}//end jsonSerialize()
		};

		$this->assertSame(['title' => 'Memo'], ObjectProperties::fromObject($object));
	}//end testFallsBackToFieldsWhenTheSerialisationIsNotAnArray()
}//end class
