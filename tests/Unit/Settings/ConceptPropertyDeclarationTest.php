<?php

/**
 * The publication properties that hold a list member declare their scheme to OpenRegister.
 *
 * A property that stores the resource address (URI) of a concept carries
 * `x-openregister-concepts` with its scheme and `store: uri`, so OpenRegister
 * refuses a value outside the scheme on every write. The properties that
 * store a code keep their check in the app until they store the URI
 * (decision of 28 Nov 2026, option b). These tests merge the shipped files
 * the way SettingsService does and read the result with OpenRegister's own
 * declaration reader.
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
 *
 * @spec openspec/changes/woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
 */

declare(strict_types=1);

namespace Unit\Settings;

use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenCatalogi\Service\TooiVocabularyService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Concept declarations on the merged publication schema.
 */
class ConceptPropertyDeclarationTest extends TestCase {

	private const SETTINGS = __DIR__ . '/../../../lib/Settings';

	private const FACTORY = 'OCA\\OpenRegister\\Service\\Vocabulary\\CodedPropertyDeclarationFactory';

	/**
	 * The publication schema as the app imports it: the base file with every fragment merged on.
	 *
	 * @return array<string, mixed>
	 */
	private function mergedPublication(): array {
		$merge = new ReflectionMethod(SettingsService::class, 'mergeRegisterFragments');
		$base = json_decode((string)file_get_contents(self::SETTINGS . '/publication_register.json'), true);
		$merged = $merge->invoke(null, $base, self::SETTINGS . '/register.d');

		return $merged['components']['schemas']['publication'];
	}

	/**
	 * The URI-valued list property declares its scheme; the code-valued ones declare nothing yet.
	 *
	 * @return void
	 */
	public function testListPropertiesDeclareTheirScheme(): void {
		$properties = $this->mergedPublication()['properties'];

		$this->assertSame(
			['scheme' => TooiVocabularyService::DOCUMENT_TYPE_SCHEME, 'store' => 'uri'],
			$properties['documentsoort']['x-openregister-concepts']
		);
		foreach (['wooCategory', 'soortHandeling', 'language'] as $codeValued) {
			$this->assertArrayHasKey($codeValued, $properties);
			$this->assertArrayNotHasKey(
				'x-openregister-concepts',
				$properties[$codeValued],
				$codeValued . ' stores a code, not a URI: declaring it would refuse every stored value'
			);
		}
	}

	/**
	 * The declaration keeps the picker and the type it merges onto.
	 *
	 * @return void
	 */
	public function testTheDeclarationMergesOntoTheExistingProperty(): void {
		$documentsoort = $this->mergedPublication()['properties']['documentsoort'];

		$this->assertSame('string', $documentsoort['type']);
		$this->assertSame('uri', $documentsoort['x-options-from']['valueField']);
		$this->assertTrue(version_compare($this->mergedPublication()['version'], '0.0.26', '>'), $this->mergedPublication()['version']);
	}

	/**
	 * OpenRegister's own reader finds the declaration on the merged property.
	 *
	 * @return void
	 */
	public function testOpenRegisterReadsTheDeclaration(): void {
		$this->assertTrue(class_exists(self::FACTORY), 'OpenRegister is checked out beside the app');

		$factory = new (self::FACTORY)();
		$declarations = $factory->fromProperties($this->mergedPublication()['properties']);

		$this->assertSame(['documentsoort'], array_keys($declarations));
		$this->assertSame(TooiVocabularyService::DOCUMENT_TYPE_SCHEME, $declarations['documentsoort']->scheme);
		$this->assertSame('uri', $declarations['documentsoort']->store);
	}
}
