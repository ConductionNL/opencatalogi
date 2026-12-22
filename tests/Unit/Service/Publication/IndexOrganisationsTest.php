<?php

/**
 * The organisation a catalog names, as the national Woo index registration lists it.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\IndexOrganisations;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Service\Publication\IndexOrganisations
 */
class IndexOrganisationsTest extends TestCase {

	/**
	 * The searches made, in order.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $searches = [];

	/**
	 * IndexOrganisations over an object service that answers the given results, or throws.
	 *
	 * @param array<int, mixed>|\Throwable $answer What the search answers.
	 *
	 * @return IndexOrganisations
	 */
	private function organisations(array|\Throwable $answer): IndexOrganisations {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('searchObjects')->willReturnCallback(
			function (...$args) use ($answer) {
				$this->searches[] = $args;
				if ($answer instanceof \Throwable) {
					throw $answer;
				}

				return $answer;
			}
		);
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn($objects);

		return new IndexOrganisations(settings: $settings);
	}//end organisations()

	/**
	 * A catalog as OpenRegister hands it over.
	 *
	 * @param array<string, mixed> $data The catalog fields.
	 *
	 * @return object
	 */
	private static function catalog(array $data): object {
		return new class($data) implements \JsonSerializable {

			/**
			 * @param array<string, mixed> $data The fields.
			 */
			public function __construct(private array $data) {
			}

			/**
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return $this->data;
			}
		};
	}//end catalog()

	/**
	 * The catalog's organisation is looked up by uuid, without RBAC or multitenancy, and answered by name and TOOI.
	 *
	 * @return void
	 */
	public function testTheCatalogsOrganisationIsAnsweredByNameAndTooi(): void {
		$found = self::catalog(['name' => 'Gemeente Zuiddrecht', 'tooiIdentifier' => 'https://identifier.overheid.nl/tooi/id/gemeente/gm9999', 'oin' => 'x']);

		$organisation = $this->organisations(answer: [$found])->ofCatalog(self::catalog(['organization' => 'org-1']));

		$this->assertSame(['name' => 'Gemeente Zuiddrecht', 'tooiIdentifier' => 'https://identifier.overheid.nl/tooi/id/gemeente/gm9999'], $organisation);
		$this->assertCount(1, $this->searches);
		$this->assertSame(['@self' => ['uuid' => 'org-1']], $this->searches[0][0]);
		$this->assertFalse($this->searches[0][1], 'The lookup must not apply RBAC');
		$this->assertFalse($this->searches[0][2], 'The lookup must not apply multitenancy');
	}//end testTheCatalogsOrganisationIsAnsweredByNameAndTooi()

	/**
	 * An organisation stored as a plain array with only a title takes the title as its name and an empty TOOI.
	 *
	 * @return void
	 */
	public function testATitleStandsInForAMissingName(): void {
		$organisation = $this->organisations(answer: [['title' => 'Waterschap Oost']])->ofCatalog(self::catalog(['organization' => 'org-2']));

		$this->assertSame(['name' => 'Waterschap Oost', 'tooiIdentifier' => ''], $organisation);
	}//end testATitleStandsInForAMissingName()

	/**
	 * A catalog that names no organisation is answered none, without a search.
	 *
	 * @return void
	 */
	public function testACatalogWithoutAnOrganisationHasNone(): void {
		$organisations = $this->organisations(answer: [['name' => 'never']]);

		$this->assertNull($organisations->ofCatalog(self::catalog(['title' => 'Woo'])));
		$this->assertNull($organisations->ofCatalog(self::catalog(['organization' => ''])));
		$this->assertSame([], $this->searches);
	}//end testACatalogWithoutAnOrganisationHasNone()

	/**
	 * An organisation that is not found, or a search that fails, is answered none.
	 *
	 * @return void
	 */
	public function testAnUnknownOrUnreadableOrganisationIsNone(): void {
		$this->assertNull($this->organisations(answer: [])->ofCatalog(self::catalog(['organization' => 'gone'])));
		$this->assertNull($this->organisations(answer: ['not an object'])->ofCatalog(self::catalog(['organization' => 'odd'])));
		$this->assertNull($this->organisations(answer: new \RuntimeException('down'))->ofCatalog(self::catalog(['organization' => 'org-3'])));
	}//end testAnUnknownOrUnreadableOrganisationIsNone()
}//end class
