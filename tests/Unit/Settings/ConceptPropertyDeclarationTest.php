<?php

/**
 * Which publication properties hand their list check to OpenRegister.
 *
 * REQ-WVC-001 as amended (decision 29 Nov 2026, option (c)): a property that
 * holds a value-list member declares `x-openregister-concepts` only once every
 * writer sends the member's URI. OpenRegister's coded-property validator then
 * refuses a code or a label (live: `c_d506b718` and `advies` answered 422), so
 * declaring it earlier refuses saves the app accepts today. Until then the
 * app checks membership itself: `DiwooCompletenessListener` refuses a
 * documentsoort outside the list on every write path, and
 * `ValueListMembership` refuses a deprecated member as a new value.
 *
 * These tests merge the shipped fragments the way SettingsService does.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Settings;

use OCA\OpenCatalogi\Service\RegisterConfigurationFile;
use OCA\OpenCatalogi\Service\SettingsService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
 */
class ConceptPropertyDeclarationTest extends TestCase {

	private const SETTINGS = __DIR__ . '/../../../lib/Settings';

	/**
	 * The list properties of REQ-WVC-001, with why each is still checked by the app.
	 */
	private const LIST_PROPERTIES = [
		'wooCategory'   => 'stores the app route code (infocat001), not a concept URI',
		'soortHandeling' => 'is read off the publication, no schema declares it',
		'documentsoort' => 'stores a URI, but writers still send codes and labels',
		'language'      => 'stores a language code (nl), not a concept URI',
	];

	/**
	 * Every schema after every shipped fragment is merged in.
	 *
	 * @return array<string, array<string, mixed>> The merged schemas by key.
	 */
	private function mergedSchemas(): array {
		$merge = new ReflectionMethod(objectOrMethod: RegisterConfigurationFile::class, method: 'mergeRegisterFragments');
		$base = json_decode(json: (string)file_get_contents(filename: self::SETTINGS . '/publication_register.json'), associative: true);
		$merged = $merge->invoke(new RegisterConfigurationFile(), $base, self::SETTINGS . '/register.d');

		return $merged['components']['schemas'];
	}

	/**
	 * No list property declares the annotation while its writers send codes.
	 *
	 * @return void
	 */
	public function testAListPropertyKeepsItsCheckInTheAppUntilItsWritersSendUris(): void {
		$publication = $this->mergedSchemas()['publication'];

		foreach (self::LIST_PROPERTIES as $property => $why) {
			$declaration = $publication['properties'][$property] ?? [];
			self::assertArrayNotHasKey(
				key: 'x-openregister-concepts',
				array: $declaration,
				message: "publication.$property $why; declaring x-openregister-concepts now refuses every save that sends one"
			);
		}
	}
}//end class
