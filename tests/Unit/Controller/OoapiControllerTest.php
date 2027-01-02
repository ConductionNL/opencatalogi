<?php

/**
 * Unit tests for OoapiController.
 *
 * Covers the OOAPI-008 consumer-credential auth gate (401 anonymous, 403
 * disallowed consumer, 200 authenticated+allowed), unknown/disabled catalog
 * 404s, register-not-configured 503, CORS preflight, and 404 propagation for
 * unresolved resources. OoapiService/CatalogiService are mocked; only the
 * controller's routing/auth/response-shaping logic is under test here.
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

use OCA\OpenCatalogi\Contract\OoapiPage;
use OCA\OpenCatalogi\Contract\OoapiScope;
use OCA\OpenCatalogi\Controller\OoapiController;
use OCA\OpenCatalogi\Service\CatalogiService;
use OCA\OpenCatalogi\Service\OoapiService;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for OoapiController.
 */
class OoapiControllerTest extends TestCase {

	private IRequest|MockObject $request;
	private OoapiService|MockObject $ooapiService;
	private CatalogiService|MockObject $catalogiService;
	private IUserSession|MockObject $userSession;
	private ContainerInterface|MockObject $container;
	private OoapiController $controller;

	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->ooapiService = $this->createMock(OoapiService::class);
		$this->catalogiService = $this->createMock(CatalogiService::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->container = $this->createMock(ContainerInterface::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->controller = new OoapiController(
			'opencatalogi',
			$this->request,
			$this->ooapiService,
			$this->catalogiService,
			$this->userSession,
			$l10n,
			$this->createMock(LoggerInterface::class),
			new OpenRegisterLookup($this->container, $this->createMock(IAppManager::class)),
			null
		);
	}

	/**
	 * Configure the user session to report an authenticated, allowed consumer.
	 */
	private function authenticateAsAllowedConsumer(string $uid = 'surf-consumer'): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$this->userSession->method('getUser')->willReturn($user);
		$this->ooapiService->method('isConsumerAllowed')->with($uid)->willReturn(true);

	}//end authenticateAsAllowedConsumer()

	public function testPreflightedCorsReturnsResponse(): void {
		$this->request->method('getHeader')->with('Origin')->willReturn('');
		$response = $this->controller->preflightedCors();
		$this->assertInstanceOf(Response::class, $response);
	}

	public function testCoursesAnonymousReturns401(): void {
		$this->userSession->method('getUser')->willReturn(null);

		$response = $this->controller->courses('hva-onderwijs');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(401, $response->getStatus());
	}

	public function testCoursesDisallowedConsumerReturns403(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('random-user');
		$this->userSession->method('getUser')->willReturn($user);
		$this->ooapiService->method('isConsumerAllowed')->with('random-user')->willReturn(false);

		$response = $this->controller->courses('hva-onderwijs');

		$this->assertSame(403, $response->getStatus());
	}

	public function testCoursesUnknownCatalogReturns404(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->with('nope')->willReturn(null);

		$response = $this->controller->courses('nope');

		$this->assertSame(404, $response->getStatus());
	}

	public function testCoursesDisabledCatalogReturns404(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => false]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(false);

		$response = $this->controller->courses('hva-onderwijs');

		$this->assertSame(404, $response->getStatus());
	}

	public function testCoursesReturns503WhenRegisterUnconfigured(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);

		$this->container->method('get')->willReturnCallback(
			static function (string $id) {
				if ($id === 'OCA\OpenRegister\Service\RegisterResolverService') {
					return new class {
						public function lookupId(\OCA\OpenRegister\Service\ConfigLookup $lookup): string {
							if (str_ends_with($lookup->configKey, '_register') === true) {
								$a = $lookup->appId;
								$k = $lookup->configKey;
								throw new \OCA\OpenRegister\Service\Resolver\Exception\MissingConfigException($a, $k);
							}

							return '0';
						}
					};
				}

				throw new \RuntimeException('unexpected container lookup: ' . $id);
			}
		);

		$response = $this->controller->courses('hva-onderwijs');

		$this->assertSame(503, $response->getStatus());
		$this->assertSame(
			['error' => 'register_not_configured', 'detail' => 'Resolver config key "ooapi_courses_register" is not set for app "opencatalogi" and no default was provided.'],
			$response->getData()
		);
	}

	public function testCoursesSuccessReturnsPaginatedEnvelope(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('3', '5');

		$this->request->method('getParam')->willReturnCallback(
			static fn ($key, $default = null) => match ($key) {
				'pageNumber' => 2,
				'pageSize' => 10,
				default => $default,
			}
		);

		$this->ooapiService->expects($this->once())
			->method('listCourses')
			->with($this->scopeOn(register: '3', schema: '5', catalog: ['id' => 'cat-1', 'hasOoapi' => true]), $this->pageOf(number: 2, size: 10))
			->willReturn(['items' => [['courseId' => 'c1']], 'pageNumber' => 2, 'pageSize' => 10, 'hasNext' => false]);

		$response = $this->controller->courses('hva-onderwijs');

		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertSame(2, $data['pageNumber']);
		$this->assertSame(10, $data['pageSize']);
		$this->assertFalse($data['hasNext']);
		$this->assertCount(1, $data['items']);
	}

	public function testCourseNotFoundReturns404(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('3', '5');
		$this->ooapiService->method('getResource')->willReturn(null);

		$response = $this->controller->course('hva-onderwijs', 'missing-id');

		$this->assertSame(404, $response->getStatus());
	}

	/**
	 * A course that was materialized by the sync is served as a 200 OOAPI course.
	 *
	 * @spec openspec/specs/ooapi-catalog-publication/spec.md#requirement-course-program-offering-resources-are-materialized-not-rendered-live-from-scholiq-ooapi-003
	 *
	 * @return void
	 */
	public function testAMaterializedCourseIsServedAsAnOoapiCourse(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('3', '5');
		$this->ooapiService->expects($this->once())
			->method('getResource')
			->with($this->scopeOn(register: '3', schema: '5', catalog: ['id' => 'cat-1', 'hasOoapi' => true]), 'course-1', 'courseId')
			->willReturn(['courseId' => 'course-1', 'code' => 'INF101']);

		$response = $this->controller->course('hva-onderwijs', 'course-1');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['courseId' => 'course-1', 'code' => 'INF101'], $response->getData());
	}

	/**
	 * Once the sync removed a course, its single read is a 404 with a message.
	 *
	 * @spec openspec/specs/ooapi-catalog-publication/spec.md#requirement-course-program-offering-resources-are-materialized-not-rendered-live-from-scholiq-ooapi-003
	 *
	 * @return void
	 */
	public function testARemovedCourseIsNotFoundWithAMessage(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('3', '5');
		$this->ooapiService->method('getResource')->willReturn(null);

		$response = $this->controller->course('hva-onderwijs', 'archived-course');

		$this->assertSame(404, $response->getStatus());
		$this->assertStringContainsString('Course not found', json_encode($response->getData()));
	}

	public function testOrganizationsReturnsEmptyListWhenCatalogHasNoOrganization(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('3', '5');
		$this->ooapiService->method('renderOrganization')->willReturn(null);

		$response = $this->controller->organizations('hva-onderwijs');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame([], $response->getData()['items']);
	}

	public function testCourseOfferingsFiltersToParentCourse(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('3', '5');
		$this->request->method('getParam')->willReturnCallback(static fn ($key, $default = null) => $default);

		$this->ooapiService->expects($this->once())
			->method('listOfferings')
			->with($this->scopeOn(register: '3', schema: '5'), $this->pageOf(number: 1, size: OoapiService::DEFAULT_PAGE_SIZE), 'course-1')
			->willReturn(['items' => [], 'pageNumber' => 1, 'pageSize' => OoapiService::DEFAULT_PAGE_SIZE, 'hasNext' => false]);

		$response = $this->controller->courseOfferings('hva-onderwijs', 'course-1');

		$this->assertSame(200, $response->getStatus());
	}

	public function testValidateAdminActionReturnsViolations(): void {
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1']);
		$this->wireResolvedRegisterConfiguration('3', '5');
		$this->ooapiService->method('validateCatalog')->willReturn([['id' => 'c1', 'missing' => ['name']]]);

		$response = $this->controller->validate('hva-onderwijs');

		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertFalse($data['valid']);
		$this->assertCount(1, $data['violations']);
	}

	public function testValidateReturns503WhenTheCoursesRegisterIsUnconfigured(): void {
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1']);
		$this->container->method('get')->willReturnCallback(
			static function (string $id) {
				if ($id === 'OCA\OpenRegister\Service\RegisterResolverService') {
					return new class {
						public function lookupId(\OCA\OpenRegister\Service\ConfigLookup $lookup): string {
							throw new \OCA\OpenRegister\Service\Resolver\Exception\MissingConfigException($lookup->appId, $lookup->configKey);
						}
					};
				}

				throw new \RuntimeException('unexpected container lookup: ' . $id);
			}
		);
		$this->ooapiService->expects($this->never())->method('validateCatalog');

		$response = $this->controller->validate('hva-onderwijs');

		$this->assertSame(503, $response->getStatus());
		$this->assertSame('register_not_configured', $response->getData()['error']);
	}

	/**
	 * Wire the container so ResolvesRegisterConfiguration resolves the given
	 * register/schema pair regardless of which config keys are requested.
	 */
	private function wireResolvedRegisterConfiguration(string $register, string $schema): void {
		$this->container->method('get')->willReturnCallback(
			static function (string $id) use ($register, $schema) {
				if ($id === 'OCA\OpenRegister\Service\RegisterResolverService') {
					return new class($register, $schema) {
						public function __construct(
							private string $register,
							private string $schema,
						) {
						}

						public function lookupId(\OCA\OpenRegister\Service\ConfigLookup $lookup): string {
							if (str_ends_with($lookup->configKey, '_register') === true) {
								return $this->register;
							}

							return $this->schema;
						}
					};
				}

				throw new \RuntimeException('unexpected container lookup: ' . $id);
			}
		);

	}//end wireResolvedRegisterConfiguration()

	/*
	 * ------------------------------------------------------------------
	 * programs / program / offering
	 *
	 * These three routed, publicly-reachable endpoints had no contract
	 * test of any kind (gate-25). They are the OOAPI "programme" and
	 * "offering" resources, and they read a DIFFERENT register/schema
	 * pair from the course endpoints — `ooapi_programs_*` and
	 * `ooapi_offerings_*` — so course coverage says nothing about them.
	 * ------------------------------------------------------------------
	 */

	public function testProgramsAnonymousReturns401(): void {
		$this->userSession->method('getUser')->willReturn(null);

		$response = $this->controller->programs('hva-onderwijs');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(401, $response->getStatus());

	}//end testProgramsAnonymousReturns401()

	public function testProgramsDisallowedConsumerReturns403(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('random-user');
		$this->userSession->method('getUser')->willReturn($user);
		$this->ooapiService->method('isConsumerAllowed')->with('random-user')->willReturn(false);

		$response = $this->controller->programs('hva-onderwijs');

		$this->assertSame(403, $response->getStatus());

	}//end testProgramsDisallowedConsumerReturns403()

	public function testProgramsUnknownCatalogReturns404(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->with('nope')->willReturn(null);

		$response = $this->controller->programs('nope');

		$this->assertSame(404, $response->getStatus());

	}//end testProgramsUnknownCatalogReturns404()

	public function testProgramsSuccessReturnsPaginatedEnvelope(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('7', '9');

		$this->request->method('getParam')->willReturnCallback(
			static fn ($key, $default = null) => match ($key) {
				'pageNumber' => 3,
				'pageSize' => 25,
				default => $default,
			}
		);

		// Asserts the PROGRAMS register/schema pair reaches the service —
		// a regression that swapped it for the courses pair would still
		// return 200 with a well-formed envelope, so the envelope alone
		// is not a sufficient assertion.
		$this->ooapiService->expects($this->once())
			->method('listPrograms')
			->with($this->scopeOn(register: '7', schema: '9'), $this->pageOf(number: 3, size: 25))
			->willReturn(
				[
					'items' => [['programId' => 'p1']],
					'pageNumber' => 3,
					'pageSize' => 25,
					'hasNext' => true,
				]
			);

		$response = $this->controller->programs('hva-onderwijs');

		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertSame(3, $data['pageNumber']);
		$this->assertSame(25, $data['pageSize']);
		$this->assertTrue($data['hasNext']);
		$this->assertCount(1, $data['items']);
		$this->assertSame('p1', $data['items'][0]['programId']);

	}//end testProgramsSuccessReturnsPaginatedEnvelope()

	public function testProgramAnonymousReturns401(): void {
		$this->userSession->method('getUser')->willReturn(null);

		$response = $this->controller->program('hva-onderwijs', 'p1');

		$this->assertSame(401, $response->getStatus());

	}//end testProgramAnonymousReturns401()

	public function testProgramNotFoundReturns404(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('7', '9');
		$this->ooapiService->method('getResource')->willReturn(null);

		$response = $this->controller->program('hva-onderwijs', 'missing-id');

		$this->assertSame(404, $response->getStatus());

	}//end testProgramNotFoundReturns404()

	public function testProgramResolvesByProgramIdField(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('7', '9');

		// The id FIELD is the contract here: OOAPI addresses a programme by
		// `programId`, not by the object's internal id, so a lookup against
		// the wrong field would 404 every real request.
		$this->ooapiService->expects($this->once())
			->method('getResource')
			->with($this->scopeOn(register: '7', schema: '9'), 'p1', 'programId')
			->willReturn(['programId' => 'p1', 'name' => 'Bachelor']);

		$response = $this->controller->program('hva-onderwijs', 'p1');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('p1', $response->getData()['programId']);

	}//end testProgramResolvesByProgramIdField()

	public function testOfferingAnonymousReturns401(): void {
		$this->userSession->method('getUser')->willReturn(null);

		$response = $this->controller->offering('hva-onderwijs', 'o1');

		$this->assertSame(401, $response->getStatus());

	}//end testOfferingAnonymousReturns401()

	public function testOfferingNotFoundReturns404(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('11', '13');
		$this->ooapiService->method('getResource')->willReturn(null);

		$response = $this->controller->offering('hva-onderwijs', 'missing-id');

		$this->assertSame(404, $response->getStatus());

	}//end testOfferingNotFoundReturns404()

	public function testOfferingResolvesByOfferingIdFieldOnItsOwnRegisterPair(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('11', '13');

		$this->ooapiService->expects($this->once())
			->method('getResource')
			->with($this->scopeOn(register: '11', schema: '13'), 'o1', 'offeringId')
			->willReturn(['offeringId' => 'o1', 'courseId' => 'c1']);

		$response = $this->controller->offering('hva-onderwijs', 'o1');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('o1', $response->getData()['offeringId']);
		// The parent-course reference is part of the OOAPI offering contract.
		$this->assertSame('c1', $response->getData()['courseId']);

	}//end testOfferingResolvesByOfferingIdFieldOnItsOwnRegisterPair()

	/**
	 * Every consumer endpoint, with its arguments and the config context it resolves.
	 *
	 * @return array<string, array{0: string, 1: array<int, string>, 2: string}>
	 */
	public static function consumerEndpoints(): array {
		return [
			'organizations' => ['organizations', ['hva'], 'organization'],
			'organization' => ['organization', ['hva', 'org-1'], 'organization'],
			'courses' => ['courses', ['hva'], 'ooapi_courses'],
			'course' => ['course', ['hva', 'c1'], 'ooapi_courses'],
			'programs' => ['programs', ['hva'], 'ooapi_programs'],
			'program' => ['program', ['hva', 'p1'], 'ooapi_programs'],
			'courseOfferings' => ['courseOfferings', ['hva', 'c1'], 'ooapi_offerings'],
			'offering' => ['offering', ['hva', 'o1'], 'ooapi_offerings'],
		];
	}

	/**
	 * @dataProvider consumerEndpoints
	 */
	public function testEveryConsumerEndpointRefusesAnAnonymousCaller(string $method, array $args, string $context): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->catalogiService->expects($this->never())->method('getCatalogBySlug');

		$this->assertSame(401, $this->controller->$method(...$args)->getStatus());
	}

	/**
	 * @dataProvider consumerEndpoints
	 */
	public function testEveryConsumerEndpointRefusesAnUnknownCatalogBeforeItsContext(string $method, array $args, string $context): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->with('hva')->willReturn(null);
		$this->container->expects($this->never())->method('get');

		$this->assertSame(404, $this->controller->$method(...$args)->getStatus());
	}

	/**
	 * @dataProvider consumerEndpoints
	 */
	public function testEveryConsumerEndpointResolvesItsOwnContext(string $method, array $args, string $context): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->request->method('getParam')->willReturnCallback(static fn ($key, $default = null) => $default);
		$envelope = ['items' => [], 'pageNumber' => 1, 'pageSize' => 25, 'hasNext' => false];
		$this->ooapiService->method('listCourses')->willReturn($envelope);
		$this->ooapiService->method('listPrograms')->willReturn($envelope);
		$this->ooapiService->method('listOfferings')->willReturn($envelope);
		$this->ooapiService->method('getResource')->willReturn(['id' => 'x']);
		$this->ooapiService->method('organizationById')->willReturn(['id' => 'x']);

		$keys = new \ArrayObject();
		$this->container->method('get')->willReturnCallback(
			static fn (string $id) => new class($keys) {
				public function __construct(
					private \ArrayObject $keys,
				) {
				}

				public function lookupId(\OCA\OpenRegister\Service\ConfigLookup $lookup): string {
					if (str_ends_with($lookup->configKey, '_register') === true) {
						$k = $lookup->configKey;
						$this->keys[] = $k;
						return '3';
					}

					$k = $lookup->configKey;
					$this->keys[] = $k;
					return '5';
				}
			}
		);

		$this->assertSame(200, $this->controller->$method(...$args)->getStatus());
		$this->assertSame([$context . '_register', $context . '_schema'], $keys->getArrayCopy());
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function singleResourceEndpoints(): array {
		return [
			'organization' => ['organization', 'organizationById', 'Organization not found'],
			'course' => ['course', 'getResource', 'Course not found'],
			'program' => ['program', 'getResource', 'Program not found'],
			'offering' => ['offering', 'getResource', 'Offering not found'],
		];
	}

	/**
	 * @dataProvider singleResourceEndpoints
	 */
	public function testSingleResourceEndpointsAnswerTheirOwnNotFound(string $method, string $serviceMethod, string $message): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('3', '5');
		$this->ooapiService->method($serviceMethod)->willReturn(null);

		$response = $this->controller->$method('hva', 'missing');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => $message], $response->getData());
	}

	public function testOrganizationRendersTheCatalogOrganizationById(): void {
		$this->authenticateAsAllowedConsumer();
		$catalog = ['id' => 'cat-1', 'hasOoapi' => true];
		$this->catalogiService->method('getCatalogBySlug')->willReturn($catalog);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('3', '5');
		$this->ooapiService->expects($this->once())
			->method('organizationById')
			->with($this->scopeOn(register: '3', schema: '5', catalog: $catalog), 'org-1')
			->willReturn(['organizationId' => 'org-1']);

		$response = $this->controller->organization('hva', 'org-1');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['organizationId' => 'org-1'], $response->getData());
	}

	public function testOrganizationsListsTheCatalogOrganization(): void {
		$this->authenticateAsAllowedConsumer();
		$catalog = ['id' => 'cat-1', 'hasOoapi' => true];
		$this->catalogiService->method('getCatalogBySlug')->willReturn($catalog);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('3', '5');
		$this->ooapiService->expects($this->once())
			->method('renderOrganization')
			->with($this->scopeOn(register: '3', schema: '5', catalog: $catalog))
			->willReturn(['organizationId' => 'org-1']);

		$response = $this->controller->organizations('hva');

		$this->assertSame(
			['pageNumber' => 1, 'pageSize' => 1, 'hasNext' => false, 'items' => [['organizationId' => 'org-1']]],
			$response->getData()
		);
	}

	public function testCourseResolvesByCourseIdField(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('3', '5');
		$this->ooapiService->expects($this->once())
			->method('getResource')
			->with($this->scopeOn(register: '3', schema: '5'), 'c1', 'courseId')
			->willReturn(['courseId' => 'c1']);

		$response = $this->controller->course('hva', 'c1');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['courseId' => 'c1'], $response->getData());
	}

	public function testAnUnexpectedFailureInsideTheCatalogContextAnswers500(): void {
		$this->authenticateAsAllowedConsumer();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'hasOoapi' => true]);
		$this->ooapiService->method('isOoapiEnabled')->willReturn(true);
		$this->wireResolvedRegisterConfiguration('3', '5');
		$this->ooapiService->method('getResource')->willThrowException(new \RuntimeException('boom'));

		$response = $this->controller->course('hva', 'c1');

		$this->assertSame(500, $response->getStatus());
	}

	/**
	 * Matches an OoapiScope on the given register/schema pair and, when given, catalog.
	 *
	 * @param string $register The register id.
	 * @param string $schema The schema id.
	 * @param array<string, mixed>|null $catalog The catalog, or null for any.
	 *
	 * @return \PHPUnit\Framework\Constraint\Callback<OoapiScope> The constraint.
	 */
	private function scopeOn(string $register, string $schema, ?array $catalog = null): \PHPUnit\Framework\Constraint\Callback {
		return $this->callback(
			static fn (OoapiScope $scope): bool => $scope->register === $register
				&& $scope->schema === $schema
				&& ($catalog === null || $scope->catalog === $catalog)
		);
	}

	/**
	 * Matches an OoapiPage with the given number and size and no filter.
	 *
	 * @param int $number The page number.
	 * @param int $size The page size.
	 *
	 * @return \PHPUnit\Framework\Constraint\Callback<OoapiPage> The constraint.
	 */
	private function pageOf(int $number, int $size): \PHPUnit\Framework\Constraint\Callback {
		return $this->callback(
			static fn (OoapiPage $page): bool => $page->number === $number && $page->size === $size && $page->filter === []
		);
	}
}
