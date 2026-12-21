<?php

/**
 * Tests for the daily value-list refresh (REQ-WVC-002).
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
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\BackgroundJob;

use OCA\OpenCatalogi\BackgroundJob\TooiSchemeRefresh;
use OCA\OpenCatalogi\Contract\ValueListRefreshInterface;
use OCA\OpenCatalogi\Contract\VocabularyRegisterInterface;
use OCA\OpenCatalogi\Listener\CatalogAccessListener;
use OCA\OpenCatalogi\Listener\CatalogSchemaEventListener;
use OCA\OpenCatalogi\Listener\CompletenessListener;
use OCA\OpenCatalogi\Listener\DiwooCompletenessListener;
use OCA\OpenCatalogi\Listener\DocumentReferenceListener;
use OCA\OpenCatalogi\Listener\EmbargoGuardListener;
use OCA\OpenCatalogi\Listener\HandedOverRecordsListener;
use OCA\OpenCatalogi\Listener\HiddenCategoryCheck;
use OCA\OpenCatalogi\Listener\LicenceCheck;
use OCA\OpenCatalogi\Listener\PlainSummaryCheck;
use OCA\OpenCatalogi\Listener\PublicationAudienceCheck;
use OCA\OpenCatalogi\Listener\PublicationLinksListener;
use OCA\OpenCatalogi\Listener\PublicationRelationsListener;
use OCA\OpenCatalogi\Listener\PublicationVersionListener;
use OCA\OpenCatalogi\Listener\RuleCategoryListener;
use OCA\OpenCatalogi\Listener\SingleLawfulValueListener;
use OCA\OpenCatalogi\Listener\TermRollListener;
use OCA\OpenCatalogi\Listener\ThemeFeaturedCheckListener;
use OCA\OpenCatalogi\Listener\ThemeHotspotChange;
use OCA\OpenCatalogi\Listener\ThemeHotspotGuard;
use OCA\OpenCatalogi\Listener\ValueListChoiceListener;
use OCA\OpenCatalogi\Service\CatalogAccessService;
use OCA\OpenCatalogi\Service\CatalogiService;
use OCA\OpenCatalogi\Service\DcatLicenceRule;
use OCA\OpenCatalogi\Service\Disclosure\LocalCategoryAdmission;
use OCA\OpenCatalogi\Service\Disclosure\PublicationIndexFieldMapper;
use OCA\OpenCatalogi\Service\Disclosure\StoredCategorySchemaSlugs;
use OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry;
use OCA\OpenCatalogi\Service\DocumentReferenceUrlPolicy;
use OCA\OpenCatalogi\Service\FileFacts;
use OCA\OpenCatalogi\Service\Handover\HandoverState;
use OCA\OpenCatalogi\Service\InstanceSettings;
use OCA\OpenCatalogi\Service\MetadataSuggestion\SingleLawfulValue;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\Portal\PublicationLinker;
use OCA\OpenCatalogi\Service\Publication\CatalogSchemaSlugs;
use OCA\OpenCatalogi\Service\Publication\CompletenessService;
use OCA\OpenCatalogi\Service\Publication\EmbargoGuard;
use OCA\OpenCatalogi\Service\Publication\PlainSummaryProvenance;
use OCA\OpenCatalogi\Service\Publication\PublicationLinks;
use OCA\OpenCatalogi\Service\Publication\PublicationValidationService;
use OCA\OpenCatalogi\Service\Publication\PublicationVersionService;
use OCA\OpenCatalogi\Service\Publication\PublishedCollectionsService;
use OCA\OpenCatalogi\Service\Publication\PublishedRecordView;
use OCA\OpenCatalogi\Service\Publication\RuleCategoryStamp;
use OCA\OpenCatalogi\Service\Publication\TermRoll;
use OCA\OpenCatalogi\Service\RegisterSchemaLinkService;
use OCA\OpenCatalogi\Service\ServiceRegistrar;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenCatalogi\Service\SitemapClassificationElements;
use OCA\OpenCatalogi\Service\SitemapDocumentFields;
use OCA\OpenCatalogi\Service\SitemapDocumentMapper;
use OCA\OpenCatalogi\Service\SitemapOrganisationElements;
use OCA\OpenCatalogi\Service\TooiVocabularyService;
use OCA\OpenCatalogi\Service\ValueList\CuratedCategoryRegistry;
use OCA\OpenCatalogi\Service\ValueList\OpenRegisterOrganisations;
use OCA\OpenCatalogi\Service\ValueList\OrganisationActivation;
use OCA\OpenCatalogi\Service\ValueList\ValueListChoiceStore;
use OCA\OpenCatalogi\Service\Vocabulary\OpenRegisterVocabulary;
use OCA\OpenCatalogi\Service\Vocabulary\TooiValueListGraph;
use OCA\OpenCatalogi\Service\Vocabulary\ValueListDownload;
use OCA\OpenCatalogi\Service\Vocabulary\ValueListRefresh;
use OCA\OpenCatalogi\Service\Vocabulary\ValueListRefreshState;
use OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Unit\Support\InstalledOpenRegister;

/**
 * The refresh against the recorded TOOI downloads of the informatiecategorieën.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-each-scheme-is-refreshed-from-its-national-source-daily-req-wvc-002
 */
#[CoversClass(TooiSchemeRefresh::class)]
#[CoversClass(ValueListRefresh::class)]
#[CoversClass(ValueListDownload::class)]
#[CoversClass(ValueListRefreshState::class)]
#[UsesClass(CatalogAccessListener::class)]
#[UsesClass(CatalogSchemaEventListener::class)]
#[UsesClass(CatalogSchemaSlugs::class)]
#[UsesClass(StoredCategorySchemaSlugs::class)]
#[UsesClass(CompletenessListener::class)]
#[UsesClass(DiwooCompletenessListener::class)]
#[UsesClass(DocumentReferenceListener::class)]
#[UsesClass(EmbargoGuardListener::class)]
#[UsesClass(HandedOverRecordsListener::class)]
#[UsesClass(HiddenCategoryCheck::class)]
#[UsesClass(LicenceCheck::class)]
#[UsesClass(PlainSummaryCheck::class)]
#[UsesClass(PublicationAudienceCheck::class)]
#[UsesClass(PublicationLinksListener::class)]
#[UsesClass(PublicationRelationsListener::class)]
#[UsesClass(PublicationVersionListener::class)]
#[UsesClass(RuleCategoryListener::class)]
#[UsesClass(SingleLawfulValueListener::class)]
#[UsesClass(TermRollListener::class)]
#[UsesClass(ThemeFeaturedCheckListener::class)]
#[UsesClass(ThemeHotspotChange::class)]
#[UsesClass(ThemeHotspotGuard::class)]
#[UsesClass(ValueListChoiceListener::class)]
#[UsesClass(CatalogAccessService::class)]
#[UsesClass(CatalogiService::class)]
#[UsesClass(DcatLicenceRule::class)]
#[UsesClass(LocalCategoryAdmission::class)]
#[UsesClass(PipelineIncidents::class)]
#[UsesClass(PublicationIndexFieldMapper::class)]
#[UsesClass(WooCategoryRegistry::class)]
#[UsesClass(DocumentReferenceUrlPolicy::class)]
#[UsesClass(FileFacts::class)]
#[UsesClass(HandoverState::class)]
#[UsesClass(InstanceSettings::class)]
#[UsesClass(SingleLawfulValue::class)]
#[UsesClass(OpenRegisterLookup::class)]
#[UsesClass(PublicationLinker::class)]
#[UsesClass(CompletenessService::class)]
#[UsesClass(EmbargoGuard::class)]
#[UsesClass(PlainSummaryProvenance::class)]
#[UsesClass(PublicationLinks::class)]
#[UsesClass(PublicationValidationService::class)]
#[UsesClass(PublicationVersionService::class)]
#[UsesClass(PublishedCollectionsService::class)]
#[UsesClass(PublishedRecordView::class)]
#[UsesClass(RuleCategoryStamp::class)]
#[UsesClass(TermRoll::class)]
#[UsesClass(RegisterSchemaLinkService::class)]
#[UsesClass(ServiceRegistrar::class)]
#[UsesClass(SettingsService::class)]
#[UsesClass(SitemapClassificationElements::class)]
#[UsesClass(SitemapDocumentFields::class)]
#[UsesClass(SitemapDocumentMapper::class)]
#[UsesClass(SitemapOrganisationElements::class)]
#[UsesClass(TooiVocabularyService::class)]
#[UsesClass(CuratedCategoryRegistry::class)]
#[UsesClass(OpenRegisterOrganisations::class)]
#[UsesClass(OrganisationActivation::class)]
#[UsesClass(ValueListChoiceStore::class)]
#[UsesClass(OpenRegisterVocabulary::class)]
#[UsesClass(TooiValueListGraph::class)]
class TooiSchemeRefreshTest extends TestCase {

	/**
	 * The informatiecategorieën scheme.
	 */
	private const SCHEME = 'https://identifier.overheid.nl/tooi/def/thes/kern/wooInformatiecategorieen';

	/**
	 * The infocat018 concept version 4 of the list added.
	 */
	private const NEW_CONCEPT = 'https://identifier.overheid.nl/tooi/def/thes/kern/c_816e508d';

	/**
	 * The infocat012 concept, "jaarplan of jaarverslag".
	 */
	private const INFOCAT012 = 'https://identifier.overheid.nl/tooi/def/thes/kern/c_c6cd1213';

	/**
	 * The stored app config.
	 *
	 * @var array<string, string>
	 */
	private array $stored = [];

	/**
	 * The incidents raised.
	 *
	 * @var array<int, array{kind: string, subject: string, message: string}>
	 */
	private array $raised = [];

	/**
	 * The documents handed to the import.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $imported = [];

	/**
	 * The recorded download of the informatiecategorieën, version 4.
	 *
	 * @return string
	 */
	private static function recorded(): string {
		return (string)file_get_contents(__DIR__ . '/../../fixtures/tooi/scw_woo_informatiecategorieen_4.json');
	}//end recorded()

	/**
	 * A refresh of the one informatiecategorieën source.
	 *
	 * @param array<int, string>    $active   The scheme's active concept uris in the register.
	 * @param string|RuntimeException $download The download body, or the transport failure.
	 * @param bool                    $auditTrails Whether OpenRegister keeps audit trails.
	 *
	 * @return ValueListRefresh
	 */
	private function refresh(array $active, string|RuntimeException $download, bool $auditTrails = true): ValueListRefresh {
		$this->stored = [
			ValueListRefresh::SOURCES_KEY => (string)json_encode(
				[['key' => 'informatiecategorieen', 'scheme' => self::SCHEME, 'url' => 'https://example.test/ic.json']]
			),
		];

		$response = $this->createMock(originalClassName: IResponse::class);
		$client = $this->createMock(originalClassName: IClient::class);
		if ($download instanceof RuntimeException) {
			$client->method('get')->willThrowException($download);
		} else {
			$response->method('getBody')->willReturn($download);
			$client->method('get')->willReturn($response);
		}

		$clients = $this->createMock(originalClassName: IClientService::class);
		$clients->method('newClient')->willReturn($client);

		$vocabulary = $this->createMock(originalClassName: VocabularyRegisterInterface::class);
		$vocabulary->method('activeConceptUris')->willReturn($active);
		$vocabulary->method('import')->willReturnCallback(
			function (array $jsonLd): array {
				$this->imported[] = $jsonLd;
				return ['scheme' => self::SCHEME, 'created' => 1, 'updated' => 0, 'unchanged' => 17, 'deprecated' => 0];
			}
		);

		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => ($this->stored[$key] ?? $default)
		);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->stored[$key] = $value;
				return true;
			}
		);

		$incidents = $this->createMock(originalClassName: PipelineIncidents::class);
		$incidents->method('raise')->willReturnCallback(
			function (string $kind, string $subject, string $message): void {
				$this->raised[] = ['kind' => $kind, 'subject' => $subject, 'message' => $message];
			}
		);

		$time = $this->createMock(originalClassName: ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-11-25T03:00:00+00:00'));

		return new ValueListRefresh(
			download: new ValueListDownload(clients: $clients, graph: new TooiValueListGraph()),
			vocabulary: $vocabulary,
			state: new ValueListRefreshState(config: $config, time: $time, container: self::openRegister(auditTrails: $auditTrails)),
			incidents: $incidents,
		);
	}//end refresh()

	/**
	 * A container holding OpenRegister's settings service with the given audit trail switch.
	 *
	 * @param bool $auditTrails Whether audit trails are on.
	 *
	 * @return ContainerInterface The container.
	 */
	private static function openRegister(bool $auditTrails): ContainerInterface {
		$settings = new class($auditTrails) {
			/**
			 * Constructor.
			 *
			 * @param bool $on Whether audit trails are on.
			 */
			public function __construct(private bool $on) {
			}

			/**
			 * @return array<string, mixed>
			 */
			public function getRetentionSettingsOnly(): array {
				return ['auditTrailsEnabled' => $this->on];
			}
		};

		return new class($settings) implements ContainerInterface {
			/**
			 * Constructor.
			 *
			 * @param object $settings The settings service double.
			 */
			public function __construct(private object $settings) {
			}

			/**
			 * @param string $id The service id.
			 *
			 * @return mixed
			 */
			public function get(string $id): mixed {
				if ($id !== ValueListRefreshState::OPENREGISTER_SETTINGS) {
					throw new RuntimeException(message: 'Unexpected service ' . $id);
				}

				return $this->settings;
			}

			/**
			 * @param string $id The service id.
			 *
			 * @return bool
			 */
			public function has(string $id): bool {
				return $id === ValueListRefreshState::OPENREGISTER_SETTINGS;
			}
		};
	}//end openRegister()

	/**
	 * The 17 concepts the register holds before the source added infocat018.
	 *
	 * @return array<int, string>
	 */
	private static function seventeen(): array {
		$uris = [];
		foreach (json_decode(self::recorded(), true) as $node) {
			$isConcept = in_array('http://www.w3.org/2004/02/skos/core#Concept', (array)($node['@type'] ?? []), true);
			if ($isConcept === true && $node['@id'] !== self::NEW_CONCEPT) {
				$uris[] = $node['@id'];
			}
		}

		return $uris;
	}//end seventeen()

	/**
	 * A concept the source added reaches the register, under the configured scheme.
	 *
	 * @return void
	 */
	public function testANewConceptFromTheSourceIsImported(): void {
		$state = $this->refresh(active: self::seventeen(), download: self::recorded())->refreshAll();

		$this->assertCount(expectedCount: 1, haystack: $this->imported);
		$graph = $this->imported[0]['@graph'];
		$this->assertSame(expected: self::SCHEME, actual: $graph[0]['@id']);
		$this->assertSame(expected: 'http://www.w3.org/2004/02/skos/core#ConceptScheme', actual: $graph[0]['@type']);
		$this->assertContains(needle: self::NEW_CONCEPT, haystack: array_column($graph, '@id'));
		$this->assertCount(expectedCount: 19, haystack: $graph, message: 'the scheme and its 18 concepts');

		$this->assertNull(actual: $state['informatiecategorieen']['error']);
		$this->assertSame(expected: 1, actual: $state['informatiecategorieen']['created']);
		$this->assertSame(expected: '2026-11-25T03:00:00+00:00', actual: $state['informatiecategorieen']['lastRefreshAt']);
		$this->assertSame(expected: $state, actual: json_decode($this->stored[ValueListRefresh::STATE_KEY], true));
		$this->assertSame(expected: [], actual: $this->raised);
	}//end testANewConceptFromTheSourceIsImported()

	/**
	 * An answer holding 2 of 40 concepts imports nothing and raises a failure.
	 *
	 * @return void
	 */
	public function testAMassDeprecationIsRefused(): void {
		$all = json_decode(self::recorded(), true);
		$short = array_values(
			array_filter(
				$all,
				static fn (array $node): bool => in_array('http://www.w3.org/2004/02/skos/core#Concept', (array)$node['@type'], true) === false
			)
		);
		$concepts = array_values(
			array_filter($all, static fn (array $node): bool => in_array('http://www.w3.org/2004/02/skos/core#Concept', (array)$node['@type'], true))
		);
		$short[] = $concepts[0];
		$short[] = $concepts[1];

		$others = array_map(callback: static fn (int $i): string => 'https://example.test/c_' . $i, array: range(start: 1, end: 38));
		$active = array_merge([$concepts[0]['@id'], $concepts[1]['@id']], $others);
		$state = $this->refresh(active: $active, download: (string)json_encode($short))->refreshAll();

		$this->assertSame(expected: [], actual: $this->imported, message: 'nothing is imported, so the 40 concepts stay active');
		$this->assertStringContainsString(needle: '38 of 40', haystack: (string)$state['informatiecategorieen']['error']);
		$this->assertCount(expectedCount: 1, haystack: $this->raised);
		$this->assertSame(expected: ValueListRefresh::INCIDENT_KIND, actual: $this->raised[0]['kind']);
		$this->assertSame(expected: 'informatiecategorieen', actual: $this->raised[0]['subject']);
	}//end testAMassDeprecationIsRefused()

	/**
	 * A third deprecated is still a refresh: the guard refuses only more than a third.
	 *
	 * @return void
	 */
	public function testAThirdDeprecatedIsStillImported(): void {
		$active = array_merge(self::seventeen(), array_map(static fn (int $i): string => 'https://example.test/c_' . $i, range(1, 8)));
		$this->refresh(active: $active, download: self::recorded())->refreshAll();

		$this->assertCount(expectedCount: 1, haystack: $this->imported, message: '8 of 25 missing is under a third');
	}//end testAThirdDeprecatedIsStillImported()

	/**
	 * A failed or unreadable download keeps the scheme and raises a failure.
	 *
	 * @return void
	 */
	public function testAFailedDownloadKeepsTheScheme(): void {
		$state = $this->refresh(active: self::seventeen(), download: new RuntimeException('connection reset'))->refreshAll();

		$this->assertSame(expected: [], actual: $this->imported);
		$this->assertStringContainsString(needle: 'connection reset', haystack: (string)$state['informatiecategorieen']['error']);
		$this->assertCount(expectedCount: 1, haystack: $this->raised);

		$this->raised = [];
		$state = $this->refresh(active: self::seventeen(), download: '<html>maintenance</html>')->refreshAll();
		$this->assertSame(expected: [], actual: $this->imported);
		$this->assertStringContainsString(needle: 'not JSON', haystack: (string)$state['informatiecategorieen']['error']);
		$this->assertCount(expectedCount: 1, haystack: $this->raised);
	}//end testAFailedDownloadKeepsTheScheme()

	/**
	 * REQ-WVC-005: with OpenRegister's audit trails switched off the categories are not imported, the scheme stays as
	 * it is and the refusal is raised; switched on, the same refresh imports.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-woo-information-categories-are-audited-data-not-a-constant-req-wvc-005
	 */
	public function testWithoutAuditTrailsTheCategoriesAreNotRefreshed(): void {
		$state = $this->refresh(active: self::seventeen(), download: self::recorded(), auditTrails: false)->refreshAll();

		$this->assertSame(expected: [], actual: $this->imported);
		$this->assertStringContainsString(needle: 'no audit trails', haystack: (string)$state['informatiecategorieen']['error']);
		$this->assertCount(expectedCount: 1, haystack: $this->raised);
		$this->assertSame(expected: 'informatiecategorieen', actual: $this->raised[0]['subject']);

		$this->raised = [];
		$state = $this->refresh(active: self::seventeen(), download: self::recorded(), auditTrails: true)->refreshAll();
		$this->assertCount(expectedCount: 1, haystack: $this->imported);
		$this->assertNull(actual: $state['informatiecategorieen']['error']);
	}//end testWithoutAuditTrailsTheCategoriesAreNotRefreshed()

	/**
	 * The switch is OpenRegister's `auditTrailsEnabled`; without OpenRegister's settings, or when they cannot be read,
	 * the answer is OpenRegister's own default (on), as OpenRegister's save assumes in the same case.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-woo-information-categories-are-audited-data-not-a-constant-req-wvc-005
	 */
	public function testTheAuditTrailSwitchIsReadFromOpenRegister(): void {
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$time = $this->createMock(originalClassName: ITimeFactory::class);
		$unreadable = $this->createMock(originalClassName: ContainerInterface::class);
		$unreadable->method('get')->willThrowException(new RuntimeException(message: 'not installed'));

		$off = new ValueListRefreshState(config: $config, time: $time, container: self::openRegister(auditTrails: false));
		$on  = new ValueListRefreshState(config: $config, time: $time, container: self::openRegister(auditTrails: true));

		$this->assertFalse(condition: $off->auditTrailsOn());
		$this->assertTrue(condition: $on->auditTrailsOn());
		$this->assertTrue(condition: (new ValueListRefreshState(config: $config, time: $time, container: $unreadable))->auditTrailsOn());
		$this->assertTrue(condition: (new ValueListRefreshState(config: $config, time: $time))->auditTrailsOn());
	}//end testTheAuditTrailSwitchIsReadFromOpenRegister()

	/**
	 * The stored refresh results read back as an array, and anything unreadable reads as none.
	 *
	 * @return void
	 */
	public function testTheStoredResultsReadBackOrAreEmpty(): void {
		$time = $this->createMock(originalClassName: ITimeFactory::class);
		$stored = $this->createMock(originalClassName: IAppConfig::class);
		$stored->method('getValueString')->willReturn('{"tooi":{"ok":true}}');
		$broken = $this->createMock(originalClassName: IAppConfig::class);
		$broken->method('getValueString')->willReturn('not json');

		$this->assertSame(expected: ['tooi' => ['ok' => true]], actual: (new ValueListRefreshState(config: $stored, time: $time))->results());
		$this->assertSame(expected: [], actual: (new ValueListRefreshState(config: $broken, time: $time))->results());
	}//end testTheStoredResultsReadBackOrAreEmpty()

	/**
	 * A category renamed at the source is renamed in the register, and the
	 * concept's audit trail gains one row naming the system as actor, the time,
	 * and the label before and after. The rows are read back through
	 * OpenRegister's own AuditTrailMapper on an installed instance.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-woo-information-categories-are-audited-data-not-a-constant-req-wvc-005
	 */
	public function testACategoryChangeIsOnTheAuditTrailWithBeforeAndAfter(): void {
		$server = InstalledOpenRegister::container(test: $this);
		$audit = $server->get(InstalledOpenRegister::AUDIT_MAPPER);
		$renamed = self::withLabel(uri: self::INFOCAT012, label: 'jaarplan of jaarverslag (hernoemd)');

		// The register first holds the recorded list as the source publishes it.
		$this->realRefresh(server: $server, download: self::recorded())->refreshAll();
		$uuid = self::conceptUuid(server: $server, uri: self::INFOCAT012);
		$before = count(self::writes(rows: $audit->findAll(filters: ['object_uuid' => $uuid])));

		$started = new \DateTimeImmutable('-1 second');
		try {
			$state = $this->realRefresh(server: $server, download: $renamed)->refreshAll();
			$label = self::dutchLabelOf(server: $server, uri: self::INFOCAT012);
			$rows = self::writes(rows: $audit->findAll(filters: ['object_uuid' => $uuid], sort: ['id' => 'ASC']));
		} finally {
			// Leave the shared register as the source publishes it.
			$this->realRefresh(server: $server, download: self::recorded())->refreshAll();
		}

		$this->assertNull(actual: $state['informatiecategorieen']['error']);
		$this->assertSame(expected: 'jaarplan of jaarverslag (hernoemd)', actual: $label);
		$this->assertCount(expectedCount: ($before + 1), haystack: $rows, message: 'The rename leaves exactly one new audit row on the concept.');

		$row = end($rows);
		$this->assertSame(expected: $uuid, actual: $row->getObjectUuid());
		$this->assertSame(expected: 'update', actual: $row->getAction());
		$this->assertSame(expected: 'System', actual: $row->getUser(), message: 'The refresh job writes as the system, not as a user.');
		$this->assertGreaterThanOrEqual(expected: $started->getTimestamp(), actual: $row->getCreated()->getTimestamp());

		$changed = (string)json_encode($row->getChanged(), JSON_UNESCAPED_UNICODE);
		$this->assertStringContainsString(needle: '"jaarplan of jaarverslag"', haystack: $changed, message: 'The row holds the label before.');
		$this->assertStringContainsString(needle: '"jaarplan of jaarverslag (hernoemd)"', haystack: $changed, message: 'The row holds the label after.');
	}//end testACategoryChangeIsOnTheAuditTrailWithBeforeAndAfter()

	/**
	 * The rows that record a change, without the read rows OpenRegister keeps of every lookup.
	 *
	 * @param array<int, object> $rows Audit trail rows.
	 *
	 * @return array<int, object> The create, update and delete rows, in order.
	 */
	private static function writes(array $rows): array {
		return array_values(
			array_filter(
				$rows,
				static fn (object $row): bool => in_array($row->getAction(), ['create', 'update', 'delete'], true)
			)
		);
	}//end writes()

	/**
	 * The recorded list with one concept's Dutch label replaced.
	 *
	 * @param string $uri   The concept.
	 * @param string $label The new Dutch label.
	 *
	 * @return string The download body.
	 */
	private static function withLabel(string $uri, string $label): string {
		$nodes = json_decode(self::recorded(), true);
		foreach ($nodes as $index => $node) {
			if (($node['@id'] ?? null) === $uri) {
				$nodes[$index]['http://www.w3.org/2004/02/skos/core#prefLabel'] = [['@language' => 'nl', '@value' => $label]];
			}
		}

		return (string)json_encode($nodes);
	}//end withLabel()

	/**
	 * A refresh of the informatiecategorieën source over the instance's real
	 * vocabulary register and OpenRegister's real audit trail switch; only the
	 * download is the recorded body.
	 *
	 * @param ContainerInterface $server   The installed instance's container.
	 * @param string             $download The download body.
	 *
	 * @return ValueListRefresh
	 */
	private function realRefresh(ContainerInterface $server, string $download): ValueListRefresh {
		$recorded = $this->refresh(active: [], download: $download);
		$time = $this->createMock(originalClassName: ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime());
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => ($this->stored[$key] ?? $default)
		);

		return new ValueListRefresh(
			download: (new \ReflectionProperty($recorded, 'download'))->getValue($recorded),
			vocabulary: new OpenRegisterVocabulary(container: $server),
			state: new ValueListRefreshState(config: $config, time: $time, container: $server),
			incidents: (new \ReflectionProperty($recorded, 'incidents'))->getValue($recorded),
		);
	}//end realRefresh()

	/**
	 * The uuid of a concept in the instance's vocabulary register.
	 *
	 * @param ContainerInterface $server The installed instance's container.
	 * @param string             $uri    The concept.
	 *
	 * @return string The uuid.
	 */
	private static function conceptUuid(ContainerInterface $server, string $uri): string {
		$uuid = (self::conceptOf(server: $server, uri: $uri)['@uuid'] ?? null);
		self::assertIsString(actual: $uuid, message: 'The register holds the concept ' . $uri);
		return $uuid;
	}//end conceptUuid()

	/**
	 * The Dutch label the instance's register holds for a concept.
	 *
	 * @param ContainerInterface $server The installed instance's container.
	 * @param string             $uri    The concept.
	 *
	 * @return string|null The label.
	 */
	private static function dutchLabelOf(ContainerInterface $server, string $uri): ?string {
		$labels = (self::conceptOf(server: $server, uri: $uri)['prefLabel'] ?? null);
		if (is_array($labels) === true) {
			return ($labels['nl'] ?? null);
		}

		return $labels;
	}//end dutchLabelOf()

	/**
	 * A concept as the instance's register holds it.
	 *
	 * @param ContainerInterface $server The installed instance's container.
	 * @param string             $uri    The concept.
	 *
	 * @return array<string, mixed> The concept, empty when absent.
	 */
	private static function conceptOf(ContainerInterface $server, string $uri): array {
		$repository = $server->get(OpenRegisterVocabulary::CONCEPTS);
		$repository->clearCache();
		$read = static fn (): array => $repository->conceptsOf(schemeUri: self::SCHEME);
		// OpenRegister's system scope through its contract; the static run() only
		// exists before openregister 23323cda, where it is an instance method.
		if (interface_exists(OpenRegisterVocabulary::SYSTEM_SCOPE_CONTRACT) === true) {
			$concepts = $server->get(OpenRegisterVocabulary::SYSTEM_SCOPE_CONTRACT)->run($read);
		} else {
			$concepts = call_user_func([OpenRegisterVocabulary::SYSTEM_SCOPE, 'run'], $read);
		}

		return ($concepts[$uri] ?? []);
	}//end conceptOf()

	/**
	 * Without configured sources the seeded TOOI downloads are used.
	 *
	 * @return void
	 */
	public function testTheSeededSourcesAreTheTooiDownloads(): void {
		$refresh = $this->refresh(active: [], download: self::recorded());
		$this->stored = [ValueListRefresh::SOURCES_KEY => 'not json'];

		$sources = $refresh->sources();
		$this->assertSame(expected: ValueListRefresh::DEFAULT_SOURCES, actual: $sources);
		$this->assertSame(
			expected: [
				'informatiecategorieen',
				'documentsoorten',
				'soortHandeling',
				'talen',
				'organisaties-gemeenten',
				'organisaties-provincies',
				'organisaties-waterschappen',
				'organisaties-ministeries',
				'organisaties-zbo',
			],
			actual: array_column($sources, 'key')
		);
		foreach ($sources as $source) {
			$this->assertStringStartsWith(prefix: 'https://repository.officiele-overheidspublicaties.nl/waardelijsten/', string: $source['url']);
			$recorded = __DIR__ . '/../../fixtures/tooi/' . basename($source['url']);
			$this->assertFileExists(filename: $recorded, message: 'each seeded source has its recorded answer');
		}
	}//end testTheSeededSourcesAreTheTooiDownloads()

	/**
	 * The organisation registers are the sources an administrator activates from, and each builds concepts.
	 *
	 * The recorded gemeenten and zbo answers are cut to their list node and first 25
	 * organisations, to keep the fixtures small; the shape is the download's.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrator-activates-the-organisations-the-installation-publishes-for-req-wvl-005
	 */
	public function testTheOrganisationRegistersAreSeededAndEachBuildsConcepts(): void {
		$refresh = $this->refresh(active: [], download: self::recorded());
		$this->assertSame(expected: [], actual: $refresh->organisationSchemes(), message: 'configured sources without an organisation register name none');
		$this->stored = [ValueListRefresh::SOURCES_KEY => 'not json'];

		$schemes = $refresh->organisationSchemes();
		$this->assertSame(
			expected: [
				'https://identifier.overheid.nl/tooi/set/rwc_gemeenten_compleet',
				'https://identifier.overheid.nl/tooi/set/rwc_provincies_compleet',
				'https://identifier.overheid.nl/tooi/set/rwc_waterschappen_compleet',
				'https://identifier.overheid.nl/tooi/set/rwc_ministeries_compleet',
				'https://identifier.overheid.nl/tooi/set/rwc_zbo_compleet',
			],
			actual: $schemes
		);

		foreach (ValueListRefresh::DEFAULT_SOURCES as $source) {
			if (in_array($source['scheme'], $schemes, true) === false) {
				continue;
			}

			$decoded = json_decode((string)file_get_contents(__DIR__ . '/../../fixtures/tooi/' . basename($source['url'])), true);
			$built = (new TooiValueListGraph())->build(decoded: $decoded, schemeUri: $source['scheme']);
			$this->assertNotSame(expected: [], actual: $built['conceptUris'], message: $source['key'] . ' builds concepts');
			foreach ($built['conceptUris'] as $uri) {
				$this->assertStringStartsWith(prefix: 'https://identifier.overheid.nl/tooi/id/', string: $uri);
			}
		}
	}//end testTheOrganisationRegistersAreSeededAndEachBuildsConcepts()

	/**
	 * The refresh writes the national concepts only, never an administrator's choice (REQ-WVL-001).
	 *
	 * The choices live in `valueListChoice` objects beside the concepts; a refresh that
	 * reached them would overwrite a local label, order or hide on every daily run.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-organisations-own-text-sits-beside-the-normative-entry-req-wvl-001
	 */
	public function testTheRefreshWritesNoChoice(): void {
		$this->refresh(active: self::seventeen(), download: self::recorded())->refreshAll();

		$this->assertCount(expectedCount: 1, haystack: $this->imported);
		foreach ($this->imported[0]['@graph'] as $node) {
			$types = (array)($node['@type'] ?? []);
			$skos = ['http://www.w3.org/2004/02/skos/core#ConceptScheme', 'http://www.w3.org/2004/02/skos/core#Concept'];
			$this->assertNotSame(expected: [], actual: array_intersect($types, $skos), message: 'only the scheme and its concepts are imported');
			$this->assertStringNotContainsStringIgnoringCase(needle: 'valueListChoice', haystack: (string)json_encode($node));
		}

		$written = array_keys($this->stored);
		$expected = [ValueListRefresh::SOURCES_KEY, ValueListRefresh::STATE_KEY];
		sort($written);
		sort($expected);
		$this->assertSame(expected: $expected, actual: $written, message: 'the refresh stores its own state and nothing else');

		$constructor = new \ReflectionMethod(ValueListRefresh::class, '__construct');
		foreach ($constructor->getParameters() as $parameter) {
			$type = (string)$parameter->getType();
			$this->assertStringNotContainsString(needle: 'ValueListChoice', haystack: $type, message: 'the refresh has no way to reach the choices');
		}

		$source = (string)file_get_contents(__DIR__ . '/../../../lib/Service/Vocabulary/ValueListRefresh.php');
		$this->assertStringNotContainsStringIgnoringCase(needle: 'valueListChoice', haystack: $source);
	}//end testTheRefreshWritesNoChoice()

	/**
	 * The job is in info.xml, runs daily and calls the refresh.
	 *
	 * @return void
	 */
	public function testTheJobIsRegistered(): void {
		$infoXml = (string)file_get_contents(__DIR__ . '/../../../appinfo/info.xml');
		$this->assertStringContainsString(needle: '<job>OCA\\OpenCatalogi\\BackgroundJob\\TooiSchemeRefresh</job>', haystack: $infoXml);

		$refresh = $this->createMock(originalClassName: ValueListRefreshInterface::class);
		$refresh->expects($this->once())->method('refreshAll')->willReturn([]);
		$job = new TooiSchemeRefresh(time: $this->createMock(originalClassName: ITimeFactory::class), refresh: $refresh);
		$this->assertSame(expected: 86400, actual: $job->getInterval());

		$run = new \ReflectionMethod($job, 'run');
		$run->invoke($job, null);
	}//end testTheJobIsRegistered()

	/**
	 * A configured list with no valid source falls back to the seeded TOOI downloads; a valid one is kept, invalid rows dropped.
	 *
	 * @return void
	 */
	public function testAConfiguredListWithoutAValidSourceFallsBackToTheSeeded(): void {
		$refresh = $this->refresh(active: [], download: self::recorded());

		$this->stored = [ValueListRefresh::SOURCES_KEY => (string)json_encode([['key' => 'x'], 'not a source', ['key' => 1, 'scheme' => 's', 'url' => 'u']])];
		$this->assertSame(expected: ValueListRefresh::DEFAULT_SOURCES, actual: $refresh->sources());

		$valid = ['key' => 'eigen', 'scheme' => 'https://s.test/set', 'url' => 'https://s.test/download.json'];
		$this->stored = [ValueListRefresh::SOURCES_KEY => (string)json_encode([$valid + ['extra' => true], ['key' => 'x']])];
		$this->assertSame(expected: [$valid], actual: $refresh->sources());
	}//end testAConfiguredListWithoutAValidSourceFallsBackToTheSeeded()
}//end class
