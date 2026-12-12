<?php

/**
 * Unit tests for DcatMappingService.
 *
 * Pure mapping-layer tests: dataset←publication, distribution←attachment,
 * catalog/publisher metadata, mapping-annotation resolution, opt-out, and the
 * mandatory-property completion chain. No Nextcloud bootstrap required.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2025 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\DcatDatasetSource;
use OCA\OpenCatalogi\Service\DcatMappingProfile;
use OCA\OpenCatalogi\Service\DcatDistributionMapper;
use OCA\OpenCatalogi\Service\DcatMappingService;
use OCA\OpenCatalogi\Service\DcatVocabularyService;
use OCA\OpenCatalogi\Service\FileFacts;
use OCP\Files\File;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for DcatMappingService.
 */
class DcatMappingServiceTest extends TestCase {

	private DcatMappingService $service;

	protected function setUp(): void {
		$this->service = new DcatMappingService(new \OCA\OpenCatalogi\Service\DcatVocabularyService());
	}

	/**
	 * Map one publication through the service with a source and profile built from the parts.
	 */
	private function mapDataset(
		array $publication,
		array $mapping,
		array $files,
		string $datasetIri,
		array $defaults,
		?array $hvd = null,
		?string $catalogHvdDefault = null,
		array &$violations = [],
	): array {
		$source = new DcatDatasetSource(publication: $publication, datasetIri: $datasetIri, files: $files);
		$dataset = $this->service->mapDataset(
			source: $source,
			profile: new DcatMappingProfile(mapping: $mapping, defaults: $defaults, hvd: $hvd, catalogHvdDefault: $catalogHvdDefault)
		);
		array_push($violations, ...$source->violations);

		return $dataset;
	}

	public function testResolveMappingFallsBackToDefaultWhenUnannotated(): void {
		$mapping = $this->service->resolveMapping(['title' => 'x']);
		$this->assertSame(DcatMappingService::DEFAULT_MAPPING, $mapping);
	}

	public function testResolveMappingUsesAnnotation(): void {
		$schema = ['x-dcat' => ['mapping' => ['dct:title' => 'naam', 'dcat:keyword' => 'tags[]']]];
		$mapping = $this->service->resolveMapping($schema);
		$this->assertSame(['dct:title' => 'naam', 'dcat:keyword' => 'tags[]'], $mapping);
	}

	public function testResolveMappingReturnsNullWhenOptedOut(): void {
		$this->assertNull($this->service->resolveMapping(['x-dcat' => false]));
		$this->assertSame(DcatMappingService::DEFAULT_MAPPING, $this->service->resolveMapping(['title' => 'x']));
	}

	public function testMapDatasetAppliesAnnotatedMapping(): void {
		$publication = [
			'id' => 'uuid-1',
			'naam' => 'Annual report 2025',
			'tags' => ['finance', 'budget'],
			'@self' => ['uuid' => 'uuid-1', 'updated' => '2025-01-02T10:00:00+00:00'],
		];
		$mapping = ['dct:title' => 'naam', 'dcat:keyword' => 'tags[]'];

		$dataset = $this->mapDataset(
			publication: $publication,
			mapping: $mapping,
			files: [],
			datasetIri: 'https://host/api/cat/uuid-1',
			defaults: []
		);

		$this->assertSame('dcat:Dataset', $dataset['@type']);
		$this->assertSame('https://host/api/cat/uuid-1', $dataset['@id']);
		$this->assertSame('Annual report 2025', $dataset['dct:title']);
		$this->assertSame(['finance', 'budget'], $dataset['dcat:keyword']);
		$this->assertSame(['@id' => 'https://host/api/cat/uuid-1'], $dataset['dcat:landingPage']);
		$this->assertArrayHasKey('dct:modified', $dataset);
	}

	public function testMapDatasetDefaultMappingProducesMandatoryFields(): void {
		$publication = [
			'id' => 'uuid-2',
			'title' => 'Open dataset',
			'description' => 'A description',
			'@self' => ['uuid' => 'uuid-2', 'updated' => '2025-03-03T00:00:00+00:00'],
		];

		$dataset = $this->mapDataset(
			publication: $publication,
			mapping: DcatMappingService::DEFAULT_MAPPING,
			files: [],
			datasetIri: 'https://host/api/cat/uuid-2',
			defaults: []
		);

		$this->assertSame('Open dataset', $dataset['dct:title']);
		$this->assertSame('A description', $dataset['dct:description']);
		$this->assertArrayHasKey('dct:modified', $dataset);
		$this->assertArrayHasKey('dcat:landingPage', $dataset);
	}

	/**
	 * The UUID is the dataset's dct:identifier, and an edit of the title and
	 * slug leaves the identifier and the landing page as they were.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-verify-scenarios/specs/publications/spec.md#requirement-a-publication-keeps-one-identifier-for-life-req-cvs-006
	 */
	public function testTheIdentifierIsTheUuidAndSurvivesAnEdit(): void {
		$uuid = '4f2c9a1e-7b3d-4e8a-9c51-2d6f0b8e3a17';
		$iri = 'https://host/apps/opencatalogi/api/woo-requests/' . $uuid;
		$before = ['id' => $uuid, 'title' => 'Besluit op Woo-verzoek', '@self' => ['uuid' => $uuid, 'slug' => 'besluit-op-woo-verzoek']];
		$after = ['id' => $uuid, 'title' => 'Besluit op Woo-verzoek 2026-14', '@self' => ['uuid' => $uuid, 'slug' => 'besluit-2026-14']];

		$first = $this->mapDataset(publication: $before, mapping: DcatMappingService::DEFAULT_MAPPING, files: [], datasetIri: $iri, defaults: []);
		$second = $this->mapDataset(publication: $after, mapping: DcatMappingService::DEFAULT_MAPPING, files: [], datasetIri: $iri, defaults: []);

		$this->assertSame($uuid, $first['dct:identifier']);
		$this->assertSame($uuid, $second['dct:identifier']);
		$this->assertSame(['@id' => $iri], $second['dcat:landingPage']);
		$this->assertSame('Besluit op Woo-verzoek 2026-14', $second['dct:title']);
	}

	public function testThemeEmittedAsTooiUriWhenPresent(): void {
		$publication = [
			'id' => 'uuid-3',
			'category' => 'Finance',
			'tooiThemaUri' => 'https://identifier.overheid.nl/tooi/def/thes/c_123',
			'@self' => ['uuid' => 'uuid-3'],
		];

		$dataset = $this->mapDataset(
			publication: $publication,
			mapping: ['dcat:theme' => 'category'],
			files: [],
			datasetIri: 'https://host/api/cat/uuid-3',
			defaults: []
		);

		$this->assertSame(['@id' => 'https://identifier.overheid.nl/tooi/def/thes/c_123'], $dataset['dcat:theme']);
	}

	public function testUnmappedThemeIsOmittedAndReported(): void {
		$publication = [
			'id' => 'uuid-t',
			'category' => 'some free text theme',
			'@self' => ['uuid' => 'uuid-t'],
		];

		$violations = [];
		$dataset = $this->mapDataset(
			publication: $publication,
			mapping: ['dcat:theme' => 'category'],
			files: [],
			datasetIri: 'https://host/api/cat/uuid-t',
			defaults: [],
			hvd: null,
			catalogHvdDefault: null,
			violations: $violations
		);

		// No literal dcat:theme leaked.
		$this->assertArrayNotHasKey('dcat:theme', $dataset);
		$this->assertCount(1, $violations);
		$this->assertSame('dcat:theme', $violations[0]['axis']);

	}//end testUnmappedThemeIsOmittedAndReported()

	public function testMappedThemeBecomesAuthorityUri(): void {
		$publication = [
			'id' => 'uuid-tt',
			'category' => 'transport',
			'@self' => ['uuid' => 'uuid-tt'],
		];

		$dataset = $this->mapDataset(
			publication: $publication,
			mapping: ['dcat:theme' => 'category'],
			files: [],
			datasetIri: 'https://host/api/cat/uuid-tt',
			defaults: []
		);

		$this->assertSame(
			['@id' => 'http://publications.europa.eu/resource/authority/data-theme/TRAN'],
			$dataset['dcat:theme']
		);

	}//end testMappedThemeBecomesAuthorityUri()

	public function testHvdTriplesEmittedWhenCategoryResolves(): void {
		$publication = [
			'id' => 'uuid-h',
			'hvdCategory' => 'Mobility',
			'@self' => ['uuid' => 'uuid-h'],
		];

		$dataset = $this->mapDataset(
			publication: $publication,
			mapping: DcatMappingService::DEFAULT_MAPPING,
			files: [],
			datasetIri: 'https://host/api/cat/uuid-h',
			defaults: [],
			hvd: ['categoryProperty' => 'hvdCategory']
		);

		$this->assertSame(['@id' => 'http://data.europa.eu/bna/c_b79e35eb'], $dataset['dcatap:hvdCategory']);
		$this->assertSame(
			['@id' => 'http://data.europa.eu/eli/reg_impl/2023/138/oj'],
			$dataset['dcatap:applicableLegislation']
		);

	}//end testHvdTriplesEmittedWhenCategoryResolves()

	public function testNoHvdTriplesWhenNoCategory(): void {
		$publication = [
			'id' => 'uuid-nh',
			'@self' => ['uuid' => 'uuid-nh'],
		];

		$dataset = $this->mapDataset(
			publication: $publication,
			mapping: DcatMappingService::DEFAULT_MAPPING,
			files: [],
			datasetIri: 'https://host/api/cat/uuid-nh',
			defaults: []
		);

		$this->assertArrayNotHasKey('dcatap:hvdCategory', $dataset);
		$this->assertArrayNotHasKey('dcatap:applicableLegislation', $dataset);

	}//end testNoHvdTriplesWhenNoCategory()

	/**
	 * REQ-ATT-103: a file whose window has ended is left out; one ending later, or never, stays.
	 *
	 * @return void
	 */
	public function testAWithdrawnFileIsNotADistribution(): void {
		$files = [
			['downloadUrl' => 'https://host/d/1/download', 'extension' => 'pdf', 'title' => 'besluit.pdf', 'published' => '2026-01-01T00:00:00+00:00', 'depublished' => null],
			['downloadUrl' => 'https://host/d/2/download', 'extension' => 'pdf', 'title' => 'bijlage.pdf', 'published' => '2026-01-01T00:00:00+00:00', 'depublished' => '2026-02-01T09:00:00+00:00'],
			['downloadUrl' => 'https://host/d/3/download', 'extension' => 'pdf', 'title' => 'later.pdf', 'depublished' => '2999-01-01T00:00:00+00:00'],
			['downloadUrl' => 'https://host/d/4/download', 'extension' => 'pdf', 'title' => 'odd.pdf', 'depublished' => 'not a date'],
		];

		$dataset = $this->mapDataset(
			publication: ['id' => 'u', '@self' => ['uuid' => 'u']],
			mapping: DcatMappingService::DEFAULT_MAPPING,
			files: $files,
			datasetIri: 'https://host/api/cat/u',
			defaults: []
		);

		$urls = array_map(static fn (array $node): string => $node['dcat:downloadURL']['@id'], $dataset['dcat:distribution']);
		$this->assertSame(['https://host/d/1/download', 'https://host/d/3/download', 'https://host/d/4/download'], $urls);
		$this->assertTrue(DcatMappingService::windowEnded(['depublished' => '2026-02-01T09:00:00+00:00']));
		$this->assertFalse(DcatMappingService::windowEnded(['depublished' => '']));
	}//end testAWithdrawnFileIsNotADistribution()

	public function testDistributionsMappedFromAttachments(): void {
		$files = [
			['downloadUrl' => 'https://host/d/1/download', 'accessUrl' => 'https://host/d/1', 'extension' => 'pdf', 'title' => 'doc.pdf', 'size' => 1234],
			['downloadUrl' => 'https://host/d/2/download', 'extension' => 'csv', 'title' => 'data.csv'],
		];

		$dataset = $this->mapDataset(
			publication: ['id' => 'u', '@self' => ['uuid' => 'u']],
			mapping: DcatMappingService::DEFAULT_MAPPING,
			files: $files,
			datasetIri: 'https://host/api/cat/u',
			defaults: ['license' => 'http://creativecommons.org/licenses/by/4.0/']
		);

		$this->assertCount(2, $dataset['dcat:distribution']);
		$pdf = $dataset['dcat:distribution'][0];
		$csv = $dataset['dcat:distribution'][1];
		$this->assertSame('dcat:Distribution', $pdf['@type']);
		$this->assertSame(['@id' => 'https://host/d/1/download'], $pdf['dcat:downloadURL']);
		$this->assertSame('application/pdf', $pdf['dcat:mediaType']);
		$this->assertSame('text/csv', $csv['dcat:mediaType']);
		$this->assertSame(1234, $pdf['dcat:byteSize']);
		$this->assertSame(expected: ['@id' => 'http://publications.europa.eu/resource/authority/licence/CC_BY_4_0'], actual: $pdf['dct:license']);
	}

	/**
	 * A licence code on the publication, and as the catalogue default for its
	 * distributions, is emitted as its authority IRI (REQ-DCC-001).

	 *
	 * @return void
	 */
	public function testALicenceCodeIsEmittedAsItsAuthorityIri(): void {
		$cc0 = ['@id' => 'http://publications.europa.eu/resource/authority/licence/CC0'];
		$files = [['downloadUrl' => 'https://host/d/1/download', 'extension' => 'pdf', 'title' => 'doc.pdf']];

		$dataset = $this->mapDataset(
			publication: ['id' => 'u', '@self' => ['uuid' => 'u'], 'title' => 'T', 'license' => 'CC0'],
			mapping: DcatMappingService::DEFAULT_MAPPING,
			files: $files,
			datasetIri: 'https://host/api/cat/u',
			defaults: []
		);
		$this->assertSame(expected: $cc0, actual: $dataset['dct:license']);
		$this->assertSame(expected: $cc0, actual: $dataset['dcat:distribution'][0]['dct:license']);

		$fromCatalogue = $this->mapDataset(
			publication: ['id' => 'u', '@self' => ['uuid' => 'u'], 'title' => 'T'],
			mapping: DcatMappingService::DEFAULT_MAPPING,
			files: $files,
			datasetIri: 'https://host/api/cat/u',
			defaults: ['license' => 'CC0']
		);
		$this->assertArrayNotHasKey(key: 'dct:license', array: $fromCatalogue);
		$this->assertSame(expected: $cc0, actual: $fromCatalogue['dcat:distribution'][0]['dct:license']);
		$this->assertSame(expected: $cc0, actual: $this->service->licenceNode(value: 'CC0'));
	}

	/**
	 * A free-text licence is left out of the dataset and its distributions, and
	 * reported once on the source (REQ-DCC-001).

	 *
	 * @return void
	 */
	public function testAnUnresolvedLicenceIsOmittedAndReported(): void {
		$source = new DcatDatasetSource(
			publication: ['id' => 'u', '@self' => ['uuid' => 'u'], 'title' => 'T', 'license' => 'vrij te gebruiken'],
			datasetIri: 'https://host/api/cat/u',
			files: [['downloadUrl' => 'https://host/d/1/download', 'extension' => 'pdf', 'title' => 'doc.pdf']]
		);
		$dataset = $this->service->mapDataset(
			source: $source,
			profile: new DcatMappingProfile(mapping: DcatMappingService::DEFAULT_MAPPING, defaults: ['license' => 'CC0'])
		);

		$this->assertArrayNotHasKey(key: 'dct:license', array: $dataset);
		$this->assertArrayNotHasKey(key: 'dct:license', array: $dataset['dcat:distribution'][0]);
		$this->assertSame(
			expected: [[
				'iri' => 'https://host/api/cat/u',
				'axis' => 'dct:license',
				'value' => 'vrij te gebruiken',
				'reason' => 'licence is not on the EU licences authority list',
			]],
			actual: $source->violations
		);

		$fromDefault = new DcatDatasetSource(
			publication: ['id' => 'v', '@self' => ['uuid' => 'v'], 'title' => 'T'],
			datasetIri: 'https://host/api/cat/v',
			files: [['downloadUrl' => 'https://host/d/2/download', 'extension' => 'pdf', 'title' => 'doc.pdf']]
		);
		$this->service->mapDataset(
			source: $fromDefault,
			profile: new DcatMappingProfile(mapping: DcatMappingService::DEFAULT_MAPPING, defaults: ['license' => ['not' => 'text']])
		);
		$this->assertSame(expected: 'dct:license', actual: $fromDefault->violations[0]['axis']);
		$this->assertSame(expected: '', actual: $fromDefault->violations[0]['value']);
		$this->assertNull(actual: $this->service->licenceNode(value: ['CC0']));
	}

	public function testATableDistributionConformsToItsDictionary(): void {
		$file = ['downloadUrl' => 'https://host/d/7/download', 'extension' => 'csv', 'dataDictionaryUrl' => 'https://host/api/speeltuinen/p1/tables/t1/dictionary'];

		$distribution = $this->service->mapDistribution($file, null);

		$this->assertSame(['@id' => 'https://host/api/speeltuinen/p1/tables/t1/dictionary'], $distribution['dct:conformsTo']);
	}

	public function testAPlainDistributionHasNoConformsTo(): void {
		$this->assertArrayNotHasKey('dct:conformsTo', $this->service->mapDistribution(['downloadUrl' => 'https://host/d/7/download', 'dataDictionaryUrl' => ''], null));
	}

	public function testDistributionSkippedWithoutDownloadUrl(): void {
		$this->assertNull($this->service->mapDistribution(['extension' => 'pdf'], null));
	}

	public function testDistributionIriIsStableAcrossCalls(): void {
		$file = ['downloadUrl' => 'https://host/d/9/download', 'extension' => 'pdf'];
		$a = $this->service->mapDistribution($file, null);
		$b = $this->service->mapDistribution($file, null);
		$this->assertSame($a['@id'], $b['@id']);
		$this->assertSame('https://host/d/9/download', $a['@id']);
	}

	public function testDatasetIriStableAcrossMappingRuns(): void {
		$publication = ['id' => 'u', '@self' => ['uuid' => 'u', 'updated' => '2025-01-01T00:00:00+00:00']];
		$a = $this->mapDataset($publication, DcatMappingService::DEFAULT_MAPPING, [], 'https://host/api/cat/u', []);
		$b = $this->mapDataset($publication, DcatMappingService::DEFAULT_MAPPING, [], 'https://host/api/cat/u', []);
		$this->assertSame($a['@id'], $b['@id']);
		$this->assertSame($a, $b, 'Identical input must produce byte-identical dataset (harvester dedup).');
	}

	public function testPublisherFallbackChainUsesCatalogOrganisation(): void {
		$publication = ['id' => 'u', '@self' => ['uuid' => 'u']];
		$defaults = ['organisation' => ['title' => 'Gemeente Tilburg', 'oin' => '00000001002564440000']];

		$dataset = $this->mapDataset($publication, DcatMappingService::DEFAULT_MAPPING, [], 'https://host/api/cat/u', $defaults);

		$this->assertSame('foaf:Agent', $dataset['dct:publisher']['@type']);
		$this->assertSame('Gemeente Tilburg', $dataset['dct:publisher']['foaf:name']);
		$this->assertSame('00000001002564440000', $dataset['dct:publisher']['@id']);
	}

	public function testPublisherFromObjectWinsOverFallback(): void {
		$publication = ['id' => 'u', 'publisher' => 'Gemeente Amsterdam', '@self' => ['uuid' => 'u']];
		$defaults = ['organisation' => ['title' => 'Fallback Org']];

		$dataset = $this->mapDataset($publication, DcatMappingService::DEFAULT_MAPPING, [], 'https://host/api/cat/u', $defaults);

		$this->assertSame('Gemeente Amsterdam', $dataset['dct:publisher']['foaf:name']);
	}

	public function testBuildPublisherReturnsNullWhenNothingResolves(): void {
		$this->assertNull($this->service->buildPublisher(null, []));
	}

	public function testContextDeclaresDcatApNlProfile(): void {
		$context = $this->service->context();
		$this->assertSame('http://www.w3.org/ns/dcat#', $context['dcat']);
		$this->assertArrayHasKey('profile', $context);
	}
	public function testThePlainSummaryIsEmittedAsAbstractWithItsLanguage(): void {
		$publication = [
			'id' => 'uuid-p',
			'title' => 'Besluit op bezwaar parkeervergunning',
			'plainSummary' => 'U kreeg geen parkeervergunning. De gemeente blijft bij het besluit.',
			'plainSummaryLevel' => 'B1',
			'language' => 'nl',
			'@self' => ['uuid' => 'uuid-p', 'updated' => '2026-11-14T10:00:00+00:00'],
		];

		$dataset = $this->mapDataset($publication, DcatMappingService::DEFAULT_MAPPING, [], 'https://host/api/cat/uuid-p', []);

		$this->assertSame(
			['@value' => 'U kreeg geen parkeervergunning. De gemeente blijft bij het besluit.', '@language' => 'nl'],
			$dataset['dct:abstract'] ?? null
		);
	}

	public function testTheAbstractTakesThePublicationsLanguageAndDefaultsToDutch(): void {
		$english = $this->mapDataset(['id' => 'e', 'plainSummary' => 'You got no permit.', 'language' => 'EN'], DcatMappingService::DEFAULT_MAPPING, [], 'https://host/e', []);
		$this->assertSame('en', $english['dct:abstract']['@language']);

		$unset = $this->mapDataset(['id' => 'u', 'plainSummary' => 'Kort.'], DcatMappingService::DEFAULT_MAPPING, [], 'https://host/u', []);
		$this->assertSame('nl', $unset['dct:abstract']['@language']);

		$garbage = $this->mapDataset(['id' => 'g', 'plainSummary' => 'Kort.', 'language' => 'not a tag'], DcatMappingService::DEFAULT_MAPPING, [], 'https://host/g', []);
		$this->assertSame('nl', $garbage['dct:abstract']['@language']);
	}

	public function testNoAbstractWithoutAPlainSummary(): void {
		$dataset = $this->mapDataset(['id' => 'x', 'title' => 'T', 'plainSummary' => '  '], DcatMappingService::DEFAULT_MAPPING, [], 'https://host/x', []);
		$this->assertArrayNotHasKey('dct:abstract', $dataset);
	}

	/**
	 * A title and description read with all their translations become one
	 * language-tagged literal per language, Dutch first; an empty translation
	 * is left out and a plain value stays plain (publication-translations REQ-PTR-002).
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function testEachLanguageIsATaggedLiteral(): void {
		$dataset = $this->mapDataset(
			publication: [
				'id' => 'uuid-3',
				'title' => ['en' => 'Annual report', 'nl' => 'Jaarverslag'],
				'description' => ['nl' => 'Het verslag', 'en' => ''],
				'@self' => ['uuid' => 'uuid-3'],
			],
			mapping: DcatMappingService::DEFAULT_MAPPING,
			files: [],
			datasetIri: 'https://host/api/cat/uuid-3',
			defaults: []
		);

		$this->assertSame(
			[['@value' => 'Jaarverslag', '@language' => 'nl'], ['@value' => 'Annual report', '@language' => 'en']],
			$dataset['dct:title']
		);
		$this->assertSame([['@value' => 'Het verslag', '@language' => 'nl']], $dataset['dct:description']);

		$plain = $this->mapDataset(
			publication: ['id' => 'uuid-4', 'title' => 'Jaarverslag', 'description' => ['nl' => '', 'en' => '']],
			mapping: DcatMappingService::DEFAULT_MAPPING,
			files: [],
			datasetIri: 'https://host/api/cat/uuid-4',
			defaults: []
		);
		$this->assertSame('Jaarverslag', $plain['dct:title']);
		$this->assertArrayNotHasKey('dct:description', $plain);
	}

	/**
	 * An array that is not keyed by language is not turned into literals.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function testAnArrayNotKeyedByLanguageStaysAsItIs(): void {
		$dataset = $this->mapDataset(
			publication: ['id' => 'uuid-5', 'title' => ['Title' => 'x', 'nl' => 'y']],
			mapping: DcatMappingService::DEFAULT_MAPPING,
			files: [],
			datasetIri: 'https://host/api/cat/uuid-5',
			defaults: []
		);

		$this->assertSame(['Title' => 'x', 'nl' => 'y'], $dataset['dct:title']);
	}

	/**
	 * REQ-PFF-001: the distribution's media type is the stored bytes' type, not
	 * the listed name or type, and bytes that cannot be read give no media type
	 * rather than one from the extension.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-a-files-type-comes-from-its-bytes-req-pff-001
	 */
	public function testTheMediaTypeComesFromTheBytes(): void {
		$pdf = $this->createMock(File::class);
		$pdf->method('fopen')->willReturnCallback(static function () {
			$handle = fopen('php://memory', 'r+');
			fwrite($handle, "%PDF-1.7\n");
			rewind($handle);
			return $handle;
		});
		$unreadable = $this->createMock(File::class);
		$unreadable->method('fopen')->willThrowException(new \RuntimeException('storage gone'));
		$root = $this->createMock(IRootFolder::class);
		$root->method('getFirstNodeById')->willReturnMap([[11, $pdf], [12, $unreadable]]);
		$detector = $this->createMock(IMimeTypeDetector::class);
		$detector->method('detectString')->willReturnCallback(static fn (string $bytes): string => str_starts_with($bytes, '%PDF') ? 'application/pdf' : 'text/plain');
		$service = new DcatMappingService(new DcatVocabularyService(), new DcatDistributionMapper(new FileFacts($detector, $root)));

		$named = $service->mapDistribution(['id' => 11, 'downloadUrl' => 'https://host/d/11', 'extension' => 'docx', 'mimetype' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], null);
		$this->assertSame('application/pdf', $named['dcat:mediaType']);
		$this->assertSame(['@id' => 'http://publications.europa.eu/resource/authority/file-type/PDF'], $named['dct:format']);

		$broken = $service->mapDistribution(['id' => 12, 'downloadUrl' => 'https://host/d/12', 'extension' => 'pdf', 'mimetype' => 'application/pdf'], null);
		$this->assertArrayNotHasKey('dcat:mediaType', $broken);
		$this->assertArrayNotHasKey('dct:format', $broken);
		$this->assertSame('https://host/d/12', $broken['@id']);
	}
	/**
	 * A harvested publication names its source dataset as `dct:source`.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.3
	 */
	public function testAHarvestedPublicationWritesItsSourceAsDctSource(): void {
		$publication = [
			'id' => 'uuid-9',
			'title' => 'Afvalinzameling',
			'source' => 'https://data.example.nl/dataset/afvalinzameling',
			'derivedFrom' => '5d1f0c2e-0000-4000-8000-000000000009',
			'@self' => ['uuid' => 'uuid-9', 'updated' => '2026-11-20T00:00:00+00:00'],
		];

		$dataset = $this->mapDataset(
			publication: $publication,
			mapping: DcatMappingService::DEFAULT_MAPPING,
			files: [],
			datasetIri: 'https://host/api/cat/uuid-9',
			defaults: []
		);

		$this->assertSame(expected: ['@id' => 'https://data.example.nl/dataset/afvalinzameling'], actual: $dataset['dct:source']);

	}//end testAHarvestedPublicationWritesItsSourceAsDctSource()

	/**
	 * A source that is not an address is left out rather than written as a literal.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.3
	 */
	public function testASourceThatIsNotAnAddressIsLeftOut(): void {
		$publication = ['id' => 'uuid-10', 'title' => 'Local', 'source' => 'not an address'];

		$dataset = $this->mapDataset(
			publication: $publication,
			mapping: DcatMappingService::DEFAULT_MAPPING,
			files: [],
			datasetIri: 'https://host/api/cat/uuid-10',
			defaults: []
		);

		$this->assertArrayNotHasKey(key: 'dct:source', array: $dataset);

	}//end testASourceThatIsNotAnAddressIsLeftOut()
}//end class
