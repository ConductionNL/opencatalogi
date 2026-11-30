<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\ChecksPublicationWindow;
use OCA\OpenCatalogi\Service\PublicationDates;
use OCA\OpenCatalogi\Service\PublicationQueryService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * A publication's dates are read under the English or the Dutch property
 * name, and the server's visibility checks read them that way (PSA-006).
 *
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-server-reads-the-publication-dates-under-either-name-psa-006
 */
class PublicationDatesTest extends TestCase {
	/**
	 * Records and the publication and depublication date read from each.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: mixed, 2: mixed}>
	 */
	public static function records(): array {
		return [
			'English names' => [['publicationDate' => '2026-01-10', 'depublicationDate' => '2026-02-01'], '2026-01-10', '2026-02-01'],
			'Dutch names' => [['publicatiedatum' => '2026-01-10', 'depublicatiedatum' => '2026-02-01'], '2026-01-10', '2026-02-01'],
			'English set wins over Dutch' => [['publicationDate' => '2026-03-01', 'publicatiedatum' => '2026-01-10'], '2026-03-01', null],
			'an empty English value falls back to Dutch' => [
				['publicationDate' => '', 'publicatiedatum' => '2026-01-10', 'depublicationDate' => null, 'depublicatiedatum' => '2026-02-01'],
				'2026-01-10',
				'2026-02-01',
			],
			'neither' => [['title' => 'Besluit'], null, null],
		];
	}//end records()

	/**
	 * Each record's dates are read from the name it uses.
	 *
	 * @param array<string, mixed> $record        The record.
	 * @param mixed                $publication   The publication date read.
	 * @param mixed                $depublication The depublication date read.
	 *
	 * @return void
	 */
	#[DataProvider('records')]
	public function testReadsTheDateUnderEitherName(array $record, mixed $publication, mixed $depublication): void {
		$this->assertSame($publication, PublicationDates::publication(data: $record));
		$this->assertSame($depublication, PublicationDates::depublication(data: $record));
	}//end testReadsTheDateUnderEitherName()

	/**
	 * A Woo document published under the Dutch name is published, and a
	 * depublished or scheduled one is not, by the publication-window check.
	 *
	 * @return void
	 */
	public function testThePublicationWindowReadsTheDutchNames(): void {
		$window = new class {
			use ChecksPublicationWindow;

			/**
			 * Whether the object is published.
			 *
			 * @param array<string, mixed> $data The object.
			 *
			 * @return bool
			 */
			public function published(array $data): bool {
				return $this->isObjectPublished(objectData: $data);
			}//end published()
		};

		$this->assertTrue($window->published(data: ['publicatiedatum' => '2020-01-10']));
		$this->assertFalse($window->published(data: ['publicatiedatum' => '2020-01-10', 'depublicatiedatum' => '2021-01-01']));
		$this->assertFalse($window->published(data: ['publicatiedatum' => '2999-01-10']));
	}//end testThePublicationWindowReadsTheDutchNames()

	/**
	 * The public check admits a document published under the Dutch name and
	 * refuses one depublished under it.
	 *
	 * @return void
	 */
	public function testThePublicCheckReadsTheDutchNames(): void {
		$service = new PublicationQueryService(container: $this->createMock(ContainerInterface::class));

		$this->assertTrue($service->isObjectPublic(objectData: ['publicatiedatum' => '2020-01-10']));
		$this->assertFalse($service->isObjectPublic(objectData: ['publicatiedatum' => '2020-01-10', 'depublicatiedatum' => '2021-01-01']));
	}//end testThePublicCheckReadsTheDutchNames()
}//end class
