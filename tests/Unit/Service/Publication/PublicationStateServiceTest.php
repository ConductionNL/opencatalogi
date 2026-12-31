<?php

/**
 * Unit tests for PublicationStateService.
 *
 * The state a publication is in, and the records the publish and withdraw
 * moves write. Every record is validated against the real register schema
 * with Opis, because a record the register refuses cannot be written at all.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use DateTimeImmutable;
use OCA\OpenCatalogi\Service\Publication\DepublicationService;
use OCA\OpenCatalogi\Service\Publication\NationalIndexService;
use OCA\OpenCatalogi\Service\Publication\PublicationStateService;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the publication's visibility state and its records.
 */
class PublicationStateServiceTest extends TestCase {

	private PublicationStateService $states;

	private DateTimeImmutable $now;

	protected function setUp(): void {
		parent::setUp();
		$this->states = new PublicationStateService();
		$this->now = new DateTimeImmutable('2026-09-30T12:00:00+00:00');
	}

	/**
	 * A schema from a register file.
	 *
	 * @param string $file The register file under lib/Settings.
	 * @param string $schema The schema slug.
	 *
	 * @return array<string, mixed> The schema.
	 */
	private function schema(string $file, string $schema): array {
		$register = json_decode((string)file_get_contents(__DIR__ . '/../../../../lib/Settings/' . $file), true);
		return $register['components']['schemas'][$schema];
	}

	/**
	 * Validate a record against the real schema, properties and required list.
	 *
	 * @param array<string, mixed> $record The record.
	 * @param array<string, mixed> $schema The schema.
	 */
	private function validates(array $record, array $schema): bool {
		foreach (array_keys($record) as $key) {
			$this->assertArrayHasKey($key, $schema['properties'], 'The schema declares no "' . $key . '".');
		}

		$shape = ['type' => 'object', 'properties' => $schema['properties'], 'required' => ($schema['required'] ?? [])];
		return (new Validator())->validate(json_decode((string)json_encode($record)), (string)json_encode($shape))->isValid();
	}

	/** REQ-PPW-001: a publication date last week and no depublication date reads public. */
	public function testAPublicationWithAPastPublicationDateIsPublic(): void {
		$this->assertSame('public', $this->states->stateOf(['publicationDate' => '2026-09-23T09:00:00+00:00', 'status' => 'published'], $this->now));
	}

	/**
	 * REQ-PPW-001: a depublication date that has passed reads withdrawn.
	 *
	 * @spec openspec/specs/publications/spec.md#scenario-a-withdrawn-publication
	 */
	public function testAPassedDepublicationDateIsWithdrawn(): void {
		$publication = ['publicationDate' => '2026-09-01T09:00:00+00:00', 'depublicationDate' => '2026-09-29T09:00:00+00:00', 'status' => 'published'];
		$this->assertSame('withdrawn', $this->states->stateOf($publication, $this->now));
	}

	/** REQ-PPW-001: no publication date is a draft, a future one is scheduled, archived wins. */
	public function testDraftScheduledAndArchived(): void {
		$this->assertSame('draft', $this->states->stateOf(['title' => 'Besluit'], $this->now));
		$this->assertSame('scheduled', $this->states->stateOf(['publicationDate' => '2026-10-10T09:00:00+00:00', 'status' => 'published'], $this->now));
		$this->assertSame('archived', $this->states->stateOf(['publicationDate' => '2026-09-01T09:00:00+00:00', 'status' => 'archived'], $this->now));
		// A depublication date still ahead does not withdraw it yet.
		$this->assertSame('public', $this->states->stateOf(['publicationDate' => '2026-09-01T09:00:00+00:00', 'depublicationDate' => '2026-12-01T09:00:00+00:00', 'status' => 'published'], $this->now));
	}

	/** REQ-PPW-003: publish again clears the depublication date, and the register accepts the record. */
	public function testPublishAgainClearsTheDepublicationDate(): void {
		$stored = [
			'@self' => ['id' => 'p1'],
			'title' => 'Besluit',
			'publicationDate' => '2026-09-01T09:00:00+00:00',
			'depublicationDate' => '2026-09-29T09:00:00+00:00',
			'status' => 'published',
		];
		$record = $this->states->publishedRecord($stored, $this->now);

		$this->assertArrayNotHasKey('depublicationDate', $record);
		$this->assertArrayNotHasKey('@self', $record);
		$this->assertSame('public', $this->states->stateOf($record, $this->now));
		$this->assertTrue($this->validates($record, $this->schema('publication_register.json', 'publication')));
	}

	/** REQ-PPW-002: withdraw sets the depublication date to now, and the register accepts the record. */
	public function testWithdrawSetsTheDepublicationDateToNow(): void {
		$record = $this->states->withdrawnRecord(['title' => 'Besluit', 'publicationDate' => '2026-09-01T09:00:00+00:00', 'status' => 'published'], $this->now);

		$this->assertSame('withdrawn', $this->states->stateOf($record, $this->now));
		$this->assertTrue($this->validates($record, $this->schema('publication_register.json', 'publication')));
	}

	/** REQ-PPW-002: the Woo-index always, PLOOI only when it was delivered there. */
	public function testTheChannelsAPublicationReached(): void {
		$this->assertSame(['national-woo-index'], $this->states->channelsReached(['plooiStatus' => 'failed']));
		$this->assertSame(['national-woo-index', 'plooi'], $this->states->channelsReached(['plooiStatus' => 'delivered']));
	}

	/**
	 * REQ-PPW-002/004: the depublication the move stores is one the register accepts.
	 *
	 * An unreached channel has no acknowledgement and no answer string from
	 * the channel yet. The raw record carries those as null, which the schema
	 * refuses; the stored one leaves them out.
	 */
	public function testTheStoredDepublicationIsOneTheRegisterAccepts(): void {
		$index = $this->getMockBuilder(NationalIndexService::class)
			->disableOriginalConstructor()
			->onlyMethods(['withdraw'])
			->getMock();
		$index->method('withdraw')->willReturn(['channel' => 'plooi', 'acknowledgedAt' => null, 'answer' => null]);
		$raw = (new DepublicationService($index, $this->createMock(LoggerInterface::class)))->depublish(
			publication: ['id' => 'p1'],
			reason: 'Wrong annex attached',
			depublishedBy: 'redacteur',
			channels: ['plooi'],
			now: $this->now
		);
		$raw['file'] = '4711';

		$schema = $this->schema('register.d/publication-inspection-and-the-national-indexes.json', 'depublication');
		$this->assertFalse($this->validates($raw, $schema), 'The raw record with nulls should be refused, or this test proves nothing.');
		$this->assertTrue($this->validates($this->states->storable($raw), $schema));
	}

	/**
	 * Publication-lifecycle-on-or REQ-PLC-002: a stored draft stays a draft whatever its dates say.
	 *
	 * @return void
	 */
	public function testAStoredDraftWithAPastPublicationDateIsADraft(): void {
		$this->assertSame('draft', $this->states->stateOf(['status' => 'draft', 'publicationDate' => '2026-09-23T09:00:00+00:00'], $this->now));
		// No stored state at all is a draft too, even with a past date (fail closed).
		$this->assertSame('draft', $this->states->stateOf(['publicationDate' => '2026-09-23T09:00:00+00:00'], $this->now));
	}

	/**
	 * Every stored state maps to exactly one visible state; only `published` reads the dates.
	 *
	 * @return void
	 */
	public function testEveryStoredStateMapsToOneVisibleState(): void {
		$past = '2026-09-01T09:00:00+00:00';
		$future = '2026-10-10T09:00:00+00:00';
		$cases = [
			'draft' => [['status' => 'draft', 'publicationDate' => $past], 'draft'],
			'in review' => [['status' => 'in_review', 'publicationDate' => $past], 'in_review'],
			'approved' => [['status' => 'approved', 'publicationDate' => $past], 'approved'],
			'published, past date' => [['status' => 'published', 'publicationDate' => $past], 'public'],
			'published, future date' => [['status' => 'published', 'publicationDate' => $future], 'scheduled'],
			'published, withdrawn' => [['status' => 'published', 'publicationDate' => $past, 'depublicationDate' => $past], 'withdrawn'],
			'published, no date' => [['status' => 'published'], 'draft'],
			'archived' => [['status' => 'archived', 'publicationDate' => $past], 'archived'],
			'empty' => [['status' => '', 'publicationDate' => $past], 'draft'],
			'unknown' => [['status' => 'concept', 'publicationDate' => $past], 'draft'],
		];

		foreach ($cases as $name => [$publication, $expected]) {
			$this->assertSame($expected, $this->states->stateOf($publication, $this->now), $name);
		}
	}

	/** REQ-PPW-003: the demo data carries one withdrawn example publication and its depublication, so Publish again shows. */
	public function testTheDemoDataCarriesAWithdrawnPublicationAndItsDepublication(): void {
		$register = json_decode((string)file_get_contents(__DIR__ . '/../../../../lib/Settings/opencatalogi_mock_register.json'), true);
		$objects = $register['components']['objects'];
		$withdrawn = array_values(array_filter($objects, static fn (array $o): bool => ($o['@self']['slug'] ?? '') === 'example-conduction-quarterly-report'))[0];
		$depublication = array_values(array_filter($objects, static fn (array $o): bool => ($o['@self']['slug'] ?? '') === 'example-conduction-quarterly-report-withdrawn'))[0];

		unset($withdrawn['@self'], $depublication['@self']);
		$this->assertSame('withdrawn', $this->states->stateOf($withdrawn, $this->now));
		// Only the dates this change sets.
		$dates = array_intersect_key($withdrawn, ['title' => true, 'publicationDate' => true, 'depublicationDate' => true]);
		$this->assertTrue($this->validates($dates, $this->schema('publication_register.json', 'publication')));
		$this->assertSame('example-conduction-quarterly-report', $depublication['publication']);
		$this->assertTrue($this->validates($depublication, $this->schema('register.d/publication-inspection-and-the-national-indexes.json', 'depublication')));
	}

	/**
	 * The bundled register imported on install carries no example
	 * publication, document or depublication: example rows are demo data,
	 * installed only on request (ADR-111), or they show up in a real
	 * organisation's public search.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-example-publications-are-demo-data-installed-only-on-request-req-epd-001
	 */
	public function testTheInstalledRegisterCarriesNoExamplePublications(): void {
		$register = json_decode((string)file_get_contents(__DIR__ . '/../../../../lib/Settings/publication_register.json'), true);
		$examples = array_filter(
			$register['components']['objects'],
			static fn (array $o): bool => in_array($o['@self']['schema'] ?? '', ['publication', 'document', 'depublication'], true)
		);

		$this->assertSame([], array_values($examples));
	}
}
