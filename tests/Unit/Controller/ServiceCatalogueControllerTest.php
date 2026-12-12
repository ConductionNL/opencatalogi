<?php

/**
 * Unit tests for ServiceCatalogueController.
 *
 * The controller's job on a publication surface is to keep two failures apart:
 * serving something that is not public, and reporting "nothing" when the truth
 * is "we could not look". Both are asserted here on the response the caller
 * actually gets, not on a service return value the response might discard.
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
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\ServiceCatalogueController;
use OCA\OpenCatalogi\Service\CaseTypeCatalogueService;
use OCA\OpenCatalogi\Service\Catalogue\CatalogueUnreadableException;
use OCA\OpenCatalogi\Service\Catalogue\ExternalCatalogueUnreachableException;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\ServiceCatalogueService;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Unit tests for ServiceCatalogueController.
 */
class ServiceCatalogueControllerTest extends TestCase {

	private IRequest|MockObject $request;
	private IAppConfig|MockObject $config;
	private ContainerInterface|MockObject $container;
	private IL10N|MockObject $l10n;
	private IUserSession|MockObject $userSession;
	private ServiceCatalogueService|MockObject $catalogueService;
	private CaseTypeCatalogueService|MockObject $caseTypeService;
	private ServiceCatalogueController $controller;

	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->config = $this->createMock(IAppConfig::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnArgument(0);
		$this->userSession = $this->createMock(IUserSession::class);

		// onlyMethods: a double that could invent a method the real service
		// lacks would let a green test cover a call that 500s in production.
		$this->catalogueService = $this->getMockBuilder(ServiceCatalogueService::class)
			->disableOriginalConstructor()
			->onlyMethods(['readCatalogue', 'getObjectService'])
			->getMock();
		$this->caseTypeService = $this->getMockBuilder(CaseTypeCatalogueService::class)
			->disableOriginalConstructor()
			->onlyMethods(['importDefinition', 'diffAgainstSource', 'applyResync', 'publishedLinks', 'syncedAt'])
			->getMock();

		$this->config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = '') {
				if ($key === 'cors_allowed_origins') {
					return '*';
				}

				// Both register keys are configured, so the trait resolves.
				return '42';
			}
		);

		$this->container->method('get')->willReturnCallback(
			function (string $id) {
				if ($id === \OCP\IAppConfig::class) {
					return $this->config;
				}

				throw new \RuntimeException('not available: ' . $id);
			}
		);

		$this->controller = new ServiceCatalogueController(
			'opencatalogi',
			$this->request,
			$this->config,
			new OpenRegisterLookup($this->container, $this->createMock(IAppManager::class)),
			$this->l10n,
			$this->catalogueService,
			$this->caseTypeService
		);

	}//end setUp()

	/**
	 * An unreadable catalogue answers 503 with a named error.
	 *
	 * The mirror failure of publishing too much: telling a resident their
	 * municipality offers nothing, when the truth is that this app could not
	 * read its own register.
	 */
	public function testAnUnreadableCatalogueAnswers503RatherThanAnEmptyList(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->catalogueService->method('readCatalogue')
			->willThrowException(new CatalogueUnreadableException('OpenRegister is unavailable'));

		$response = $this->controller->index();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('catalogue-unreadable', $response->getData()['error']);

	}//end testAnUnreadableCatalogueAnswers503RatherThanAnEmptyList()

	public function testThePublicCatalogueCarriesCorsHeaders(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->catalogueService->method('readCatalogue')->willReturn(
			['entries' => [], 'groups' => [], 'unavailable' => 0, 'total' => 0]
		);

		$response = $this->controller->index();

		$this->assertSame('*', $response->getHeaders()['Access-Control-Allow-Origin']);

	}//end testThePublicCatalogueCarriesCorsHeaders()

	public function testAnUnavailableEntryIsServedRatherThanDropped(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->catalogueService->method('readCatalogue')->willReturn(
			[
				'entries' => [
					['title' => 'Werkt', 'available' => true],
					['title' => 'Kapot', 'available' => false, 'unavailableReason' => 'unknown-case-type'],
				],
				'groups' => [],
				'unavailable' => 1,
				'total' => 2,
			]
		);

		$data = $this->controller->index()->getData();

		$this->assertCount(2, $data['entries']);
		$this->assertSame('unknown-case-type', $data['entries'][1]['unavailableReason']);

	}//end testAnUnavailableEntryIsServedRatherThanDropped()

	/**
	 * The entries are answered again as `results`, the list a list page reads,
	 * each with its availability.
	 */
	public function testTheEntriesAreAnsweredAsResultsWithTheirAvailability(): void {
		$this->request->method('getParams')->willReturn(['_page' => 1, '_limit' => 20]);
		$entries = [
			['id' => 'a', 'title' => 'Parkeervergunning voor bewoners', 'available' => true],
			['id' => 'b', 'title' => 'Afvalcontainer voor inwoners', 'available' => false, 'unavailableReason' => 'unpublished-case-type'],
		];
		$this->catalogueService->method('readCatalogue')->willReturn(
			['entries' => $entries, 'groups' => [], 'unavailable' => 1, 'total' => 2]
		);

		$data = $this->controller->index()->getData();

		$this->assertSame($entries, $data['results']);
		$this->assertSame(2, $data['total']);
		$this->assertFalse($data['results'][1]['available']);

	}//end testTheEntriesAreAnsweredAsResultsWithTheirAvailability()

	/**
	 * The national catalogue we could not ask is reported as unreachable.
	 *
	 * A 200 with an empty body here is the reading that sends an administrator
	 * to the wrong system, so the status itself is the assertion.
	 */
	public function testAnUnreachableSourceAnswers502AndNamesItself(): void {
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) {
				return match ($key) {
					'sourceId' => 'i-navigator',
					'externalId' => 'verhuizing',
					default => $default,
				};
			}
		);
		$this->caseTypeService->method('importDefinition')
			->willThrowException(new ExternalCatalogueUnreachableException('the gateway is not installed'));

		$response = $this->controller->importCaseType();

		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertSame('external-catalogue-unreachable', $response->getData()['error']);

	}//end testAnUnreachableSourceAnswers502AndNamesItself()

	public function testAnImportWithoutItsParametersIsRefused(): void {
		$this->request->method('getParam')->willReturn('');

		$response = $this->controller->importCaseType();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('missing-parameters', $response->getData()['error']);

	}//end testAnImportWithoutItsParametersIsRefused()

	/**
	 * A published case type is answered with the links it publishes.
	 *
	 * The wire contract of `GET /api/case-types/{id}`: the definition, plus the
	 * form and API links resolved for it, plus when it was last synchronised.
	 */
	public function testAPublishedCaseTypeIsAnsweredWithItsLinks(): void {
		$definition = ['identifier' => 'vergunning', 'title' => 'Vergunning', 'published' => true];
		$objectService = new class($definition) {
			public function __construct(
				private readonly array $definition,
			) {
			}

			public function find(string $id, ?ObjectFindOptions $options = null, bool $_rbac = true, bool $_multitenancy = true): array {
				$register = $options?->register;
				$schema = $options?->schema;
				return $this->definition;
			}
		};
		$this->catalogueService->method('getObjectService')->willReturn($objectService);
		$this->caseTypeService->method('publishedLinks')->willReturn(
			['form' => 'https://example.org/form', 'apiDescription' => null, 'complete' => false]
		);
		$this->caseTypeService->method('syncedAt')->willReturn('2026-09-01T00:00:00+00:00');

		$response = $this->controller->caseType('vergunning');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('vergunning', $data['identifier']);
		$this->assertSame('https://example.org/form', $data['links']['form']);
		$this->assertSame('2026-09-01T00:00:00+00:00', $data['syncedAt']);

	}//end testAPublishedCaseTypeIsAnsweredWithItsLinks()

	/**
	 * A case type nobody can read answers 503, never an empty definition.
	 */
	public function testACaseTypeInAnUnreadableCatalogueAnswers503(): void {
		$this->catalogueService->method('getObjectService')
			->willThrowException(new CatalogueUnreadableException('OpenRegister is unavailable'));

		$response = $this->controller->caseType('vergunning');

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('catalogue-unreadable', $response->getData()['error']);

	}//end testACaseTypeInAnUnreadableCatalogueAnswers503()

	/**
	 * An object service stand-in that records what it was asked to store.
	 *
	 * A refusal that answers correctly and writes anyway is the failure these
	 * endpoints must not have, so the saves are observable rather than
	 * discarded.
	 *
	 * @param array<string, mixed> $stored The object `find()` answers with.
	 * @param array<int, mixed> $results The rows `searchObjects()` answers with.
	 *
	 * @return object The stand-in.
	 */
	private function objectStore(array $stored = [], array $results = []): object {
		return new class($stored, $results) {
			/**
			 * Every object handed to saveObject, in order.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $saved = [];

			/**
			 * The queries searchObjects was given.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $queries = [];

			/**
			 * @param array<string, mixed> $stored The object to answer with.
			 * @param array<int, mixed> $results The search rows.
			 */
			public function __construct(
				private array $stored,
				private array $results,
			) {
			}

			public function find(string $id, ?ObjectFindOptions $options = null, bool $_rbac = true, bool $_multitenancy = true): array {
				$register = $options?->register;
				$schema = $options?->schema;
				if ($this->stored === []) {
					throw new \RuntimeException('no such object: ' . $id);
				}

				return $this->stored;
			}

			/**
			 * @param array<string, mixed> $query The query.
			 *
			 * @return array<int, mixed> The rows.
			 */
			public function searchObjects(array $query, bool $_rbac = true): array {
				$this->queries[] = $query;

				return $this->results;
			}

			/**
			 * @param array<string, mixed> $object The object to store.
			 * @param array<int, string> $extend Unused here.
			 *
			 * @return array<string, mixed> The stored object.
			 */
			public function saveObject(
				array $object,
				ObjectSaveOptions $options = new ObjectSaveOptions(),
				bool $_rbac = true,
				bool $_multitenancy = true
			): array {
				$extend = $options->extend ?? [];
				$register = $options->target->register ?? '';
				$schema = $options->target->schema ?? '';
				$uuid = $options->uuid ?? '';
				if ($uuid !== '') {
					$object['id'] = $uuid;
				}

				$this->saved[] = $object;

				return $object;
			}
		};

	}//end objectStore()

	/**
	 * The repair list carries only the entries that are actually broken.
	 *
	 * An administrator opening this screen is asking "what do I have to fix",
	 * so an available entry appearing here would send them after nothing.
	 */
	public function testTheRepairListHoldsOnlyTheUnavailableEntries(): void {
		$this->catalogueService->method('readCatalogue')->willReturn(
			[
				'entries' => [
					['identifier' => 'ok', 'available' => true],
					['identifier' => 'broken', 'available' => false],
					['identifier' => 'also-broken', 'available' => false],
				],
			]
		);

		$response = $this->controller->unavailableEntries();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertSame(2, $data['total']);
		$this->assertSame(['broken', 'also-broken'], array_column($data['results'], 'identifier'));

	}//end testTheRepairListHoldsOnlyTheUnavailableEntries()

	/**
	 * A repair list that cannot be read answers 503, never "nothing to fix".
	 *
	 * The dangerous direction: an administrator told the catalogue is healthy
	 * because this app could not read it.
	 */
	public function testAnUnreadableRepairListAnswers503RatherThanNothingToFix(): void {
		$this->catalogueService->method('readCatalogue')
			->willThrowException(new CatalogueUnreadableException('OpenRegister is unavailable'));

		$response = $this->controller->unavailableEntries();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('catalogue-unreadable', $response->getData()['error']);

	}//end testAnUnreadableRepairListAnswers503RatherThanNothingToFix()

	/**
	 * A definition nobody imported has nothing to resynchronise against.
	 */
	public function testAPreviewOfADefinitionThatWasNeverImportedIsRefused(): void {
		$store = $this->objectStore(['identifier' => 'local-only']);
		$this->catalogueService->method('getObjectService')->willReturn($store);

		$response = $this->controller->previewResync('local-only');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('not-imported', $response->getData()['error']);
		$this->assertSame([], $store->saved);

	}//end testAPreviewOfADefinitionThatWasNeverImportedIsRefused()

	/**
	 * A definition that does not exist answers 404 on a preview, and nothing is asked of the source.
	 */
	public function testAPreviewOfAMissingDefinitionAnswers404(): void {
		$objects = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objects->method('find')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('gone'));
		$this->catalogueService->method('getObjectService')->willReturn($objects);
		$this->caseTypeService->expects($this->never())->method('diffAgainstSource');

		$response = $this->controller->previewResync('gone');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame('not-found', $response->getData()['error']);

	}//end testAPreviewOfAMissingDefinitionAnswers404()

	/**
	 * Without a configured case type register an import answers 503 before the source is asked.
	 */
	public function testAnImportWithoutAConfiguredRegisterAnswers503(): void {
		$this->importParameters();
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($key === 'cors_allowed_origins' ? '*' : '')
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id) => ($id === IAppConfig::class ? $config : throw new \RuntimeException('not available: ' . $id))
		);
		$this->caseTypeService->expects($this->never())->method('importDefinition');
		$controller = new ServiceCatalogueController(
			'opencatalogi',
			$this->request,
			$config,
			new OpenRegisterLookup($container, $this->createMock(IAppManager::class)),
			$this->l10n,
			$this->catalogueService,
			$this->caseTypeService
		);

		$response = $controller->importCaseType();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('register_not_configured', $response->getData()['error']);

	}//end testAnImportWithoutAConfiguredRegisterAnswers503()

	/**
	 * The preview hands back the difference and writes nothing.
	 *
	 * "Before anything applies" is the whole contract of this endpoint, so the
	 * empty save log is the assertion that matters as much as the body.
	 */
	public function testThePreviewAnswersTheDifferenceAndStoresNothing(): void {
		$store = $this->objectStore(
			['identifier' => 'vergunning', 'source' => ['sourceId' => 'vng', 'externalId' => 'ext-1']]
		);
		$this->catalogueService->method('getObjectService')->willReturn($store);
		$this->caseTypeService->method('diffAgainstSource')->willReturn(
			['changed' => ['title'], 'source' => ['title' => 'Vergunning aanvragen']]
		);

		$response = $this->controller->previewResync('vergunning');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['title'], $response->getData()['changed']);
		$this->assertSame([], $store->saved);

	}//end testThePreviewAnswersTheDifferenceAndStoresNothing()

	/**
	 * A source that cannot be reached answers 502 rather than an empty diff.
	 */
	public function testAPreviewAgainstAnUnreachableSourceAnswers502(): void {
		$store = $this->objectStore(
			['identifier' => 'vergunning', 'source' => ['sourceId' => 'vng', 'externalId' => 'ext-1']]
		);
		$this->catalogueService->method('getObjectService')->willReturn($store);
		$this->caseTypeService->method('diffAgainstSource')
			->willThrowException(new ExternalCatalogueUnreachableException('the national catalogue timed out'));

		$response = $this->controller->previewResync('vergunning');

		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());

	}//end testAPreviewAgainstAnUnreachableSourceAnswers502()

	/**
	 * Applying a resynchronisation stores exactly what the service produced.
	 */
	public function testApplyingAResyncStoresTheUpdatedDefinition(): void {
		$store = $this->objectStore(
			['identifier' => 'vergunning', 'source' => ['sourceId' => 'vng', 'externalId' => 'ext-1']]
		);
		$this->catalogueService->method('getObjectService')->willReturn($store);
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) {
				if ($key === 'accepted') {
					return ['title'];
				}

				return $default;
			}
		);
		$this->caseTypeService->method('diffAgainstSource')->willReturn(['changed' => ['title']]);
		$this->caseTypeService->method('applyResync')->willReturn(
			['identifier' => 'vergunning', 'title' => 'Vergunning aanvragen']
		);

		$response = $this->controller->applyResync('vergunning');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('Vergunning aanvragen', $response->getData()['title']);
		$this->assertCount(1, $store->saved);
		$this->assertSame('Vergunning aanvragen', $store->saved[0]['title']);
		$this->assertSame('vergunning', $store->saved[0]['id']);

	}//end testApplyingAResyncStoresTheUpdatedDefinition()

	/**
	 * Applying a resynchronisation to something never imported writes nothing.
	 */
	public function testApplyingAResyncToADefinitionThatWasNeverImportedWritesNothing(): void {
		$store = $this->objectStore(['identifier' => 'local-only']);
		$this->catalogueService->method('getObjectService')->willReturn($store);
		$this->request->method('getParam')->willReturn([]);

		$response = $this->controller->applyResync('local-only');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('not-imported', $response->getData()['error']);
		$this->assertSame([], $store->saved);

	}//end testApplyingAResyncToADefinitionThatWasNeverImportedWritesNothing()

	/**
	 * The request parameters of an import that names its source.
	 *
	 * @return void
	 */
	private function importParameters(): void {
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) {
				return match ($key) {
					'sourceId' => ' i-navigator ',
					'externalId' => 'verhuizing',
					default => $default,
				};
			}
		);

	}//end importParameters()

	/**
	 * An imported definition is stored once, with its source trimmed, and answered 201.
	 *
	 * @return void
	 */
	public function testAnImportedDefinitionIsStoredAndAnswered201(): void {
		$this->importParameters();
		$store = $this->objectStore();
		$this->catalogueService->method('getObjectService')->willReturn($store);
		$this->caseTypeService->expects($this->once())->method('importDefinition')
			->with('i-navigator', 'verhuizing')
			->willReturn(['identifier' => 'verhuizing', 'source' => ['sourceId' => 'i-navigator']]);

		$response = $this->controller->importCaseType();

		$this->assertSame(expected: Http::STATUS_CREATED, actual: $response->getStatus());
		$this->assertSame(expected: 'verhuizing', actual: $response->getData()['identifier']);
		$this->assertCount(expectedCount: 1, haystack: $store->saved);

	}//end testAnImportedDefinitionIsStoredAndAnswered201()

	/**
	 * A definition read from its source but not stored answers 503, never 201.
	 *
	 * @return void
	 */
	public function testAnImportThatCannotBeStoredAnswers503(): void {
		$this->importParameters();
		$this->caseTypeService->method('importDefinition')->willReturn(['identifier' => 'verhuizing']);
		$this->catalogueService->method('getObjectService')
			->willThrowException(new CatalogueUnreadableException('OpenRegister is unavailable'));

		$response = $this->controller->importCaseType();

		$this->assertSame(expected: Http::STATUS_SERVICE_UNAVAILABLE, actual: $response->getStatus());
		$this->assertSame(expected: 'catalogue-unreadable', actual: $response->getData()['error']);
		$this->assertSame(expected: 'The definition was read but could not be stored.', actual: $response->getData()['message']);

	}//end testAnImportThatCannotBeStoredAnswers503()

	/**
	 * An unknown case type answers 404 with the CORS headers a public read carries.
	 *
	 * @return void
	 */
	public function testAnUnknownCaseTypeAnswers404WithCors(): void {
		$this->request->method('getHeader')->willReturn('https://portal.example.org');
		$this->catalogueService->method('getObjectService')->willReturn($this->objectStore());

		$response = $this->controller->caseType('unknown');

		$this->assertSame(expected: Http::STATUS_NOT_FOUND, actual: $response->getStatus());
		$this->assertSame(expected: 'not-found', actual: $response->getData()['error']);
		$this->assertArrayHasKey(key: 'Access-Control-Allow-Origin', array: $response->getHeaders());

	}//end testAnUnknownCaseTypeAnswers404WithCors()

	/**
	 * An `accepted` that is not a list accepts nothing, rather than failing.
	 *
	 * @return void
	 */
	public function testAnAcceptedThatIsNotAListAcceptsNothing(): void {
		$store = $this->objectStore(
			stored: ['identifier' => 'vergunning', 'source' => ['sourceId' => 'vng', 'externalId' => 'ext-1']]
		);
		$this->catalogueService->method('getObjectService')->willReturn($store);
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) {
				if ($key === 'accepted') {
					return 'title';
				}

				return $default;
			}
		);
		$this->caseTypeService->method('diffAgainstSource')->willReturn(['changed' => ['title']]);
		$this->caseTypeService->expects($this->once())->method('applyResync')
			->with($this->anything(), $this->anything(), [])
			->willReturn(['identifier' => 'vergunning']);

		$response = $this->controller->applyResync('vergunning');

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		$this->assertSame(expected: 'vergunning', actual: $store->saved[0]['id']);

	}//end testAnAcceptedThatIsNotAListAcceptsNothing()

	/**
	 * The preflight answers the browser without touching the catalogue.
	 */
	public function testThePreflightAnswersWithoutReadingTheCatalogue(): void {
		$response = $this->controller->preflightedCors();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());

	}//end testThePreflightAnswersWithoutReadingTheCatalogue()

}//end class
