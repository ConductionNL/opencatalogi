<?php

/**
 * Unit tests for WooRequestController.
 *
 * These assert on the RESPONSE, because a refusal that reads as success in a
 * browser is the failure that matters here. A second extension refused inside the
 * service and then answered 200 would pass every service test.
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

use OCA\OpenCatalogi\Controller\RequestRecords;
use OCA\OpenCatalogi\Controller\WooRequestController;
use OCA\OpenCatalogi\Middleware\HandoverMiddleware;
use OCA\OpenCatalogi\Service\Handover\HandoverState;
use OCA\OpenCatalogi\Service\Disclosure\DossiqRequestForward;
use OCA\OpenCatalogi\Service\Disclosure\StatutoryTerm;
use OCA\OpenCatalogi\Service\Disclosure\TermEngineUnavailableException;
use OCA\OpenCatalogi\Service\Disclosure\TermRefusedException;
use OCA\OpenCatalogi\Service\Disclosure\WooRequestService;
use OCA\OpenCatalogi\Service\Disclosure\WooRequestStore;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use OCA\OpenCatalogi\Tests\Support\LegacyObjectArgs;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use Psr\Log\LoggerInterface;

/**
 * A duck-typed fake of the consumed OpenRegister ObjectService.
 */
class WooRequestFakeObjectService {

	/** @var array<string, array<string, mixed>> */
	public array $objects = [];

	public int $counter = 0;

	public function find(string $id, mixed ...$rest): array {
		$rest = LegacyObjectArgs::flatten(args: $rest);
		if (isset($this->objects[$id]) === false) {
			throw new \RuntimeException('not found');
		}

		return $this->objects[$id];
	}//end find()

	public function saveObject(
		array $object,
		ObjectSaveOptions $options = new ObjectSaveOptions(),
		bool $_rbac = true,
		bool $_multitenancy = true
	): array {
		$extend = $options->extend ?? [];
		$register = $options->target->register;
		$schema = $options->target->schema;
		$uuid = $options->uuid;
		$_unowned = $options->actor->unowned ?? false;
		$id = (string)($uuid ?? '');
		if ($id === '') {
			$id = (string)($object['id'] ?? '');
		}

		if ($id === '') {
			$this->counter++;
			$id = 'req-' . $this->counter;
		}

		$object['id'] = $id;
		$this->objects[$id] = $object;

		return $object;
	}//end saveObject()

	public function searchObjectsPaginated(array $query, bool $_rbac = true, bool $_multitenancy = true): array {
		return ['results' => array_values($this->objects)];
	}//end searchObjectsPaginated()
}//end class

/**
 * Unit tests for WooRequestController.
 */
class WooRequestControllerTest extends TestCase {

	private IRequest|MockObject $request;
	private StatutoryTerm|MockObject $terms;
	private WooRequestFakeObjectService $objects;
	private WooRequestController $controller;

	/**
	 * Build the controller over a faked register and a mocked term adapter.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->objects = new WooRequestFakeObjectService();

		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn('42');

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id) use ($config) {
				if ($id === 'OCA\OpenRegister\Service\ObjectService') {
					return $this->objects;
				}

				if ($id === IAppConfig::class) {
					return $config;
				}

				throw new \RuntimeException('not bound: ' . $id);
			}
		);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		// onlyMethods against the real class: a double that could invent a
		// method the real adapter lacks would let a green test cover a call
		// that 500s in production.
		$this->terms = $this->getMockBuilder(StatutoryTerm::class)
			->disableOriginalConstructor()
			->onlyMethods(['arm', 'extendOnce', 'pause', 'resume', 'describe'])
			->getMock();

		$this->controller = new WooRequestController(
			'opencatalogi',
			$this->request,
			$l10n,
			$userSession,
			new RequestRecords(new WooRequestService(), new WooRequestStore($config, new \OCA\OpenCatalogi\Service\OpenRegisterLookup($container, $this->appManager(installed: true)))),
			$this->terms
		);

	}//end setUp()

	/**
	 * An app manager that answers whether OpenRegister is installed.
	 *
	 * @param bool $installed What it answers.
	 *
	 * @return IAppManager The app manager.
	 */
	private function appManager(bool $installed): IAppManager {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isInstalled')->willReturn($installed);

		return $appManager;
	}//end appManager()

	/**
	 * Make the request answer the given parameters.
	 *
	 * @param array<string, mixed> $params The parameters.
	 *
	 * @return void
	 */
	private function params(array $params): void {
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => ($params[$key] ?? $default)
		);

	}//end params()

	/**
	 * Put a request in the register.
	 *
	 * @param array<string, mixed> $overrides Properties to set.
	 *
	 * @return string The request id.
	 */
	private function storedRequest(array $overrides = []): string {
		$record = array_merge(
			[
				'id' => 'req-1',
				'reference' => 'WOO-2026-ABCDEF',
				'receivedAt' => '2026-03-02T09:00:00+00:00',
				'requestedInformation' => 'Everything.',
				'status' => 'in_progress',
				'termTimer' => 'timer-1',
				'extensionCount' => 0,
			],
			$overrides
		);
		$this->objects->objects['req-1'] = $record;

		return 'req-1';
	}//end storedRequest()

	/**
	 * Intake stores the request, arms the term, and answers with the clock.
	 *
	 * @return void
	 */
	public function testIntakeAnswersWithTheReferenceAndTheDueDate(): void {
		$this->params(['requestedInformation' => 'Every email about the bridge.', 'channel' => 'web']);
		$this->terms->method('arm')->willReturn(
			[
				'timer' => 'timer-1',
				'dueAt' => '2026-03-30T09:00:00+00:00',
				'state' => 'armed',
				'extensionCount' => 0,
				'extensionMax' => 1,
				'extendable' => true,
			]
		);

		$response = $this->controller->receive();
		$data = $response->getData();

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertMatchesRegularExpression('/^WOO-2026-[0-9A-F]{6}$/', $data['receipt']['reference']);
		$this->assertSame('2026-03-30T09:00:00+00:00', $data['receipt']['dueAt']);
		$this->assertTrue($data['receipt']['termArmed']);
		$this->assertSame('timer-1', $data['request']['termTimer']);

	}//end testIntakeAnswersWithTheReferenceAndTheDueDate()

	/**
	 * A request that asks for nothing is refused with 400.
	 *
	 * @return void
	 */
	public function testIntakeRefusesARequestForNothing(): void {
		$this->params(['requestedInformation' => '']);

		$response = $this->controller->receive();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('request-refused', $response->getData()['error']);

	}//end testIntakeRefusesARequestForNothing()

	/**
	 * When the engine is unavailable the request is still stored, and the
	 * response says the term was NOT armed rather than quoting a date nobody
	 * computed.
	 *
	 * @return void
	 */
	public function testIntakeIsHonestWhenTheTermCouldNotBeArmed(): void {
		$this->params(['requestedInformation' => 'Everything.']);
		$this->terms->method('arm')->willThrowException(new TermEngineUnavailableException('no engine'));

		$response = $this->controller->receive();
		$data = $response->getData();

		$this->assertSame(Http::STATUS_ACCEPTED, $response->getStatus());
		$this->assertSame('term-not-armed', $data['error']);
		$this->assertFalse($data['receipt']['termArmed']);
		$this->assertNull($data['receipt']['dueAt']);
		$this->assertCount(1, $this->objects->objects, 'A request that arrived has arrived, and is stored.');

	}//end testIntakeIsHonestWhenTheTermCouldNotBeArmed()

	/**
	 * The first extension is granted and recorded on the request.
	 *
	 * @return void
	 */
	public function testTheFirstExtensionIsGranted(): void {
		$this->storedRequest();
		$this->params(['rationale' => 'The set is large.']);
		$this->terms->method('extendOnce')->willReturn(
			[
				'timer' => 'timer-1',
				'dueAt' => '2026-04-13T09:00:00+00:00',
				'state' => 'armed',
				'extensionCount' => 1,
				'extensionMax' => 1,
				'extendable' => false,
			]
		);

		$response = $this->controller->extend(requestId: 'req-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(1, $response->getData()['request']['extensionCount']);
		$this->assertSame('The set is large.', $response->getData()['request']['extensionReason']);

	}//end testTheFirstExtensionIsGranted()

	/**
	 * 🔴 A refused SECOND extension answers 409, not 200.
	 *
	 * @return void
	 */
	public function testARefusedSecondExtensionAnswers409(): void {
		$this->storedRequest(['extensionCount' => 1]);
		$this->params(['rationale' => 'Still large.']);
		$this->terms->method('extendOnce')->willThrowException(
			new TermRefusedException("Timer 'timer-1' has reached its extension bound of 1.")
		);

		$response = $this->controller->extend(requestId: 'req-1');

		$this->assertSame(
			Http::STATUS_CONFLICT,
			$response->getStatus(),
			'A refusal must not answer 200. This controller extends Controller, not OCSController, for exactly this reason.'
		);
		$this->assertSame('extension-refused', $response->getData()['error']);
		$this->assertStringContainsString('extension bound of 1', $response->getData()['message']);
		$this->assertSame(1, $this->objects->objects['req-1']['extensionCount'], 'The stored request must be untouched.');

	}//end testARefusedSecondExtensionAnswers409()

	/**
	 * An extension with no rationale is refused with 400.
	 *
	 * @return void
	 */
	public function testAnExtensionWithoutARationaleIsRefused(): void {
		$this->storedRequest();
		$this->params(['rationale' => '   ']);

		$response = $this->controller->extend(requestId: 'req-1');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('rationale-required', $response->getData()['error']);

	}//end testAnExtensionWithoutARationaleIsRefused()

	/**
	 * A request with no term cannot be extended, and says so with 409.
	 *
	 * @return void
	 */
	public function testARequestWithNoTermCannotBeExtended(): void {
		$this->storedRequest(['termTimer' => '']);
		$this->params(['rationale' => 'Why not.']);

		$response = $this->controller->extend(requestId: 'req-1');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('no-term', $response->getData()['error']);

	}//end testARequestWithNoTermCannotBeExtended()

	/**
	 * A pause suspends the term and moves the request to awaiting clarification.
	 *
	 * @return void
	 */
	public function testAPauseSuspendsTheTermAndMovesTheRequest(): void {
		$this->storedRequest(['dueAt' => '2026-03-30T09:00:00+00:00']);
		$this->params(['reason' => 'The request is too general.']);
		$this->terms->method('pause')->willReturn(
			[
				'timer' => 'timer-1',
				'dueAt' => null,
				'state' => 'suspended',
				'extensionCount' => 0,
				'extensionMax' => 1,
				'extendable' => true,
			]
		);

		$response = $this->controller->pause(requestId: 'req-1');
		$stored = $this->objects->objects['req-1'];

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('awaiting_clarification', $stored['status']);
		$this->assertSame('suspended', $response->getData()['term']['state']);
		$this->assertArrayNotHasKey(
			'dueAt',
			$stored,
			'A suspended term has no due moment, and null must not be written into a date-time property.'
		);

	}//end testAPauseSuspendsTheTermAndMovesTheRequest()

	/**
	 * A pause with no reason is refused with 400.
	 *
	 * @return void
	 */
	public function testAPauseWithoutAReasonIsRefused(): void {
		$this->storedRequest();
		$this->params(['reason' => '']);

		$response = $this->controller->pause(requestId: 'req-1');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('reason-required', $response->getData()['error']);

	}//end testAPauseWithoutAReasonIsRefused()

	/**
	 * A resume puts the request back to work.
	 *
	 * @return void
	 */
	public function testAResumePutsTheRequestBackToWork(): void {
		$this->storedRequest(['status' => 'awaiting_clarification']);
		$this->params(['reason' => 'The requester answered.']);
		$this->terms->method('resume')->willReturn(
			[
				'timer' => 'timer-1',
				'dueAt' => '2026-04-02T09:00:00+00:00',
				'state' => 'armed',
				'extensionCount' => 0,
				'extensionMax' => 1,
				'extendable' => true,
			]
		);

		$response = $this->controller->resume(requestId: 'req-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('in_progress', $this->objects->objects['req-1']['status']);
		$this->assertSame('2026-04-02T09:00:00+00:00', $this->objects->objects['req-1']['dueAt']);

	}//end testAResumePutsTheRequestBackToWork()

	/**
	 * A resume the engine refuses answers 409.
	 *
	 * @return void
	 */
	public function testARefusedResumeAnswers409(): void {
		$this->storedRequest();
		$this->params(['reason' => 'Nothing to resume.']);
		$this->terms->method('resume')->willThrowException(new TermRefusedException('its state is not suspended'));

		$response = $this->controller->resume(requestId: 'req-1');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());

	}//end testARefusedResumeAnswers409()

	/**
	 * A batch is attached to the request, and nothing is written to the batch.
	 *
	 * @return void
	 */
	public function testABatchIsAttachedToTheRequest(): void {
		$this->storedRequest(['status' => 'received']);
		$this->params(['batch' => 'batch-7']);

		$response = $this->controller->attachBatch(requestId: 'req-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('batch-7', $this->objects->objects['req-1']['batch']);
		$this->assertSame('in_progress', $this->objects->objects['req-1']['status']);

	}//end testABatchIsAttachedToTheRequest()

	/**
	 * An unknown request answers 404.
	 *
	 * @return void
	 */
	public function testAnUnknownRequestAnswers404(): void {
		$this->params(['rationale' => 'Why not.']);

		$response = $this->controller->extend(requestId: 'nope');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());

	}//end testAnUnknownRequestAnswers404()

	/**
	 * The report counts the stored requests.
	 *
	 * @return void
	 */
	public function testTheTermsReportReadsTheStoredRequests(): void {
		$this->storedRequest(['dueAt' => '2026-03-30T09:00:00+00:00', 'decidedAt' => '2026-03-20T09:00:00+00:00', 'status' => 'decided']);
		$this->params([]);

		$response = $this->controller->termsReport();
		$data = $response->getData();

		$this->assertSame(1, $data['total']);
		$this->assertSame(1, $data['counts']['met']);
		$this->assertSame(1.0, $data['metShare']);

	}//end testTheTermsReportReadsTheStoredRequests()
	/**
	 * Build a controller variant, over the same faked register.
	 *
	 * @param bool $signedIn Whether a user is signed in.
	 * @param string $configured What the register and schema keys answer.
	 * @param WooRequestStore|null $store A store double, or null for the real store.
	 *
	 * @return WooRequestController The controller.
	 */
	private function buildController(
		bool $signedIn = true,
		string $configured = '42',
		?WooRequestStore $store = null,
	): WooRequestController {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn($configured);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id) use ($config) {
				if ($id === 'OCA\OpenRegister\Service\ObjectService') {
					return $this->objects;
				}

				if ($id === IAppConfig::class) {
					return $config;
				}

				throw new \RuntimeException('not bound: ' . $id);
			}
		);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$userSession = $this->createMock(IUserSession::class);
		if ($signedIn === true) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('alice');
			$userSession->method('getUser')->willReturn($user);
		} else {
			$userSession->method('getUser')->willReturn(null);
		}

		if ($store === null) {
			$store = new WooRequestStore($config, new \OCA\OpenCatalogi\Service\OpenRegisterLookup($container, $this->appManager(installed: true)));
		}

		return new WooRequestController(
			'opencatalogi',
			$this->request,
			$l10n,
			$userSession,
			new RequestRecords(new WooRequestService(), $store),
			$this->terms
		);

	}//end buildController()

	/**
	 * A store double over the real class, so it cannot answer a method the real
	 * store lacks.
	 *
	 * @return WooRequestStore|MockObject The double.
	 */
	private function storeDouble(): WooRequestStore|MockObject {
		return $this->getMockBuilder(WooRequestStore::class)
			->disableOriginalConstructor()
			->onlyMethods(['save', 'find', 'all'])
			->getMock();

	}//end storeDouble()

	/**
	 * Intake without a session is 401, not an anonymous request nobody can
	 * answer.
	 *
	 * @return void
	 */
	public function testIntakeWithoutASessionIs401(): void {
		$controller = $this->buildController(signedIn: false);
		$this->params(['requestedInformation' => 'Everything.']);

		$response = $controller->receive();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());

	}//end testIntakeWithoutASessionIs401()

	/**
	 * An unconfigured register names the missing key rather than reporting a
	 * request that was never stored.
	 *
	 * @return void
	 */
	public function testIntakeOnAnUnconfiguredRegisterNamesTheMissingKey(): void {
		$controller = $this->buildController(configured: '');
		$this->params(['requestedInformation' => 'Everything.']);

		$response = $controller->receive();
		$data = $response->getData();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('register_not_configured', $data['error']);
		$this->assertStringContainsString('woo_request_schema', $data['detail']);

	}//end testIntakeOnAnUnconfiguredRegisterNamesTheMissingKey()

	/**
	 * A register that accepts the request and then refuses the term write is
	 * reported, not answered 201 over a request with no term on it.
	 *
	 * @return void
	 */
	public function testIntakeReportsARegisterThatFailsOnTheSecondWrite(): void {
		$store = $this->storeDouble();
		$calls = 0;
		$store->method('save')->willReturnCallback(
			static function (array $record, string $uuid = '') use (&$calls): array {
				$calls++;
				if ($calls > 1) {
					throw new \RuntimeException('the register went away');
				}

				$record['id'] = 'req-1';

				return $record;
			}
		);
		$controller = $this->buildController(store: $store);
		$this->params(['requestedInformation' => 'Everything.']);
		$this->terms->method('arm')->willReturn(
			['timer' => 'timer-1', 'dueAt' => '2026-03-30T09:00:00+00:00', 'state' => 'armed', 'extensionCount' => 0, 'extensionMax' => 1, 'extendable' => true]
		);

		$response = $controller->receive();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('register_not_configured', $response->getData()['error']);

	}//end testIntakeReportsARegisterThatFailsOnTheSecondWrite()

	/**
	 * A report that cannot read the requests says so, rather than reporting
	 * zero terms missed.
	 *
	 * @return void
	 */
	public function testTheReportRefusesRatherThanReportingAnEmptyBacklog(): void {
		$controller = $this->buildController(configured: '');

		$response = $controller->termsReport();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('register_not_configured', $response->getData()['error']);

	}//end testTheReportRefusesRatherThanReportingAnEmptyBacklog()

	/**
	 * Reading a request back quotes the term as the engine reports it now.
	 *
	 * @return void
	 */
	public function testAReadQuotesTheTermTheEngineReportsNow(): void {
		$this->storedRequest(['dueAt' => '2026-03-30T09:00:00+00:00']);
		$this->terms->method('describe')->willReturn(
			['timer' => 'timer-1', 'dueAt' => '2026-04-13T09:00:00+00:00', 'state' => 'running', 'extensionCount' => 1, 'extensionMax' => 1, 'extendable' => false]
		);

		$response = $this->controller->show(requestId: 'req-1');
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('WOO-2026-ABCDEF', $data['request']['reference']);
		$this->assertSame('2026-04-13T09:00:00+00:00', $data['term']['dueAt']);
		$this->assertSame('running', $data['term']['state']);
		$this->assertArrayHasKey('receipt', $data);

	}//end testAReadQuotesTheTermTheEngineReportsNow()

	/**
	 * A request with no term reads back with no term, rather than a term of
	 * zeroes.
	 *
	 * @return void
	 */
	public function testARequestWithNoTermReadsBackWithNoTerm(): void {
		$this->storedRequest(['termTimer' => '']);

		$data = $this->controller->show(requestId: 'req-1')->getData();

		$this->assertNull($data['term']);

	}//end testARequestWithNoTermReadsBackWithNoTerm()

	/**
	 * When the engine cannot answer, the read says there is no term to quote
	 * rather than quoting a stale one.
	 *
	 * @return void
	 */
	public function testAReadIsHonestWhenTheEngineCannotAnswer(): void {
		$this->storedRequest();
		$this->terms->method('describe')->willThrowException(new TermEngineUnavailableException('no engine'));

		$data = $this->controller->show(requestId: 'req-1')->getData();

		$this->assertNull($data['term']);

	}//end testAReadIsHonestWhenTheEngineCannotAnswer()

	/**
	 * A read on an unconfigured register names the key instead of answering
	 * 404, because the request may well exist.
	 *
	 * @return void
	 */
	public function testAReadOnAnUnconfiguredRegisterNamesTheKey(): void {
		$controller = $this->buildController(configured: '');

		$response = $controller->show(requestId: 'req-1');

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('register_not_configured', $response->getData()['error']);

	}//end testAReadOnAnUnconfiguredRegisterNamesTheKey()

	/**
	 * An extension the engine cannot reach is 503, told apart from the 409 a
	 * refused second extension gets.
	 *
	 * @return void
	 */
	public function testAnExtensionWithoutAnEngineIs503NotARefusal(): void {
		$this->storedRequest();
		$this->params(['rationale' => 'Third parties were heard.']);
		$this->terms->method('extendOnce')->willThrowException(new TermEngineUnavailableException('no engine'));

		$response = $this->controller->extend(requestId: 'req-1');

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('term-engine-unavailable', $response->getData()['error']);

	}//end testAnExtensionWithoutAnEngineIs503NotARefusal()

	/**
	 * Without a session the extension is recorded against no actor rather than
	 * a guessed one.
	 *
	 * @return void
	 */
	public function testAnExtensionWithoutASessionRecordsNoActor(): void {
		$controller = $this->buildController(signedIn: false);
		$this->storedRequest();
		$this->params(['rationale' => 'Third parties were heard.']);
		$this->terms->expects($this->once())
			->method('extendOnce')
			->with('timer-1', 'Third parties were heard.', '')
			->willReturn(
				['timer' => 'timer-1', 'dueAt' => '2026-04-13T09:00:00+00:00', 'state' => 'running', 'extensionCount' => 1, 'extensionMax' => 1, 'extendable' => false]
			);

		$response = $controller->extend(requestId: 'req-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());

	}//end testAnExtensionWithoutASessionRecordsNoActor()

	/**
	 * A batch of nothing is refused with 400.
	 *
	 * @return void
	 */
	public function testAnEmptyBatchIsRefusedWith400(): void {
		$this->storedRequest();
		$this->params(['batch' => '']);

		$response = $this->controller->attachBatch(requestId: 'req-1');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('batch-refused', $response->getData()['error']);

	}//end testAnEmptyBatchIsRefusedWith400()

	/**
	 * A batch cannot be attached to a request that is not there.
	 *
	 * @return void
	 */
	public function testABatchOnAnUnknownRequestAnswers404(): void {
		$this->params(['batch' => 'batch-7']);

		$response = $this->controller->attachBatch(requestId: 'nope');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame('unknown-request', $response->getData()['error']);

	}//end testABatchOnAnUnknownRequestAnswers404()

	/**
	 * A register that refuses the write is reported rather than answered 200
	 * over a request that was not stored.
	 *
	 * @return void
	 */
	public function testAWriteTheRegisterRefusesIsReported(): void {
		$store = $this->storeDouble();
		$store->method('find')->willReturn(
			['id' => 'req-1', 'reference' => 'WOO-2026-ABCDEF', 'status' => 'received', 'termTimer' => 'timer-1', 'extensionCount' => 0]
		);
		$store->method('save')->willThrowException(new \RuntimeException('the register went away'));
		$controller = $this->buildController(store: $store);
		$this->params(['batch' => 'batch-7']);

		$response = $controller->attachBatch(requestId: 'req-1');

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('register_not_configured', $response->getData()['error']);

	}//end testAWriteTheRegisterRefusesIsReported()

	/**
	 * A pause on a request that is not there answers 404.
	 *
	 * @return void
	 */
	public function testAPauseOnAnUnknownRequestAnswers404(): void {
		$this->params(['reason' => 'The question is unclear.']);

		$response = $this->controller->pause(requestId: 'nope');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());

	}//end testAPauseOnAnUnknownRequestAnswers404()

	/**
	 * A request with no term has nothing to pause, and says so with 409.
	 *
	 * @return void
	 */
	public function testARequestWithNoTermCannotBePaused(): void {
		$this->storedRequest(['termTimer' => '']);
		$this->params(['reason' => 'The question is unclear.']);

		$response = $this->controller->pause(requestId: 'req-1');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('no-term', $response->getData()['error']);

	}//end testARequestWithNoTermCannotBePaused()

	/**
	 * A pause the engine cannot reach is 503, told apart from a refusal.
	 *
	 * @return void
	 */
	public function testAPauseWithoutAnEngineIs503(): void {
		$this->storedRequest();
		$this->params(['reason' => 'The question is unclear.']);
		$this->terms->method('pause')->willThrowException(new TermEngineUnavailableException('no engine'));

		$response = $this->controller->pause(requestId: 'req-1');

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('term-engine-unavailable', $response->getData()['error']);

	}//end testAPauseWithoutAnEngineIs503()

	/**
	 * While dossiq is installed an officer's request goes there with origin
	 * opencatalogi; nothing is stored or armed here, and the outcome sets the status.
	 *
	 * @return void
	 */
	public function testReceiveForwardsToDossiqAndMintsNothing(): void {
		$this->params(['requestedInformation' => 'Alle adviezen', 'requesterName' => 'J. de Vries']);
		$this->terms->expects(self::never())->method('arm');
		$store = $this->storeDouble();
		$store->expects(self::never())->method('save');

		$cases = ['armed' => Http::STATUS_CREATED, 'not-armed' => Http::STATUS_ACCEPTED, 'refused' => Http::STATUS_BAD_REQUEST, 'unavailable' => Http::STATUS_SERVICE_UNAVAILABLE, 'odd' => Http::STATUS_SERVICE_UNAVAILABLE];
		foreach ($cases as $outcome => $status) {
			$seen = [];
			$answer = ['outcome' => $outcome, 'requestId' => 'c1', 'reference' => 'WOO-1', 'dueAt' => '2026-12-28', 'message' => 'm', 'caseUrl' => 'u'];
			$intake = new class($seen, $answer) {
				/**
				 * Constructor.
				 *
				 * @param array $seen   Receives the named arguments.
				 * @param array $answer The answer.
				 */
				public function __construct(private array &$seen, private array $answer) {
				}

				/**
				 * Records the named arguments.
				 *
				 * @param array  $answers    Answers.
				 * @param string $receivedAt Moment.
				 * @param string $origin     Origin.
				 *
				 * @return array
				 */
				public function receive(array $answers, string $receivedAt = '', string $origin = 'portal-form'): array {
					$this->seen = ['answers' => $answers, 'receivedAt' => $receivedAt, 'origin' => $origin];
					return $this->answer;
				}
			};
			$apps = $this->createMock(IAppManager::class);
			$apps->method('isEnabledForAnyone')->willReturn(true);
			$container = $this->createMock(ContainerInterface::class);
			$container->method('get')->willReturn($intake);
			$forward = new DossiqRequestForward(
				appManager: $apps,
				container: $container,
				logger: $this->createMock(originalClassName: LoggerInterface::class)
			);

			$controller = new WooRequestController(
				'opencatalogi',
				$this->request,
				$this->createMock(IL10N::class),
				$this->signedInSession(),
				new RequestRecords(new WooRequestService(), $store, $forward),
				$this->terms
			);
			$response = $controller->receive();

			$this->assertSame($status, $response->getStatus(), $outcome);
			$this->assertSame($answer, $response->getData(), $outcome);
			$this->assertSame('opencatalogi', $seen['origin'], $outcome);
			$this->assertSame('', $seen['receivedAt'], $outcome);
			$this->assertSame('Alle adviezen', $seen['answers']['requestedInformation'], $outcome);
		}
	}//end testReceiveForwardsToDossiqAndMintsNothing()

	/**
	 * Call a route the way Nextcloud's dispatcher does: the hand-over middleware first.
	 *
	 * @param HandoverState $state The hand-over state.
	 * @param string $method The route method.
	 * @param array<string, mixed> $args Its arguments.
	 *
	 * @return \OCP\AppFramework\Http\Response The answer.
	 */
	private function dispatch(HandoverState $state, string $method, array $args = []): \OCP\AppFramework\Http\Response {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$middleware = new HandoverMiddleware(state: $state, l10n: $l10n);
		try {
			$middleware->beforeController($this->controller, $method);
			return $this->controller->{$method}(...$args);
		} catch (\Exception $e) {
			return $middleware->afterException($this->controller, $method, $e);
		}
	}//end dispatch()

	/**
	 * The hand-over state with dossiq installed or not, and the requests read-only or not.
	 *
	 * @param bool $dossiq Whether dossiq is installed.
	 * @param bool $readOnly Whether the requests are read-only here.
	 *
	 * @return HandoverState
	 */
	private function handover(bool $dossiq, bool $readOnly): HandoverState {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->with('dossiq')->willReturn($dossiq);
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($key === 'woo_requests_read_only' && $readOnly === true ? '1' : $default)
		);

		return new HandoverState(config: $config, appManager: $apps);
	}//end handover()

	/**
	 * The seven request routes with their arguments.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function everyRoute(): array {
		return [
			'receive' => [],
			'termsReport' => [],
			'show' => ['requestId' => 'req-1'],
			'extend' => ['requestId' => 'req-1'],
			'pause' => ['requestId' => 'req-1'],
			'resume' => ['requestId' => 'req-1'],
			'attachBatch' => ['requestId' => 'req-1'],
		];
	}//end everyRoute()

	/**
	 * Without dossiq every request route answers 404, stores nothing and touches no term (REQ-WHD-005).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-request-intake-hands-over-to-dossiq/tasks.md#task-5.1
	 */
	public function testEveryRequestRouteIs404WithoutDossiq(): void {
		$this->params(['rationale' => 'r', 'reason' => 'r', 'batch' => 'b-1', 'requestedInformation' => 'x']);
		$this->storedRequest(['status' => 'received']);
		$this->terms->expects(self::never())->method(self::anything());
		$state = $this->handover(dossiq: false, readOnly: false);

		foreach (self::everyRoute() as $route => $args) {
			$response = $this->dispatch(state: $state, method: $route, args: $args);
			$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus(), $route);
			$this->assertSame(
				['error' => 'dossiq-not-installed', 'message' => 'Woo requests are handled by dossiq, which is not installed.'],
				$response->getData(),
				$route
			);
		}

		$this->assertSame(['req-1'], array_keys($this->objects->objects));
		$this->assertSame('received', $this->objects->objects['req-1']['status']);
	}//end testEveryRequestRouteIs404WithoutDossiq()

	/**
	 * Read-only, the four change routes answer 410 naming dossiq; reading still works (REQ-WHD-004).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-request-intake-hands-over-to-dossiq/tasks.md#task-4.1
	 */
	public function testWriteRoutesAnswer410WhenReadOnly(): void {
		$this->params(['rationale' => 'r', 'reason' => 'r', 'batch' => 'b-1']);
		$this->storedRequest();
		$this->terms->expects(self::never())->method('extendOnce');
		$this->terms->expects(self::never())->method('pause');
		$this->terms->expects(self::never())->method('resume');
		$state = $this->handover(dossiq: true, readOnly: true);

		foreach (WooRequestController::WRITE_ROUTES as $route) {
			$response = $this->dispatch(state: $state, method: $route, args: ['requestId' => 'req-1']);
			$this->assertSame(Http::STATUS_GONE, $response->getStatus(), $route);
			$this->assertSame(
				['error' => 'handled-by-dossiq', 'message' => 'This Woo request has moved to dossiq and can no longer be changed here.'],
				$response->getData(),
				$route
			);
		}

		$this->assertSame(Http::STATUS_OK, $this->dispatch(state: $state, method: 'show', args: ['requestId' => 'req-1'])->getStatus());
		$this->assertSame(Http::STATUS_OK, $this->dispatch(state: $state, method: 'termsReport')->getStatus());
		$this->assertArrayNotHasKey('batch', $this->objects->objects['req-1']);
	}//end testWriteRoutesAnswer410WhenReadOnly()

	/**
	 * With dossiq and requests still writable, the routes run as before; another controller is never stopped.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-request-intake-hands-over-to-dossiq/tasks.md#task-4.1
	 */
	public function testTheMiddlewareLetsWritableRequestsAndOtherControllersThrough(): void {
		$this->storedRequest();
		$this->params(['batch' => 'b-1']);
		$state = $this->handover(dossiq: true, readOnly: false);

		$this->assertSame(Http::STATUS_OK, $this->dispatch(state: $state, method: 'attachBatch', args: ['requestId' => 'req-1'])->getStatus());

		$l10n = $this->createMock(IL10N::class);
		$middleware = new HandoverMiddleware(state: $this->handover(dossiq: false, readOnly: true), l10n: $l10n);
		$middleware->beforeController(new \stdClass(), 'extend');
		$this->assertSame(['extend', 'pause', 'resume', 'attachBatch'], WooRequestController::WRITE_ROUTES);

		$other = new \RuntimeException('something else');
		$this->expectExceptionObject($other);
		$middleware->afterException($this->controller, 'show', $other);
	}//end testTheMiddlewareLetsWritableRequestsAndOtherControllersThrough()

	/**
	 * A session as alice.
	 *
	 * @return IUserSession
	 */
	private function signedInSession(): IUserSession {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return $session;
	}//end signedInSession()
}//end class
