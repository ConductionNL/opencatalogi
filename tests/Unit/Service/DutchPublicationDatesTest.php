<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use DateTimeImmutable;
use OCA\OpenCatalogi\Service\ChecksPublicationWindow;
use OCA\OpenCatalogi\Service\Publication\PublicationStateService;
use OCA\OpenCatalogi\Service\PublicationQueryService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The server's visibility and state checks read a publication's dates under
 * the Dutch names too, and its publish and withdraw write the name the record
 * uses (PSA-006).
 *
 * @spec openspec/specs/publication-selection-actions/spec.md#requirement-the-server-reads-and-writes-the-publication-dates-under-either-name-psa-006
 */
class DutchPublicationDatesTest extends TestCase {
	/**
	 * A Woo document published under the Dutch name is public, and a withdrawn
	 * one is not, by the publication-window check.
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
	 * The public publications API admits a document published under the Dutch name.
	 *
	 * @return void
	 */
	public function testThePublicCheckReadsTheDutchNames(): void {
		$service = new PublicationQueryService(container: $this->createMock(ContainerInterface::class));

		$this->assertTrue($service->isObjectPublic(objectData: ['publicatiedatum' => '2020-01-10']));
		$this->assertFalse($service->isObjectPublic(objectData: ['publicatiedatum' => '2020-01-10', 'depublicatiedatum' => '2021-01-01']));
	}//end testThePublicCheckReadsTheDutchNames()

	/**
	 * A published record's state follows its Dutch dates.
	 *
	 * @return void
	 */
	public function testTheStateReadsTheDutchNames(): void {
		$states = new PublicationStateService();
		$now = new DateTimeImmutable('2026-06-15T12:00:00Z');

		$this->assertSame('public', $states->stateOf(publication: ['status' => 'published', 'publicatiedatum' => '2026-01-10'], now: $now));
		$this->assertSame('scheduled', $states->stateOf(publication: ['status' => 'published', 'publicatiedatum' => '2026-07-01'], now: $now));
		$this->assertSame('withdrawn', $states->stateOf(publication: ['status' => 'published', 'publicatiedatum' => '2026-01-10', 'depublicatiedatum' => '2026-06-01'], now: $now));
	}//end testTheStateReadsTheDutchNames()

	/**
	 * Publishing and withdrawing a record with Dutch dates writes the Dutch names.
	 *
	 * @return void
	 */
	public function testPublishAndWithdrawWriteTheNameTheRecordUses(): void {
		$states = new PublicationStateService();
		$now = new DateTimeImmutable('2026-06-15T12:00:00Z');
		$record = ['title' => 'Besluit', 'publicatiedatum' => null, 'depublicatiedatum' => '2026-06-01'];

		$published = $states->publishedRecord(publication: $record, now: $now);
		$this->assertSame('2026-06-15T12:00:00+00:00', $published['publicatiedatum']);
		$this->assertArrayNotHasKey('publicationDate', $published);
		$this->assertArrayNotHasKey('depublicatiedatum', $published);

		$withdrawn = $states->withdrawnRecord(publication: ['publicatiedatum' => '2026-01-10'], now: $now);
		$this->assertSame('2026-06-15T12:00:00+00:00', $withdrawn['depublicatiedatum']);
		$this->assertArrayNotHasKey('depublicationDate', $withdrawn);
	}//end testPublishAndWithdrawWriteTheNameTheRecordUses()
}//end class
