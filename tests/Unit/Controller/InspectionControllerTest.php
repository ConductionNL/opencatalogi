<?php

/**
 * Unit tests for InspectionController.
 *
 * The inspection link is checked at the read, so these tests assert on the
 * response a reader who followed a link out of a letter actually gets. The two
 * failures that matter are opposite: serving documents whose statutory period
 * has run out, and answering "not found" to a reader whose window is still
 * open.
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

require_once __DIR__ . '/../Service/Publication/TermRollFixture.php';

use OCA\OpenCatalogi\Controller\CallerRights;
use OCA\OpenCatalogi\Controller\InspectionController;
use OCA\OpenCatalogi\Controller\InspectionRecords;
use OCA\OpenCatalogi\Controller\RegisterAccess;
use OCA\OpenCatalogi\Service\Catalogue\CatalogueUnreadableException;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\Publication\InspectionService;
use OCA\OpenCatalogi\Service\ServiceCatalogueService;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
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
 * Unit tests for InspectionController.
 */
class InspectionControllerTest extends TestCase {
	use \Unit\Service\Publication\TermRollFixture;

	private IRequest|MockObject $request;
	private IAppConfig|MockObject $config;
	private ContainerInterface|MockObject $container;
	private IL10N|MockObject $l10n;
	private IUserSession|MockObject $userSession;
	private ServiceCatalogueService|MockObject $objects;
	private InspectionController $controller;

	/**
	 * The object service stand-in of the current case.
	 *
	 * @var object|null
	 */
	private ?object $store = null;

	private const GOLDEN = __DIR__ . '/fixtures/inspection-follow-golden.json';

	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->config = $this->createMock(IAppConfig::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnArgument(0);
		$this->userSession = $this->createMock(IUserSession::class);

		// onlyMethods against the real class: a double that could invent a
		// method the real service lacks would let a green test cover a call
		// that 500s in production.
		$this->objects = $this->getMockBuilder(ServiceCatalogueService::class)
			->disableOriginalConstructor()
			->onlyMethods(['getObjectService'])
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

		// The register resolver reads IAppConfig out of the container, so a
		// container that answers nothing makes every call here a 404 for the
		// wrong reason.
		$this->container->method('get')->willReturnCallback(
			function (string $id) {
				if ($id === \OCP\IAppConfig::class) {
					return $this->config;
				}

				throw new \RuntimeException('not available: ' . $id);
			}
		);

		$this->controller = new InspectionController(
			'opencatalogi',
			$this->request,
			$this->config,
			$this->l10n,
			new CallerRights(userSession: $this->userSession, capabilities: new \Unit\Support\AllowingCapabilityRights()),
			new InspectionRecords(
				new InspectionService($this->termRoll()),
				new RegisterAccess(new OpenRegisterLookup($this->container, $this->createMock(IAppManager::class)), $this->objects)
			)
		);

	}//end setUp()

	/**
	 * Make the object service answer one stored inspection.
	 *
	 * @param array<string, mixed> $inspection The stored inspection.
	 *
	 * @return void
	 */
	private function storedInspection(array $inspection): void {
		$this->objects->method('getObjectService')->willReturn($this->inspectionStore(inspection: $inspection));

	}//end storedInspection()

	/**
	 * An object service stand-in that answers one stored inspection and records every read.
	 *
	 * @param array<string, mixed>|null $inspection The stored inspection, or null for an unknown id.
	 *
	 * @return object The stand-in.
	 */
	private function inspectionStore(?array $inspection): object {
		$this->store = new class($inspection) {
			/**
			 * Every find() call, in order.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $reads = [];

			/**
			 * The multitenancy flag of every find() call, in order.
			 *
			 * @var array<int, bool>
			 */
			public array $multitenancy = [];

			public function __construct(
				private readonly ?array $inspection,
			) {
			}

			public function find(string $id, ?ObjectFindOptions $options = null, bool $_rbac = true, bool $_multitenancy = true): array {
				$register = $options?->register;
				$schema = $options?->schema;
				$this->reads[] = ['id' => $id, 'register' => $register, 'schema' => $schema, 'rbac' => $_rbac];
				$this->multitenancy[] = $_multitenancy;
				if ($this->inspection === null) {
					throw new \RuntimeException('Object not found');
				}

				return $this->inspection;
			}
		};

		return $this->store;
	}//end inspectionStore()

	/**
	 * Answer the `token` query parameter.
	 *
	 * @param string $token The token the reader presented.
	 *
	 * @return void
	 */
	private function withToken(string $token): void {
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) use ($token) {
				return ($key === 'token' ? $token : $default);
			}
		);

	}//end withToken()

	/**
	 * An open window answers the chosen documents, and only those.
	 *
	 * The wire contract of `GET /api/inspections/{id}`.
	 */
	public function testAnOpenWindowAnswersTheChosenDocuments(): void {
		$this->storedInspection(
			[
				'record' => 'besluit-1',
				'documents' => ['doc-1', 'doc-2'],
				'startDate' => '2026-09-01T00:00:00+00:00',
				'endDate' => '2099-01-01T00:00:00+00:00',
				'token' => 'the-token',
			]
		);
		$this->withToken('the-token');

		$response = $this->controller->follow('inspection-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('besluit-1', $data['record']);
		$this->assertSame(['doc-1', 'doc-2'], $data['documents']);

	}//end testAnOpenWindowAnswersTheChosenDocuments()

	/**
	 * A window whose period has ended answers 410 with the end date.
	 *
	 * Not 404: a reader who followed a link from a letter has to learn that the
	 * period is over, rather than that something is broken.
	 */
	public function testAClosedWindowAnswers410WithItsEndDate(): void {
		$this->storedInspection(
			[
				'record' => 'besluit-1',
				'documents' => ['doc-1'],
				'startDate' => '2020-01-01T00:00:00+00:00',
				'endDate' => '2020-02-01T00:00:00+00:00',
				'token' => 'the-token',
			]
		);
		$this->withToken('the-token');

		$response = $this->controller->follow('inspection-1');

		$this->assertSame(Http::STATUS_GONE, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('window-closed', $data['error']);
		$this->assertSame('2020-02-01T00:00:00+00:00', $data['endDate']);

	}//end testAClosedWindowAnswers410WithItsEndDate()

	/**
	 * A wrong token answers 404 and hands back no document.
	 */
	public function testAWrongTokenAnswersNotFoundAndNoDocuments(): void {
		$this->storedInspection(
			[
				'record' => 'besluit-1',
				'documents' => ['doc-1'],
				'startDate' => '2026-09-01T00:00:00+00:00',
				'endDate' => '2099-01-01T00:00:00+00:00',
				'token' => 'the-token',
			]
		);
		$this->withToken('a-guess');

		$response = $this->controller->follow('inspection-1');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertArrayNotHasKey('documents', $response->getData());

	}//end testAWrongTokenAnswersNotFoundAndNoDocuments()

	/**
	 * The link is read without RBAC, so an anonymous reader reaches an inspection only administrators may read.
	 */
	public function testTheLinkIsReadWithoutRbac(): void {
		$this->storedInspection(
			[
				'record' => 'besluit-1',
				'documents' => ['doc-1'],
				'startDate' => '2026-09-01T00:00:00+00:00',
				'endDate' => '2099-01-01T00:00:00+00:00',
				'token' => 'the-token',
			]
		);
		$this->withToken('the-token');

		$this->assertSame(Http::STATUS_OK, $this->controller->follow('inspection-1')->getStatus());
		$this->assertSame([['id' => 'inspection-1', 'register' => '42', 'schema' => '42', 'rbac' => false]], $this->store->reads);

	}//end testTheLinkIsReadWithoutRbac()

	/**
	 * The link is read across organisations: an anonymous reader belongs to none, so an
	 * organisation-scoped read found nothing and every valid link answered 404. The token
	 * is what lets the reader in.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-documents-go-on-public-inspection-for-exactly-the-statutory-period-req-pin-103
	 */
	public function testTheLinkIsReadAcrossOrganisations(): void {
		$this->storedInspection(
			inspection: [
				'record' => 'besluit-1',
				'documents' => ['doc-1'],
				'startDate' => '2026-09-01T00:00:00+00:00',
				'endDate' => '2099-01-01T00:00:00+00:00',
				'token' => 'the-token',
			]
		);
		$this->withToken(token: 'the-token');

		$this->assertSame(expected: Http::STATUS_OK, actual: $this->controller->follow(id: 'inspection-1')->getStatus());
		$this->assertSame(expected: [false], actual: $this->store->multitenancy);

	}//end testTheLinkIsReadAcrossOrganisations()

	/**
	 * An object found in another schema is not an inspection, even with the right token.
	 */
	public function testAnObjectOfAnotherSchemaIsNotAnInspection(): void {
		$this->storedInspection(
			[
				'@self' => ['register' => '42', 'schema' => '7'],
				'record' => 'besluit-1',
				'documents' => ['doc-1'],
				'startDate' => '2026-09-01T00:00:00+00:00',
				'endDate' => '2099-01-01T00:00:00+00:00',
				'token' => 'the-token',
			]
		);
		$this->withToken('the-token');

		$response = $this->controller->follow('inspection-1');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertArrayNotHasKey('documents', $response->getData());

	}//end testAnObjectOfAnotherSchemaIsNotAnInspection()

	/**
	 * A request without a token reads nothing, even when the register is down.
	 */
	public function testARequestWithoutATokenReadsNothing(): void {
		$this->objects->expects($this->never())->method('getObjectService');
		$this->withToken('');

		$response = $this->controller->follow('inspection-1');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['error' => 'unknown-inspection'], $response->getData());

	}//end testARequestWithoutATokenReadsNothing()

	/**
	 * A forged token answers nothing that is stored on the inspection.
	 *
	 * The stored values a reader could try (the opener, the record, the dates)
	 * and a token one character off all answer the same 404.
	 */
	public function testAForgedTokenAnswersNothingStored(): void {
		$stored = [
			'record' => 'besluit-1',
			'documents' => ['doc-1'],
			'startDate' => '2026-09-01T00:00:00+00:00',
			'endDate' => '2099-01-01T00:00:00+00:00',
			'token' => 'the-token',
			'openedBy' => 'beheerder',
		];

		foreach (['beheerder', 'besluit-1', 'inspection-1', 'the-token ', ' the-token', 'the-tokeN'] as $forged) {
			$this->setUp();
			$this->storedInspection($stored);
			$this->withToken($forged);

			$response = $this->controller->follow('inspection-1');

			$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus(), $forged);
			$this->assertSame(['error' => 'unknown-inspection'], $response->getData(), $forged);
		}

	}//end testAForgedTokenAnswersNothingStored()

	/**
	 * The stored inspections and presented tokens the follow golden replays.
	 *
	 * @return array<string, array{0: array<string, mixed>|null, 1: string}>
	 */
	public static function followWorlds(): array {
		$open = [
			'record' => 'besluit-1',
			'documents' => ['doc-1', 'doc-2'],
			'startDate' => '2026-09-01T00:00:00+00:00',
			'endDate' => '2099-01-01T00:00:00+00:00',
			'token' => 'the-token',
			'openedBy' => 'beheerder',
		];
		$closed = array_replace($open, ['startDate' => '2020-01-01T00:00:00+00:00', 'endDate' => '2020-02-01T00:00:00+00:00']);

		return [
			'open window, right token' => [$open, 'the-token'],
			'closed window, right token' => [$closed, 'the-token'],
			'open window, wrong token' => [$open, 'a-guess'],
			'open window, token prefix' => [$open, 'the-tok'],
			'open window, token in other case' => [$open, 'THE-TOKEN'],
			'closed window, wrong token' => [$closed, 'a-guess'],
			'open window, no token presented' => [$open, ''],
			'stored token empty, none presented' => [array_replace($open, ['token' => '']), ''],
			'stored token missing, one presented' => [array_diff_key($open, ['token' => true]), 'the-token'],
			'unreadable window, right token' => [array_replace($open, ['endDate' => 'not a date']), 'the-token'],
			'unreadable window, wrong token' => [array_replace($open, ['endDate' => 'not a date']), 'a-guess'],
			'documents not a list, right token' => [array_replace($open, ['documents' => 'doc-1']), 'the-token'],
			'unknown id, a token presented' => [null, 'the-token'],
		];

	}//end followWorlds()

	/**
	 * What following a link answers, and which inspection it read, matches the recording.
	 *
	 * @param array<string, mixed>|null $inspection The stored inspection, or null for an unknown id.
	 * @param string $token The token the reader presented.
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('followWorlds')]
	public function testFollowMatchesTheRecording(?array $inspection, string $token): void {
		$this->objects->method('getObjectService')->willReturn($this->inspectionStore(inspection: $inspection));
		$this->withToken($token);

		$response = $this->controller->follow('inspection-1');
		$headers = $response->getHeaders();
		$actual = [
			'status' => $response->getStatus(),
			'data' => $response->getData(),
			'cors' => [($headers['Access-Control-Allow-Origin'] ?? null), ($headers['Access-Control-Allow-Credentials'] ?? null)],
		];

		// Whether a request without a token reads anything is pinned by its own test.
		if ($token !== '') {
			$actual['reads'] = array_map(
				static fn (array $read): array => array_diff_key($read, ['rbac' => true]),
				$this->store->reads
			);
		}

		$recorded = [];
		if (file_exists(self::GOLDEN) === true) {
			$recorded = json_decode((string)file_get_contents(self::GOLDEN), true);
		}

		$name = (string)$this->dataName();
		if (getenv('GOLDEN_RECORD') === '1') {
			$recorded[$name] = $actual;
			file_put_contents(self::GOLDEN, json_encode($recorded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
		}

		$this->assertArrayHasKey($name, $recorded, 'No recording for ' . $name);
		$this->assertSame($recorded[$name], json_decode((string)json_encode($actual), true));

	}//end testFollowMatchesTheRecording()

	/**
	 * A register this app cannot read answers 503, never an empty inspection.
	 */
	public function testAnUnreadableRegisterAnswers503(): void {
		$this->objects->method('getObjectService')
			->willThrowException(new CatalogueUnreadableException('OpenRegister is unavailable'));
		$this->withToken('the-token');

		$response = $this->controller->follow('inspection-1');

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('register-unreadable', $response->getData()['error']);

	}//end testAnUnreadableRegisterAnswers503()

	/**
	 * An object service stand-in that records what it was asked to store.
	 *
	 * @return object The stand-in.
	 */
	private function recordingStore(): object {
		return new class {
			/**
			 * Every object handed to saveObject, in order.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $saved = [];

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
				$_unowned = $options->actor->unowned ?? false;
				$object['id'] = 'inspection-1';
				$this->saved[] = $object;

				return $object;
			}
		};

	}//end recordingStore()

	/**
	 * Answer request parameters from a map.
	 *
	 * @param array<string, mixed> $params The parameters.
	 *
	 * @return void
	 */
	private function withOpenParams(array $params): void {
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => ($params[$key] ?? $default)
		);

	}//end withOpenParams()

	/**
	 * An inspection is stored with the term its record type declares.
	 */
	public function testAnInspectionIsStoredForTheDeclaredTerm(): void {
		$store = $this->recordingStore();
		$this->objects->method('getObjectService')->willReturn($store);
		$this->withOpenParams(
			[
				'record' => ['id' => 'besluit-1'],
				'recordType' => ['slug' => 'omgevingsvergunning', 'inspectionTermDays' => 42],
				'documents' => ['doc-a', 'doc-b'],
			]
		);

		$response = $this->controller->open();

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertCount(1, $store->saved);
		$this->assertSame(42, $store->saved[0]['termDays']);
		$this->assertSame(['doc-a', 'doc-b'], $store->saved[0]['documents']);

	}//end testAnInspectionIsStoredForTheDeclaredTerm()

	/**
	 * A second record type that declares an inspection term opens its
	 * inspection the same way, with that type's own term.
	 *
	 * @return void
	 */
	public function testASecondRecordTypeUsesTheSameMechanismWithItsOwnTerm(): void {
		$store = $this->recordingStore();
		$this->objects->method('getObjectService')->willReturn($store);
		$this->withOpenParams(
			[
				'record' => ['id' => 'subsidie-7'],
				'recordType' => ['slug' => 'subsidiebesluit', 'inspectionTermDays' => 14],
				'documents' => ['doc-c'],
			]
		);

		$response = $this->controller->open();

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertCount(1, $store->saved);
		$this->assertSame(14, $store->saved[0]['termDays']);
		$this->assertSame('subsidiebesluit', $store->saved[0]['recordType']);
		$this->assertSame(['doc-c'], $store->saved[0]['documents']);

	}//end testASecondRecordTypeUsesTheSameMechanismWithItsOwnTerm()

	/**
	 * Opening an inspection stores the rolled end: a term chosen to land on a
	 * Saturday is stored ending on the next working day, with where it landed
	 * before the roll and why.
	 */
	public function testOpenStoresTheRolledEndDate(): void {
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$days = (6 - (int)$now->format('N') + 7) % 7 + 7;

		$store = $this->recordingStore();
		$this->objects->method('getObjectService')->willReturn($store);
		$this->withOpenParams(
			[
				'record' => ['id' => 'besluit-1'],
				'recordType' => ['slug' => 'omgevingsvergunning', 'inspectionTermDays' => $days],
				'documents' => ['doc-a'],
			]
		);

		$response = $this->controller->open();

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$saved = $store->saved[0];
		$unrolled = new \DateTimeImmutable($saved['unrolledEndDate']);
		$end = new \DateTimeImmutable($saved['endDate']);
		$this->assertSame('6', $unrolled->format('N'), 'The term must land on a Saturday.');
		$this->assertGreaterThan($unrolled, $end);
		$this->assertLessThan(6, (int)$end->format('N'), 'The stored end must be a working day.');
		$this->assertNotNull($saved['rolledBy']);
		$this->assertSame($unrolled->format('H:i:s'), $end->format('H:i:s'));

	}//end testOpenStoresTheRolledEndDate()

	/**
	 * With no term engine, opening an inspection answers 503 with the reason and stores nothing.
	 */
	public function testAnUnreachableTermEngineOpensNothingAndStoresNothing(): void {
		$store = $this->recordingStore();
		$this->objects->method('getObjectService')->willReturn($store);
		$this->withOpenParams(
			[
				'record' => ['id' => 'besluit-1'],
				'recordType' => ['slug' => 'omgevingsvergunning', 'inspectionTermDays' => 42],
				'documents' => ['doc-a'],
			]
		);
		$controller = new InspectionController(
			'opencatalogi',
			$this->request,
			$this->config,
			$this->l10n,
			new CallerRights(userSession: $this->userSession, capabilities: new \Unit\Support\AllowingCapabilityRights()),
			new InspectionRecords(
				new InspectionService($this->termRoll(engineAvailable: false)),
				new RegisterAccess(new OpenRegisterLookup($this->container, $this->createMock(IAppManager::class)), $this->objects)
			)
		);

		$response = $controller->open();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('term-engine-unavailable', $response->getData()['error']);
		$this->assertStringStartsWith('The term engine is unavailable', $response->getData()['message']);
		$this->assertSame([], $store->saved);

	}//end testAnUnreachableTermEngineOpensNothingAndStoresNothing()

	/**
	 * A record type with no term opens no inspection, and stores nothing.
	 *
	 * The term is the statutory period. Defaulting it would put documents on
	 * public inspection for a length of time nobody chose.
	 */
	public function testARecordTypeWithNoTermOpensNothingAndStoresNothing(): void {
		$store = $this->recordingStore();
		$this->objects->method('getObjectService')->willReturn($store);
		$this->withOpenParams(
			[
				'record' => ['id' => 'besluit-1'],
				'recordType' => ['slug' => 'onbekend'],
				'documents' => ['doc-a'],
			]
		);

		$response = $this->controller->open();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('inspection-refused', $response->getData()['error']);
		$this->assertSame([], $store->saved);

	}//end testARecordTypeWithNoTermOpensNothingAndStoresNothing()

	/**
	 * An inspection over no documents is refused, and stores nothing.
	 */
	public function testAnInspectionOverNoDocumentsIsRefusedAndStoresNothing(): void {
		$store = $this->recordingStore();
		$this->objects->method('getObjectService')->willReturn($store);
		$this->withOpenParams(
			[
				'record' => ['id' => 'besluit-1'],
				'recordType' => ['slug' => 'omgevingsvergunning', 'inspectionTermDays' => 42],
				'documents' => [],
			]
		);

		$response = $this->controller->open();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('inspection-refused', $response->getData()['error']);
		$this->assertSame([], $store->saved);

	}//end testAnInspectionOverNoDocumentsIsRefusedAndStoresNothing()

	/**
	 * Parameters of the wrong shape are refused before anything is opened.
	 */
	public function testParametersOfTheWrongShapeAreRefused(): void {
		$store = $this->recordingStore();
		$this->objects->method('getObjectService')->willReturn($store);
		$this->withOpenParams(['record' => 'not-an-array', 'recordType' => [], 'documents' => []]);

		$response = $this->controller->open();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('missing-parameters', $response->getData()['error']);
		$this->assertSame([], $store->saved);

	}//end testParametersOfTheWrongShapeAreRefused()

	/**
	 * Documents that are not a list are refused like any other parameter, and
	 * a refused inspection names why.
	 */
	public function testTheRefusalsNameWhy(): void {
		$store = $this->recordingStore();
		$this->objects->method('getObjectService')->willReturn($store);
		$this->withOpenParams(['record' => ['id' => 'b'], 'recordType' => ['inspectionTermDays' => 4], 'documents' => 'doc-a']);
		$this->assertSame(['error' => 'missing-parameters'], $this->controller->open()->getData());

		$this->setUp();
		$this->objects->method('getObjectService')->willReturn($store);
		$this->withOpenParams(['record' => ['id' => 'b'], 'recordType' => ['slug' => 'x', 'inspectionTermDays' => 4], 'documents' => []]);
		$this->assertSame(
			['error' => 'inspection-refused', 'message' => 'An inspection needs the documents chosen for it. An inspection over nothing is not an inspection.'],
			$this->controller->open()->getData()
		);
		$this->assertSame([], $store->saved);

	}//end testTheRefusalsNameWhy()

	/**
	 * An inspection that cannot be stored answers 503, never a quiet success.
	 *
	 * The caller is told the documents are on inspection; if the write was
	 * lost, nobody can see them and nobody knows.
	 */
	public function testAnInspectionThatCannotBeStoredAnswers503(): void {
		$this->objects->method('getObjectService')
			->willThrowException(new CatalogueUnreadableException('OpenRegister is unavailable'));
		$this->withOpenParams(
			[
				'record' => ['id' => 'besluit-1'],
				'recordType' => ['slug' => 'omgevingsvergunning', 'inspectionTermDays' => 42],
				'documents' => ['doc-a'],
			]
		);

		$response = $this->controller->open();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('register-unreadable', $response->getData()['error']);

	}//end testAnInspectionThatCannotBeStoredAnswers503()

	/**
	 * Numeric document ids are stored as strings.
	 */
	public function testNumericDocumentIdsAreStoredAsStrings(): void {
		$store = $this->recordingStore();
		$this->objects->method('getObjectService')->willReturn($store);
		$this->withOpenParams(
			[
				'record' => ['id' => 'besluit-1'],
				'recordType' => ['slug' => 'omgevingsvergunning', 'inspectionTermDays' => 42],
				'documents' => [7, 'doc-b'],
			]
		);

		$response = $this->controller->open();

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(['7', 'doc-b'], $store->saved[0]['documents']);

	}//end testNumericDocumentIdsAreStoredAsStrings()

	/**
	 * A stored object in an envelope answers its properties with the envelope id.
	 */
	public function testAnEnvelopedStoredInspectionAnswersItsPropertiesWithTheEnvelopeId(): void {
		$store = new class {
			/**
			 * Answer the saved inspection inside an OpenRegister envelope.
			 *
			 * @param array<string, mixed> $object The inspection.
			 * @param array<int, string> $extend Unused here.
			 * @param string $register Unused here.
			 * @param string $schema Unused here.
			 *
			 * @return array<string, mixed> The envelope.
			 */
			public function saveObject(array $object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true, bool $_multitenancy = true): array {
				$extend = $options->extend ?? [];
				$register = $options->target->register ?? '';
				$schema = $options->target->schema ?? '';
				$_unowned = $options->actor->unowned ?? false;
				return ['id' => 'inspection-7', 'object' => ['termDays' => $object['termDays']]];
			}
		};
		$this->objects->method('getObjectService')->willReturn($store);
		$this->withOpenParams(
			[
				'record' => ['id' => 'besluit-1'],
				'recordType' => ['slug' => 'omgevingsvergunning', 'inspectionTermDays' => 42],
				'documents' => ['doc-a'],
			]
		);

		$response = $this->controller->open();

		$this->assertSame(['termDays' => 42, 'id' => 'inspection-7'], $response->getData());

	}//end testAnEnvelopedStoredInspectionAnswersItsPropertiesWithTheEnvelopeId()

	/**
	 * Capability rights that grant exactly one right.
	 *
	 * @param string $only The one right granted.
	 *
	 * @return \Unit\Support\AllowingCapabilityRights The rights, recording what was asked.
	 */
	private function rightsGranting(string $only): \Unit\Support\AllowingCapabilityRights {
		return new class($only) extends \Unit\Support\AllowingCapabilityRights {
			/**
			 * Constructor.
			 *
			 * @param string $only The one right granted.
			 */
			public function __construct(private readonly string $only) {
				parent::__construct(false);
			}

			/**
			 * Only the one right.
			 *
			 * @param string      $verb   The right.
			 * @param string|null $userId The user.
			 *
			 * @return bool Whether it is the granted one.
			 */
			public function may(string $verb, ?string $userId): bool {
				$this->asked[] = [$verb, $userId];
				return $verb === $this->only;
			}
		};

	}//end rightsGranting()

	/**
	 * The inspection controller over the shared doubles with the given rights.
	 *
	 * @param \Unit\Support\AllowingCapabilityRights $rights The rights.
	 *
	 * @return InspectionController The controller.
	 */
	private function controllerWith(\Unit\Support\AllowingCapabilityRights $rights): InspectionController {
		return new InspectionController(
			'opencatalogi',
			$this->request,
			$this->config,
			$this->l10n,
			new CallerRights(userSession: $this->userSession, capabilities: $rights),
			new InspectionRecords(
				new InspectionService($this->termRoll()),
				new RegisterAccess(new OpenRegisterLookup($this->container, $this->createMock(IAppManager::class)), $this->objects)
			)
		);

	}//end controllerWith()

	/**
	 * A non-administrator granted only openInspection opens a period (REQ-WAB-004).
	 *
	 * @return void
	 */
	public function testAUserWithOnlyOpenInspectionMayOpen(): void {
		$store = $this->recordingStore();
		$this->objects->method('getObjectService')->willReturn($store);
		$this->withOpenParams(
			[
				'record' => ['id' => 'besluit-1'],
				'recordType' => ['slug' => 'omgevingsvergunning', 'inspectionTermDays' => 42],
				'documents' => ['doc-a'],
			]
		);
		$rights = $this->rightsGranting('openInspection');

		$response = $this->controllerWith($rights)->open();

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertCount(1, $store->saved);
		$this->assertSame('openInspection', $rights->asked[0][0]);

	}//end testAUserWithOnlyOpenInspectionMayOpen()

	/**
	 * A user holding another right but not openInspection gets 403 naming it, and nothing is stored (REQ-WAB-004).
	 *
	 * @return void
	 */
	public function testAUserWithoutTheRightGets403(): void {
		$store = $this->recordingStore();
		$this->objects->method('getObjectService')->willReturn($store);
		$this->withOpenParams(
			[
				'record' => ['id' => 'besluit-1'],
				'recordType' => ['slug' => 'omgevingsvergunning', 'inspectionTermDays' => 42],
				'documents' => ['doc-a'],
			]
		);

		$response = $this->controllerWith($this->rightsGranting('publishWooBatch'))->open();

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame('openInspection', $response->getData()['right']);
		$this->assertStringContainsString('openInspection', $response->getData()['message']);
		$this->assertSame([], $store->saved);

	}//end testAUserWithoutTheRightGets403()
}//end class
