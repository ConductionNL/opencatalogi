<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\PublicationDates;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A publication's dates are read and written under the English or the Dutch
 * property name (PSA-006).
 *
 * @spec openspec/specs/publication-selection-actions/spec.md#requirement-the-server-reads-and-writes-the-publication-dates-under-either-name-psa-006
 */
#[CoversClass(PublicationDates::class)]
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
	 * @param array<string, mixed> $record The record.
	 * @param mixed $publication The publication date read.
	 * @param mixed $depublication The depublication date read.
	 *
	 * @return void
	 */
	#[DataProvider('records')]
	public function testReadsTheDateUnderEitherName(array $record, mixed $publication, mixed $depublication): void {
		$this->assertSame($publication, PublicationDates::publication(data: $record));
		$this->assertSame($depublication, PublicationDates::depublication(data: $record));
	}//end testReadsTheDateUnderEitherName()

	/**
	 * A write lands on the name the record uses, the English one when it uses neither.
	 *
	 * @return void
	 */
	public function testWritesTheNameTheRecordUses(): void {
		$this->assertSame(
			['publicatiedatum' => '2026-01-10'],
			PublicationDates::withPublication(data: ['publicatiedatum' => null], value: '2026-01-10')
		);
		$this->assertSame(
			['title' => 'Besluit', 'depublicationDate' => '2026-02-01'],
			PublicationDates::withDepublication(data: ['title' => 'Besluit'], value: '2026-02-01')
		);
	}//end testWritesTheNameTheRecordUses()

	/**
	 * A date the record does not carry yet follows the naming of its other date.
	 *
	 * @return void
	 */
	public function testAMissingDateFollowsTheNamingOfTheOtherDate(): void {
		$this->assertSame(
			['publicatiedatum' => '2026-01-10', 'depublicatiedatum' => '2026-02-01'],
			PublicationDates::withDepublication(data: ['publicatiedatum' => '2026-01-10'], value: '2026-02-01')
		);
		$this->assertSame(
			['publicationDate' => '2026-01-10', 'depublicationDate' => '2026-02-01'],
			PublicationDates::withDepublication(data: ['publicationDate' => '2026-01-10'], value: '2026-02-01')
		);
	}//end testAMissingDateFollowsTheNamingOfTheOtherDate()

	/**
	 * A record that carries both names gets the value under both, so a stale
	 * value under the other name cannot win a later read.
	 *
	 * @return void
	 */
	public function testWritesBothNamesWhenTheRecordCarriesBoth(): void {
		$record = ['depublicationDate' => null, 'depublicatiedatum' => '2020-01-01'];

		$cleared = PublicationDates::withDepublication(data: $record, value: null);

		$this->assertSame(['depublicationDate' => null, 'depublicatiedatum' => null], $cleared);
		$this->assertNull(PublicationDates::depublication(data: $cleared));
	}//end testWritesBothNamesWhenTheRecordCarriesBoth()
}//end class
