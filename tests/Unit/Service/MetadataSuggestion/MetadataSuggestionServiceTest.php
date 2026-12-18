<?php

/**
 * The rules floor of the Woo metadata suggestions (woo-metadata-suggestions
 * REQ-WMS-001): one case per field, one for an unresolvable value, and one for a
 * field already set. The TOOI value lists are the real service; only the
 * category registry, which reads OpenRegister, is a double.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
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
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-missing-woo-metadata-is-proposed-from-data-the-instance-holds-req-wms-001
 */

declare(strict_types=1);

namespace Unit\Service\MetadataSuggestion;

use OCA\OpenCatalogi\Contract\InformationCategoryRegistryInterface;
use OCA\OpenCatalogi\Service\TooiVocabularyService;
use OCA\OpenCatalogi\Service\MetadataSuggestion\MetadataSuggestionService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for MetadataSuggestionService::suggestFromRules().
 */
#[CoversClass(MetadataSuggestionService::class)]
#[UsesClass(TooiVocabularyService::class)]
class MetadataSuggestionServiceTest extends TestCase {

	private const ORG_TOOI = 'https://identifier.overheid.nl/tooi/id/gemeente/gm0363';

	/**
	 * The service over the real value lists and a registry of the given categories.
	 *
	 * @param array<string, array<string, mixed>> $categories Code to record, each with `schemas`.
	 *
	 * @return MetadataSuggestionService
	 */
	private function service(array $categories=[], ?\OCA\OpenCatalogi\Service\TooiVocabularyService $vocabulary=null): MetadataSuggestionService {
		$tooi = \Unit\Support\RecordedTooiRegister::service();
		$records = [];
		foreach ($tooi->informatiecategorieList() as $code => $member) {
			$records[$code] = [
				'code' => $code,
				'label' => $member['label'],
				'tooiUri' => $member['uri'],
				'schemas' => [],
			];
		}

		foreach ($categories as $code => $record) {
			$records[$code] = array_merge(($records[$code] ?? ['code' => $code, 'label' => $code, 'tooiUri' => '']), $record);
		}

		$registry = $this->createMock(InformationCategoryRegistryInterface::class);
		$registry->method('all')->willReturn($records);
		$registry->method('schemasFor')->willReturnCallback(
			static fn (string $code): array => (array)($records[$code]['schemas'] ?? [])
		);

		return new MetadataSuggestionService(tooiVocabulary: ($vocabulary ?? $tooi), categories: $registry);
	}

	/**
	 * REQ-WVC-001: without a readable vocabulary register nothing from the value lists is proposed or offered.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 */
	public function testAnUnreadableRegisterProposesNoValueListValue(): void {
		$code = (string)array_key_first((\Unit\Support\RecordedTooiRegister::service())->informatiecategorieList());
		$service = $this->service(
			categories: [$code => ['schemas' => ['besluit']]],
			vocabulary: \Unit\Support\RecordedTooiRegister::unreadableService()
		);

		$this->assertSame(
			expected: [],
			actual: $service->suggestFromRules(
				publication: ['title' => 'Besluit'],
				context: ['schemaSlug' => 'besluit', 'origin' => 'synchronisation']
			)
		);
		$this->assertSame(expected: ['wooCategory', 'summary'], actual: array_column($service->hermiqFields(publication: []), 'key'));
		$this->assertSame(
			expected: [],
			actual: $service->fromHermiq(publication: ['wooCategory' => $code], values: ['soortHandeling' => 'Vaststelling'])
		);
	}

	/**
	 * A record synchronised into a schema only one category publishes gets that
	 * category, labelled and with the schema named in the reason.
	 *
	 * @return void
	 */
	public function testTheOnlyCategoryOfTheSchemaIsProposed(): void {
		$code = array_key_first((\Unit\Support\RecordedTooiRegister::service())->informatiecategorieList());
		$proposals = $this->service([$code => ['schemas' => ['besluit']]])->suggestFromRules(
			publication: ['title' => 'Besluit'],
			context: ['schemaSlug' => 'besluit']
		);

		$this->assertCount(expectedCount: 1, haystack: $proposals);
		$this->assertSame(expected: 'wooCategory', actual: $proposals[0]['field']);
		$this->assertSame(expected: $code, actual: $proposals[0]['value']);
		$this->assertSame(expected: 'rules', actual: $proposals[0]['source']);
		$this->assertStringContainsString(needle: '"besluit"', haystack: $proposals[0]['reason']);
		$this->assertNotSame(expected: '', actual: $proposals[0]['valueLabel']);
	}

	/**
	 * Two categories publishing the schema, or none, propose nothing.
	 *
	 * @return void
	 */
	public function testAnAmbiguousOrUnknownSchemaProposesNoCategory(): void {
		$codes = array_slice(array_keys((\Unit\Support\RecordedTooiRegister::service())->informatiecategorieList()), 0, 2);
		$service = $this->service([$codes[0] => ['schemas' => ['besluit']], $codes[1] => ['schemas' => ['besluit']]]);

		$this->assertSame(expected: [], actual: $service->suggestFromRules(publication: [], context: ['schemaSlug' => 'besluit']));
		$this->assertSame(expected: [], actual: $service->suggestFromRules(publication: [], context: ['schemaSlug' => 'other']));
		$this->assertSame(expected: [], actual: $service->suggestFromRules(publication: [], context: []));
	}

	/**
	 * A local category whose TOOI uri does not resolve is not proposed.
	 *
	 * @return void
	 */
	public function testAnUnresolvableValueIsNotProposed(): void {
		$service = $this->service(['lokaal-x' => ['label' => 'Local', 'tooiUri' => 'https://example.org/not-a-tooi-member', 'schemas' => ['besluit']]]);

		$this->assertSame(expected: [], actual: $service->suggestFromRules(publication: [], context: ['schemaSlug' => 'besluit']));

		$this->assertSame(
			expected: [],
			actual: $service->suggestFromRules(
				publication: [],
				context: ['catalogOrganization' => ['id' => 'org-1', 'name' => 'Org', 'tooiIdentifier' => 'not-a-tooi-id']]
			)
		);
	}

	/**
	 * The catalogue's organisation is proposed when it carries a TOOI identifier.
	 *
	 * @return void
	 */
	public function testTheCataloguesOrganisationIsProposed(): void {
		$proposals = $this->service()->suggestFromRules(
			publication: ['organization' => ''],
			context: ['catalogOrganization' => ['id' => 'org-1', 'name' => 'Gemeente Amsterdam', 'tooiIdentifier' => self::ORG_TOOI]]
		);

		$this->assertSame(
			expected: [
				[
					'field' => 'organization',
					'value' => 'org-1',
					'valueLabel' => 'Gemeente Amsterdam',
					'source' => 'rules',
					'reason' => 'The catalogue is published by "Gemeente Amsterdam" (' . self::ORG_TOOI . ').',
				],
			],
			actual: $proposals
		);
	}

	/**
	 * How the record arrived decides the handling type.
	 *
	 * @return void
	 */
	public function testTheHandlingTypeFollowsHowTheRecordArrived(): void {
		$service = $this->service();

		$synchronised = $service->suggestFromRules(publication: [], context: ['origin' => 'synchronisation']);
		$this->assertSame(expected: 'soortHandeling', actual: $synchronised[0]['field']);
		$this->assertSame(expected: 'ontvangst', actual: $synchronised[0]['value']);

		$handedOver = $service->suggestFromRules(publication: [], context: ['origin' => 'case']);
		$this->assertSame(expected: 'vaststelling', actual: $handedOver[0]['value']);
		$this->assertStringContainsString(needle: 'case application', haystack: $handedOver[0]['reason']);

		$this->assertSame(expected: [], actual: $service->suggestFromRules(publication: [], context: ['origin' => 'manual']));
	}

	/**
	 * A field an editor already set gets no proposal.
	 *
	 * @return void
	 */
	public function testAFieldAlreadySetGetsNoProposal(): void {
		$code = array_key_first((\Unit\Support\RecordedTooiRegister::service())->informatiecategorieList());
		$proposals = $this->service([$code => ['schemas' => ['besluit']]])->suggestFromRules(
			publication: ['soortHandeling' => 'vaststelling', 'wooCategory' => $code, 'organization' => 'org-9'],
			context: [
				'schemaSlug' => 'besluit',
				'origin' => 'synchronisation',
				'catalogOrganization' => ['id' => 'org-1', 'name' => 'Org', 'tooiIdentifier' => self::ORG_TOOI],
			]
		);

		$this->assertSame(expected: [], actual: $proposals);
	}

	/**
	 * A field and value a suggestion already exists for is not proposed twice.
	 *
	 * @return void
	 */
	public function testAnExistingSuggestionIsNotRepeated(): void {
		$proposals = $this->service()->suggestFromRules(
			publication: [],
			context: [
				'origin' => 'synchronisation',
				'catalogOrganization' => ['id' => 'org-1', 'name' => 'Org', 'tooiIdentifier' => self::ORG_TOOI],
				'existing' => [['field' => 'soortHandeling', 'value' => 'ontvangst']],
			]
		);

		$this->assertSame(expected: ['organization'], actual: array_column($proposals, 'field'));
	}
	/**
	 * Hermiq is asked only about the value-list fields a publication lacks,
	 * each with its allowed values as options (REQ-WMS-002).
	 *
	 * @return void
	 */
	public function testHermiqIsAskedOnlyAboutMissingValueListFields(): void {
		$service = $this->service();
		$labels = array_column((\Unit\Support\RecordedTooiRegister::service())->informatiecategorieList(), 'label');

		$fields = $service->hermiqFields(publication: ['title' => 'Besluit', 'soortHandeling' => 'vaststelling', 'summary' => 'Een besluit.']);

		$this->assertCount(1, $fields);
		$this->assertSame('wooCategory', $fields[0]['key']);
		$this->assertSame('select', $fields[0]['type']);
		$this->assertSame($labels, $fields[0]['options']);

		$both = $service->hermiqFields(publication: ['summary' => 'Een besluit.']);
		$this->assertSame(['wooCategory', 'soortHandeling'], array_column($both, 'key'));
		$this->assertEqualsCanonicalizing(expected: ['ontvangst', 'vaststelling', 'ondertekening'], actual: $both[1]['options']);

		$this->assertSame([], $service->hermiqFields(publication: ['wooCategory' => 'infocat001', 'soortHandeling' => 'ontvangst', 'summary' => 'Een besluit.']));
	}

	/**
	 * Hermiq's values become hermiq proposals only when they resolve against the
	 * value lists, were asked for, and are not already suggested (REQ-WMS-002).
	 *
	 * @return void
	 */
	public function testHermiqValuesAreCheckedAgainstTheValueListsAndOnlyAdded(): void {
		$service = $this->service();
		$list = (\Unit\Support\RecordedTooiRegister::service())->informatiecategorieList();
		$code = (string)array_key_first($list);
		$label = $list[$code]['label'];

		$proposals = $service->fromHermiq(
			publication: ['title' => 'Besluit'],
			values: ['wooCategory' => $label, 'soortHandeling' => 'geen handeling', 'title' => 'Iets anders'],
			existing: []
		);

		$this->assertSame(
			[[
				'field' => 'wooCategory',
				'value' => $code,
				'valueLabel' => $label,
				'source' => MetadataSuggestionService::SOURCE_HERMIQ,
				'reason' => "Hermiq proposed this value from the text of the publication's documents.",
			]],
			$proposals
		);

		$handling = $service->fromHermiq(publication: ['wooCategory' => $code], values: ['soortHandeling' => 'Vaststelling']);
		$this->assertSame([['soortHandeling', 'vaststelling', 'hermiq']], array_map(
			static fn (array $p): array => [$p['field'], $p['value'], $p['source']],
			$handling
		));

		$this->assertSame(
			[],
			$service->fromHermiq(publication: [], values: ['wooCategory' => $label], existing: [['field' => 'wooCategory', 'value' => $code]])
		);
		$this->assertSame([], $service->fromHermiq(publication: ['wooCategory' => $code], values: ['wooCategory' => $label]));
		$this->assertSame([], $service->fromHermiq(publication: [], values: ['wooCategory' => 'Geen categorie']));
	}

	/**
	 * REQ-WMS-006: a publication without a summary asks Hermiq for one at level
	 * B1; Hermiq's summary becomes a hermiq proposal labelled as written with AI,
	 * is only returned (nothing reaches the publication until an editor accepts
	 * it), and an empty, too long or already suggested summary is dropped.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-a-citizen-summary-is-suggested-in-plain-language-labelled-as-ai-made-req-wms-006
	 *
	 * @return void
	 */
	public function testTheSummarySuggestionIsLabelledAndNotStoredUntilAccepted(): void {
		$service = $this->service();
		$publication = ['title' => 'Besluit speeltuin', 'wooCategory' => 'infocat001', 'soortHandeling' => 'vaststelling'];

		$fields = $service->hermiqFields(publication: $publication);
		$this->assertSame(['summary'], array_column($fields, 'key'));
		$this->assertSame('text', $fields[0]['type']);
		$this->assertSame([], $fields[0]['options']);
		$this->assertStringContainsString('B1', $fields[0]['label']);
		$this->assertStringContainsString((string)MetadataSuggestionService::SUMMARY_MAX_LENGTH, $fields[0]['label']);

		$before = $publication;
		$proposals = $service->fromHermiq(
			publication: $publication,
			values: ['summary' => "  Het college kiest een plek\nvoor de nieuwe speeltuin.  "]
		);

		$this->assertSame(
			[[
				'field' => 'summary',
				'value' => 'Het college kiest een plek voor de nieuwe speeltuin.',
				'valueLabel' => 'Het college kiest een plek voor de nieuwe speeltuin.',
				'source' => MetadataSuggestionService::SOURCE_HERMIQ,
				'reason' => MetadataSuggestionService::HERMIQ_SUMMARY_REASON,
			]],
			$proposals
		);
		$this->assertStringStartsWith('Written with AI', MetadataSuggestionService::HERMIQ_SUMMARY_REASON);
		$this->assertSame($before, $publication);

		$this->assertSame([], $service->fromHermiq(publication: $publication, values: ['summary' => '   ']));
		$this->assertSame([], $service->fromHermiq(publication: $publication, values: ['summary' => str_repeat('a', (MetadataSuggestionService::SUMMARY_MAX_LENGTH + 1))]));
		$this->assertSame([], $service->fromHermiq(publication: $publication + ['summary' => 'Al gezet.'], values: ['summary' => 'Iets anders.']));
		$this->assertSame(
			[],
			$service->fromHermiq(
				publication: $publication,
				values: ['summary' => 'Een besluit.'],
				existing: [['field' => 'summary', 'value' => 'Een besluit.']]
			)
		);
	}//end testTheSummarySuggestionIsLabelledAndNotStoredUntilAccepted()
}
