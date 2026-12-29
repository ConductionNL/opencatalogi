<?php

/**
 * The public read of a Woo decision names what was withheld and why, through both public routes.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-05-woo-decision-shows-what-was-withheld/specs/publications/spec.md#requirement-the-public-read-of-a-woo-decision-names-what-was-withheld-and-why-req-wdw-003
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Contract\WithheldFromPublicationInterface;
use OCA\OpenCatalogi\Controller\FederationController;
use OCA\OpenCatalogi\Controller\PublicationsController;
use OCA\OpenCatalogi\Service\CatalogiService;
use OCA\OpenCatalogi\Service\PublicationQueryService;
use OCA\OpenCatalogi\Service\PublicationService;
use OCA\OpenCatalogi\Service\UsageCounterService;
use OCA\OpenCatalogi\Service\Withheld\WithheldFromPublication;
use OCA\OpenCatalogi\Service\Withheld\WithheldFromPublicationStore;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use OCA\OpenCatalogi\Tests\Support\LegacyObjectArgs;

/**
 * OpenRegister as the public read sees it: rows per schema, objects by id.
 */
class PublicReadObjectService {

	/** @var array<string, list<array<string, mixed>>> Rows by schema id. */
	public array $rows = [];

	/** @var array<string, array<string, mixed>> Objects by id. */
	public array $objects = [];

	/** @var list<mixed> What searchObjects answers for the publication lookup. */
	public array $publication = [];

	/** @var array<string, mixed> What renderEntity answers. */
	public array $rendered = [];

	/** @var list<array<string, mixed>> The queries received. */
	public array $queries = [];

	public function searchObjectsPaginated(array $query, mixed ...$rest): array {
		$this->queries[] = $query;
		$rows = ($this->rows[(string)($query['@self']['schema'] ?? '')] ?? []);
		if (isset($query['_limit']) === true) {
			// Page like OpenRegister does: `_limit` rows per `_page`, from 1.
			$rows = array_slice($rows, (((int)($query['_page'] ?? 1) - 1) * (int)$query['_limit']), (int)$query['_limit']);
		}

		$results = [];
		foreach ($rows as $row) {
			$results[] = ['id' => $row['id'] ?? null, 'object' => $row];
		}

		return ['results' => $results];
	}//end searchObjectsPaginated()

	public function find(string $id, mixed ...$rest): array {
		$rest = LegacyObjectArgs::flatten(args: $rest);
		if (isset($this->objects[$id]) === false) {
			throw new RuntimeException('not found');
		}

		return $this->objects[$id];
	}//end find()

	public function searchObjects(mixed ...$rest): array {
		return $this->publication;
	}//end searchObjects()

	public function renderEntity(mixed ...$rest): array {
		return $this->rendered;
	}//end renderEntity()
}//end class

/**
 * REQ-WDW-003 through `publications#show` and `federation#publication`.
 *
 * @covers \OCA\OpenCatalogi\Service\Withheld\WithheldFromPublication
 * @covers \OCA\OpenCatalogi\Service\Withheld\WithheldFromPublicationStore
 * @uses \OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds
 * @uses \OCA\OpenCatalogi\Service\JsonList
 * @uses \OCA\OpenCatalogi\Service\ReadsObjectProperties
 * @covers \OCA\OpenCatalogi\Controller\PublicationsController
 * @uses   \OCA\OpenCatalogi\Controller\PublicationsControllerOptions
 * @covers \OCA\OpenCatalogi\Controller\FederationController
 * @covers \OCA\OpenCatalogi\Controller\FederationReads
 * @covers \OCA\OpenCatalogi\Controller\FederationUsage
 * @covers \OCA\OpenCatalogi\Controller\OptionalServices
 * @uses \OCA\OpenCatalogi\Controller\CorsSettings
 * @uses \OCA\OpenCatalogi\Service\Publication\PublicationLinkRules
 * @uses \OCA\OpenCatalogi\Service\Publication\PublicationRelations
 * @uses \OCA\OpenCatalogi\Controller\CatalogSlugQuery
 * @uses \OCA\OpenCatalogi\Controller\FoundPublication
 * @uses \OCA\OpenCatalogi\Controller\PublicationRead
 * @uses \OCA\OpenCatalogi\Service\OpenRegisterLookup
 * @uses \OCA\OpenCatalogi\Contract\PublicationUsage
 * @uses \OCA\OpenCatalogi\Controller\AnswersCrossOriginSearchRequests
 * @uses \OCA\OpenCatalogi\Controller\ResolvesAllowedOrigin
 * @uses \OCA\OpenCatalogi\Controller\ChangesController
 * @uses \OCA\OpenCatalogi\Controller\CorsAllowlist
 * @uses \OCA\OpenCatalogi\Http\DcatNegotiation
 * @uses \OCA\OpenCatalogi\Service\Publication\LocalPublicationState
 * @uses \OCA\OpenCatalogi\Controller\AnswersCrossOriginReadRequests
 */
class WithheldOnThePublicReadTest extends TestCase {

	private const CONFIG = [
		'publication_register' => 'reg-pub',
		'withheld_document_schema' => 'sch-withheld',
		'catalog_register' => 'reg-pub',
		'catalog_schema' => 'sch-catalog',
		'woo_register' => 'reg-woo',
		'woo_batch_schema' => 'sch-batch',
	];

	private PublicReadObjectService $objects;

	private WithheldFromPublication $withheld;

	protected function setUp(): void {
		$this->objects = new PublicReadObjectService();
		// A Woo decision published from dossiq: five documents, two withheld at 3 and 7 on 5.1.2.e.
		$ground = ['code' => '5.1.2.e', 'article' => 'Artikel 5.1, tweede lid, onder e', 'label' => 'Eerbiediging van de persoonlijke levenssfeer'];
		$this->objects->rows['sch-withheld'] = [
			['id' => 'w-7', 'publication' => 'pub-1', 'position' => 7, 'grounds' => [$ground], 'source' => 'dossiq', 'recordedAt' => '2026-10-10T10:00:00+00:00'],
			['id' => 'w-3', 'publication' => 'pub-1', 'position' => 3, 'grounds' => [$ground], 'source' => 'dossiq', 'recordedAt' => '2026-10-10T10:00:00+00:00'],
			['id' => 'w-x', 'publication' => 'pub-2', 'position' => 1, 'grounds' => [$ground], 'source' => 'dossiq', 'recordedAt' => '2026-10-10T10:00:00+00:00'],
		];
		$this->objects->rows['sch-catalog'] = [
			['id' => 'cat-1', 'slug' => 'woo', 'registers' => ['1'], 'schemas' => ['1'], 'showWithheld' => true],
		];
		$this->objects->publication = [$this->publicationEntity()];
		$this->objects->rendered = ['id' => 'pub-1', 'title' => 'Besluit op Woo-verzoek', '@self' => ['id' => 'pub-1', 'register' => '1', 'schema' => '1']];

		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => (self::CONFIG[$key] ?? $default)
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($this->objects);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isInstalled')->willReturn(true);

		$this->withheld = new WithheldFromPublication(
			store: new WithheldFromPublicationStore(config: $config, openRegister: new \OCA\OpenCatalogi\Service\OpenRegisterLookup($container, $appManager)),
			logger: new NullLogger(),
		);
	}//end setUp()

	/**
	 * The ObjectEntity the publication lookup finds, in the catalogue's register 1 and schema 1.
	 *
	 * @return \OCA\OpenRegister\Db\ObjectEntity
	 */
	private function publicationEntity(): \OCA\OpenRegister\Db\ObjectEntity {
		$entity = $this->getMockBuilder(\OCA\OpenRegister\Db\ObjectEntity::class)
			->disableOriginalConstructor()
			->onlyMethods(['getSchema', 'getRegister'])
			->addMethods(['getId'])
			->getMock();
		$entity->method('getId')->willReturn(42);
		$entity->method('getSchema')->willReturn('1');
		$entity->method('getRegister')->willReturn('1');

		return $entity;
	}//end publicationEntity()

	/**
	 * publications#show for a catalogue with or without the opt-in.
	 *
	 * @param bool $optIn Whether the catalogue opted in.
	 *
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function show(bool $optIn): array {
		$catalog = ['slug' => 'woo', 'registers' => [1], 'schemas' => [1]];
		if ($optIn === true) {
			$catalog['showWithheld'] = true;
		}

		$catalogi = $this->createMock(CatalogiService::class);
		$catalogi->method('getCatalogBySlug')->willReturn($catalog);
		$query = $this->createMock(PublicationQueryService::class);
		$query->method('applyCatalogReadRuleGuard')->willReturnCallback(static fn (array $catalog): array => $catalog);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getInstalledApps')->willReturn(['openregister']);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id): object => ($id === WithheldFromPublicationInterface::class ? $this->withheld : $this->objects)
		);
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn([]);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => $text);

		$controller = new PublicationsController(
			'opencatalogi',
			$request,
			$this->createMock(PublicationService::class),
			$catalogi,
			$query,
			$container,
			$appManager,
			new NullLogger(),
			$l10n,
			$this->createMock(UsageCounterService::class),
		);
		$response = $controller->show('woo', 'pub-1');

		return [$response->getStatus(), (array)$response->getData()];
	}//end show()

	/**
	 * federation#publication for the same publication.
	 *
	 * @return array<string, mixed>
	 */
	private function federation(): array {
		$publications = $this->createMock(PublicationService::class);
		$publications->method('getFederatedPublication')->willReturn(['success' => true, 'data' => $this->objects->rendered, 'status' => 200]);
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn([]);

		$controller = new FederationController($request, $publications, $this->createMock(IL10N::class), new NullLogger(), new \OCA\OpenCatalogi\Service\Publication\LocalPublicationState($this->withheld));

		return (array)$controller->publication('pub-1')->getData();
	}//end federation()

	public function testAnOptedInCatalogueShowsTheWithheldDocumentsOfADossiqDecision(): void {
		[$status, $data] = $this->show(optIn: true);

		$this->assertSame(200, $status);
		$this->assertSame([3, 7], array_column($data['withheld'], 'position'));
		foreach ($data['withheld'] as $entry) {
			$this->assertSame(['position', 'grounds', 'groundDetails'], array_keys($entry), 'no title, file, hash or reference');
			$this->assertSame(['5.1.2.e'], $entry['grounds']);
			$this->assertSame('Eerbiediging van de persoonlijke levenssfeer', $entry['groundDetails'][0]['label']);
			$this->assertSame('Artikel 5.1, tweede lid, onder e', $entry['groundDetails'][0]['article']);
		}
	}//end testAnOptedInCatalogueShowsTheWithheldDocumentsOfADossiqDecision()

	public function testWithoutOptInThereIsNoWithheldKeyEvenWithStoredEntries(): void {
		[$status, $data] = $this->show(optIn: false);

		$this->assertSame(200, $status);
		$this->assertArrayNotHasKey('withheld', $data);
	}//end testWithoutOptInThereIsNoWithheldKeyEvenWithStoredEntries()

	public function testTheFederationEndpointCarriesTheSameEntries(): void {
		[, $shown] = $this->show(optIn: true);

		$this->assertSame($shown['withheld'], $this->federation()['withheld']);
	}//end testTheFederationEndpointCarriesTheSameEntries()

	public function testTheFederationEndpointSaysNothingWhenACatalogueHoldingItDidNotOptIn(): void {
		$this->objects->rows['sch-catalog'][] = ['id' => 'cat-2', 'registers' => ['1'], 'schemas' => ['1'], 'showWithheld' => false];
		$this->assertArrayNotHasKey('withheld', $this->federation());

		$this->objects->rows['sch-catalog'] = [];
		$this->assertArrayNotHasKey('withheld', $this->federation(), 'an unresolved catalogue gives no key');
	}//end testTheFederationEndpointSaysNothingWhenACatalogueHoldingItDidNotOptIn()

	public function testAPeersPublicationGetsNoWithheldKeyEvenWhenTheIdsMatchALocalOptedInCatalogue(): void {
		// The peer's register and schema ids coincide with the opted-in local catalogue's.
		$publications = $this->createMock(PublicationService::class);
		$publications->method('getFederatedPublication')->willReturn(
			[
				'success' => true,
				'data' => ($this->objects->rendered + ['sources' => ['https://peer.example.com']]),
				'status' => 200,
				'federated' => true,
			]
		);
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn([]);
		$controller = new FederationController($request, $publications, $this->createMock(IL10N::class), new NullLogger(), new \OCA\OpenCatalogi\Service\Publication\LocalPublicationState($this->withheld));

		$data = (array)$controller->publication('pub-1')->getData();

		$this->assertArrayHasKey('sources', $data);
		$this->assertArrayNotHasKey('withheld', $data);

		// Peer data that only carries `sources` (no marker) is treated the same way.
		$publications = $this->createMock(PublicationService::class);
		$publications->method('getFederatedPublication')->willReturn(
			['success' => true, 'data' => ($this->objects->rendered + ['sources' => []]), 'status' => 200]
		);
		$controller = new FederationController($request, $publications, $this->createMock(IL10N::class), new NullLogger(), new \OCA\OpenCatalogi\Service\Publication\LocalPublicationState($this->withheld));

		$this->assertArrayNotHasKey('withheld', (array)$controller->publication('pub-1')->getData());
	}//end testAPeersPublicationGetsNoWithheldKeyEvenWhenTheIdsMatchALocalOptedInCatalogue()

	public function testAnExtendedRegisterAndSchemaStillGetTheListForALocalPublication(): void {
		// `?_extend[]=@self.register&_extend[]=@self.schema` turns both ids into objects.
		$this->objects->rendered['@self']['register'] = ['id' => '1', 'title' => 'Register'];
		$this->objects->rendered['@self']['schema'] = ['id' => '1', 'title' => 'Schema'];

		$data = $this->federation();

		$this->assertSame([3, 7], array_column($data['withheld'], 'position'));
	}//end testAnExtendedRegisterAndSchemaStillGetTheListForALocalPublication()

	public function testAnUnreadableAssessmentLeavesTheKeyOutOfTheAnswer(): void {
		// The batch names an assessment that cannot be read: the list is left out, not shortened.
		$this->objects->rows['sch-batch'] = [['id' => 'b-1', 'documents' => ['a-1', 'gone'], 'wooPublication' => ['publication' => 'pub-1']]];
		$this->objects->objects = ['a-1' => ['id' => 'a-1', 'assessment' => 'niet_openbaar', 'weigeringsgronden' => ['5.1.2.e']]];

		[$status, $data] = $this->show(optIn: true);
		$this->assertSame(200, $status);
		$this->assertArrayNotHasKey('withheld', $data);
		$this->assertArrayNotHasKey('withheld', $this->federation());
	}//end testAnUnreadableAssessmentLeavesTheKeyOutOfTheAnswer()

	public function testAnOptedInCatalogueWithNothingRecordedForThePublicationHasNoWithheldKey(): void {
		// No stored row and no batch for pub-1: "not recorded" must not read as "nothing withheld".
		$this->objects->rows['sch-withheld'] = [];

		[$status, $data] = $this->show(optIn: true);
		$this->assertSame(200, $status);
		$this->assertArrayNotHasKey('withheld', $data);
		$this->assertArrayNotHasKey('withheld', $this->federation());
	}//end testAnOptedInCatalogueWithNothingRecordedForThePublicationHasNoWithheldKey()

	public function testANonPublicPublicationShowsNothing(): void {
		// OpenRegister's RBAC hides a publication that is not public from the anonymous lookup.
		$this->objects->publication = [];

		[$status, $data] = $this->show(optIn: true);

		$this->assertSame(404, $status);
		$this->assertArrayNotHasKey('withheld', $data);
	}//end testANonPublicPublicationShowsNothing()

	public function testAnUnreadableListGivesNoKeyRatherThanAnEmptyOne(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn('');
		$this->withheld = new WithheldFromPublication(
			store: new WithheldFromPublicationStore(config: $config, openRegister: new \OCA\OpenCatalogi\Service\OpenRegisterLookup($this->createMock(ContainerInterface::class), $this->createMock(IAppManager::class))),
			logger: new NullLogger(),
		);

		[$status, $data] = $this->show(optIn: true);

		$this->assertSame(200, $status);
		$this->assertArrayNotHasKey('withheld', $data);
	}//end testAnUnreadableListGivesNoKeyRatherThanAnEmptyOne()

	/**
	 * The service over the same OpenRegister, with batch entries resolved through a grounds snapshot.
	 *
	 * @param string $snapshotPath The snapshot RefusalGrounds reads (dossiq is not installed here).
	 *
	 * @return void
	 */
	private function resolvingThrough(string $snapshotPath): void {
		// Pub-1 was also published from a Woo batch: the first document withheld on 5.1.2.e,
		// the second on a code the grounds list does not hold.
		$this->objects->rows['sch-withheld'] = [];
		$this->objects->rows['sch-batch'] = [
			['id' => 'b-1', 'documents' => ['a-1', 'a-2'], 'wooPublication' => ['publication' => 'pub-1']],
		];
		$this->objects->objects = [
			'a-1' => ['id' => 'a-1', 'assessment' => 'niet_openbaar', 'weigeringsgronden' => ['5.1.2.e']],
			'a-2' => ['id' => 'a-2', 'assessment' => 'niet_openbaar', 'weigeringsgronden' => ['9.9.9']],
		];
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => (self::CONFIG[$key] ?? $default)
		);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($this->objects);
		$appManager = $this->createMock(originalClassName: IAppManager::class);
		$appManager->method('isInstalled')->willReturn(true);

		$this->withheld = new WithheldFromPublication(
			store: new WithheldFromPublicationStore(config: $config, openRegister: new \OCA\OpenCatalogi\Service\OpenRegisterLookup($container, $appManager)),
			logger: new NullLogger(),
			refusalGrounds: new \OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds(snapshotPath: $snapshotPath),
		);
	}//end resolvingThrough()

	/**
	 * A batch entry's codes get the article and label of the grounds list; an unknown code gets neither.
	 *
	 * @return void
	 */
	public function testBatchEntriesGainGroundDetailsAndUnknownCodesAreNotGuessed(): void {
		$snapshot = tempnam(sys_get_temp_dir(), 'grounds');
		file_put_contents(
			$snapshot,
			json_encode(
				[
					'version' => 'test',
					'grounds' => [
						['code' => '5.1.2', 'article' => '5.1', 'label' => '', 'status' => 'active', 'citable' => false],
						['code' => '5.1.2.e', 'article' => '5.1', 'label' => 'Eerbiediging van de persoonlijke levenssfeer', 'status' => 'active'],
						['code' => '5.1.2.f', 'article' => '5.1', 'label' => 'Bedrijfsgegevens', 'status' => 'retired'],
					],
				]
			)
		);
		$this->resolvingThrough(snapshotPath: $snapshot);

		try {
			[$status, $data] = $this->show(optIn: true);
		} finally {
			unlink($snapshot);
		}

		$this->assertSame(expected: 200, actual: $status);
		$privacy = ['code' => '5.1.2.e', 'article' => '5.1', 'label' => 'Eerbiediging van de persoonlijke levenssfeer'];
		$this->assertSame(
			expected: [
				['position' => 1, 'grounds' => ['5.1.2.e'], 'groundDetails' => [$privacy]],
				['position' => 2, 'grounds' => ['9.9.9'], 'groundDetails' => [['code' => '9.9.9', 'article' => '', 'label' => '']]],
			],
			actual: $data['withheld']
		);
	}//end testBatchEntriesGainGroundDetailsAndUnknownCodesAreNotGuessed()

	/**
	 * An unreadable grounds list leaves every batch code unlabelled, and the withheld list still answers.
	 *
	 * @return void
	 */
	public function testAnUnreadableGroundsListLeavesTheBatchCodesUnlabelledAndTheListReadable(): void {
		$this->resolvingThrough(snapshotPath: sys_get_temp_dir() . '/no-such-grounds-' . uniqid() . '.json');

		[$status, $data] = $this->show(optIn: true);

		$this->assertSame(expected: 200, actual: $status);
		$this->assertSame(
			expected: [[['code' => '5.1.2.e', 'article' => '', 'label' => '']], [['code' => '9.9.9', 'article' => '', 'label' => '']]],
			actual: array_column($data['withheld'], 'groundDetails')
		);
	}//end testAnUnreadableGroundsListLeavesTheBatchCodesUnlabelledAndTheListReadable()
}//end class
