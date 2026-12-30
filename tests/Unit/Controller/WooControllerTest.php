<?php

/**
 * Unit tests for WooController.
 *
 * Covers the two routed WOO endpoints that had no contract test of any kind
 * (gate-25): the per-batch inventarislijst export and the weigeringsgronden
 * (refusal-ground) vocabulary lookup.
 *
 * WooService is mocked; only the controller's auth posture, format
 * negotiation, parameter marshalling and response shaping are under test here.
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

use OCA\OpenCatalogi\Controller\CallerRights;
use OCA\OpenCatalogi\Controller\WooController;
use OCA\OpenCatalogi\Service\Inventarislijst;
use OCA\OpenCatalogi\Service\WooService;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for WooController.
 */
class WooControllerTest extends TestCase {

	private IRequest|MockObject $request;
	private WooService|MockObject $wooService;
	private Inventarislijst|MockObject $inventarislijst;
	private IUserSession|MockObject $userSession;
	private WooController $controller;

	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->wooService = $this->createMock(WooService::class);
		$this->inventarislijst = $this->createMock(Inventarislijst::class);
		$this->wooService->method('getInventarislijst')->willReturn($this->inventarislijst);
		$this->userSession = $this->createMock(IUserSession::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$categories = new \OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry(
			\Unit\Support\RecordedTooiRegister::service(),
			$this->createMock(\OCA\OpenCatalogi\Service\SettingsService::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			new \OCA\OpenCatalogi\Service\Disclosure\LocalCategoryAdmission(\Unit\Support\RecordedTooiRegister::service()),
		);

		$this->controller = new WooController(
			'opencatalogi',
			$this->request,
			$this->wooService,
			$l10n,
			new CallerRights(userSession: $this->userSession, capabilities: new \Unit\Support\AllowingCapabilityRights()),
			$categories
		);

	}//end setUp()

	/**
	 * Report an authenticated user on the session.
	 */
	private function authenticate(string $uid = 'admin'): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$this->userSession->method('getUser')->willReturn($user);

	}//end authenticate()

	/**
	 * Make the request return $params, falling back to the caller's default.
	 */
	private function withParams(array $params): void {
		$this->request->method('getParam')->willReturnCallback(
			static fn ($key, $default = null) => ($params[$key] ?? $default)
		);

	}//end withParams()

	/*
	 * ------------------------------------------------------------------
	 * inventarislijst — GET /api/woo/batches/{batchId}/inventarislijst
	 * ------------------------------------------------------------------
	 */

	public function testInventarislijstDefaultsToCsv(): void {
		$this->withParams([]);

		$rows = [['document' => 'doc-1', 'grond' => '5.1.2a']];
		$this->inventarislijst->expects($this->once())
			->method('buildInventarislijst')
			->with('batch-1')
			->willReturn($rows);
		$this->inventarislijst->expects($this->once())
			->method('renderInventarislijstCsv')
			->with($rows)
			->willReturn("document,grond\ndoc-1,5.1.2a\n");
		// No format was requested, so the HTML renderer must not run.
		$this->inventarislijst->expects($this->never())
			->method('renderInventarislijstHtml');

		$response = $this->controller->inventarislijst('batch-1');

		$this->assertInstanceOf(DataDownloadResponse::class, $response);
		$this->assertStringContainsString('doc-1', $response->render());

	}//end testInventarislijstDefaultsToCsv()

	public function testGenerateInventarislijstStoresItAndNamesTheVersionAndDownloads(): void {
		$this->inventarislijst->expects($this->once())
			->method('storeInventarislijst')
			->with('batch-1')
			->willReturn(['version' => 3, 'generatedAt' => '2026-12-13T03:00:00+00:00', 'documentCount' => 4, 'rows' => []]);

		$response = $this->controller->generateInventarislijst('batch-1');

		$this->assertSame(201, $response->getStatus());
		$data = $response->getData();
		$this->assertSame(3, $data['version']);
		$this->assertSame(4, $data['documentCount']);
		$this->assertSame('/index.php/apps/opencatalogi/api/woo/batches/batch-1/inventarislijst?format=pdf', $data['download']['pdf']);
	}//end testGenerateInventarislijstStoresItAndNamesTheVersionAndDownloads()

	public function testGenerateInventarislijstReportsAStoreFailure(): void {
		$this->inventarislijst->method('storeInventarislijst')->willThrowException(new \RuntimeException('Batch not found: x'));

		$response = $this->controller->generateInventarislijst('x');

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('Batch not found: x', $response->getData()['error']);
	}//end testGenerateInventarislijstReportsAStoreFailure()

	public function testInventarislijstHonoursHtmlFormat(): void {
		$this->withParams(['format' => 'html']);

		$rows = [['document' => 'doc-1']];
		$this->inventarislijst->method('buildInventarislijst')->willReturn($rows);
		// The HTML renderer receives the BATCH ID as well as the rows — it
		// renders a titled reading-room page, not just a table, so dropping
		// the id would still produce valid HTML and a passing status code.
		$this->inventarislijst->expects($this->once())
			->method('renderInventarislijstHtml')
			->with('batch-1', $rows)
			->willReturn('<table><tr><td>doc-1</td></tr></table>');
		$this->inventarislijst->expects($this->never())
			->method('renderInventarislijstCsv');

		$response = $this->controller->inventarislijst('batch-1');

		$this->assertInstanceOf(DataDownloadResponse::class, $response);
		$this->assertStringContainsString('<table>', $response->render());
		$this->assertSame('text/html', $response->getHeaders()['Content-Type']);
		$this->assertStringContainsString('inventarislijst.html', $response->getHeaders()['Content-Disposition']);

	}//end testInventarislijstHonoursHtmlFormat()

	/**
	 * format=pdf answers with the PDF/A bytes as application/pdf.
	 *
	 * @return void
	 */
	public function testInventarislijstPdfFormatReturnsAPdf(): void {
		$this->withParams(['format' => 'pdf']);

		$rows = [['document' => 'doc-1']];
		$this->inventarislijst->method('buildInventarislijst')->willReturn($rows);
		$this->inventarislijst->expects($this->once())
			->method('renderInventarislijstPdf')
			->with('batch-1', $rows)
			->willReturn('%PDF-1.4 inventarislijst');
		$this->inventarislijst->expects($this->never())
			->method('renderInventarislijstCsv');

		$response = $this->controller->inventarislijst('batch-1');

		$this->assertInstanceOf(expected: DataDownloadResponse::class, actual: $response);
		$this->assertSame(expected: 'application/pdf', actual: $response->getHeaders()['Content-Type']);
		$this->assertStringContainsString(needle: 'inventarislijst.pdf', haystack: $response->getHeaders()['Content-Disposition']);
		$this->assertStringStartsWith(prefix: '%PDF', string: $response->render());

	}//end testInventarislijstPdfFormatReturnsAPdf()

	/**
	 * The download route is registered for the GET its links send.
	 *
	 * @return void
	 */
	public function testInventarislijstRouteIsAGet(): void {
		$routes = require __DIR__ . '/../../../appinfo/routes.php';
		$verbs = [];
		foreach ($routes['routes'] as $route) {
			// ApiPathAliases adds an /api/v1/ alias by the same name; check the unversioned route.
			if ($route['name'] === 'woo#inventarislijst' && str_starts_with($route['url'], '/api/v1/') === false) {
				$verbs[] = $route['verb'];
			}
		}

		// The batch page downloads the list through a link, which always sends a GET.
		$this->assertSame(expected: ['GET'], actual: $verbs);

	}//end testInventarislijstRouteIsAGet()

	/**
	 * An unknown format falls back to CSV.
	 *
	 * @return void
	 */
	public function testInventarislijstUnknownFormatFallsBackToCsv(): void {
		$this->withParams(params: ['format' => 'xlsx']);

		$this->inventarislijst->method('buildInventarislijst')->willReturn([]);
		$this->inventarislijst->expects($this->once())
			->method('renderInventarislijstCsv')
			->willReturn('');
		$this->inventarislijst->expects($this->never())
			->method('renderInventarislijstHtml');

		$response = $this->controller->inventarislijst('batch-1');

		$this->assertInstanceOf(DataDownloadResponse::class, $response);

	}//end testInventarislijstUnknownFormatFallsBackToCsv()

	public function testInventarislijstUnknownBatchReturns400(): void {
		$this->withParams([]);
		$this->inventarislijst->method('buildInventarislijst')
			->willThrowException(new \RuntimeException('unknown batch'));

		$response = $this->controller->inventarislijst('nope');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(400, $response->getStatus());
		$this->assertSame('unknown batch', $response->getData()['error']);

	}//end testInventarislijstUnknownBatchReturns400()

	/*
	 * ------------------------------------------------------------------
	 * weigeringsgronden — GET /api/woo/weigeringsgronden
	 * ------------------------------------------------------------------
	 */

	/**
	 * REQ-WPC-003: the 17 Woo information categories, each with its Dutch and
	 * English name and a label in the reader's language.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function testCategoriesListsEveryWaardelijstMemberWithBothNames(): void {
		$this->authenticate();

		$response = $this->controller->categories();

		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertSame(18, $data['total']);
		$this->assertCount(18, $data['results']);
		$first = $data['results'][0];
		$this->assertSame('infocat001', $first['code']);
		$this->assertSame('Wetten en algemeen verbindende voorschriften', $first['nl']);
		$this->assertSame('Laws and generally binding regulations', $first['en']);
		$this->assertSame('Laws and generally binding regulations', $first['label']);
		$codes = array_column($data['results'], 'code');
		$this->assertContains('infocat012', $codes);
		$this->assertContains('infocat017', $codes);
		$this->assertContains('infocat018', $codes);

	}//end testCategoriesListsEveryWaardelijstMemberWithBothNames()

	public function testEveryCategoryRowSaysWhatItPublishesUnderAndWhereItCameFrom(): void {
		$this->authenticate();

		$rows = $this->controller->categories()->getData()['results'];
		foreach ($rows as $row) {
			$this->assertStringStartsWith(
				'https://identifier.overheid.nl/tooi/def/thes/kern/c_',
				$row['uri'],
				$row['code'] . ' carries no waardelijst URI.'
			);
			$this->assertSame('waardelijst', $row['origin']);
			$this->assertSame('sitemapindex-diwoo-' . $row['code'] . '.xml', $row['sitemap']);
		}

	}//end testEveryCategoryRowSaysWhatItPublishesUnderAndWhereItCameFrom()

	public function testCategoriesAnonymousReturns401(): void {
		$this->userSession->method('getUser')->willReturn(null);

		$this->assertSame(401, $this->controller->categories()->getStatus());

	}//end testCategoriesAnonymousReturns401()

	public function testWeigeringsgrondenAnonymousReturns401(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->wooService->expects($this->never())->method('getWeigeringsgronden');

		$response = $this->controller->weigeringsgronden();

		$this->assertSame(401, $response->getStatus());

	}//end testWeigeringsgrondenAnonymousReturns401()

	public function testWeigeringsgrondenReturnsResultsAndTotal(): void {
		$this->authenticate();
		$this->withParams([]);

		$grounds = [
			['code' => '5.1.1a', 'label' => 'eenheid van de Kroon'],
			['code' => '5.1.2a', 'label' => 'betrekkingen met andere staten'],
		];
		// An absent search must reach the service as null, not '': an empty
		// string is a filter that matches nothing in some backends, which
		// would silently return an empty vocabulary.
		$this->wooService->expects($this->once())
			->method('getWeigeringsgronden')
			->with(search: null)
			->willReturn($grounds);

		$response = $this->controller->weigeringsgronden();

		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertSame($grounds, $data['results']);
		// `total` must describe the payload actually returned.
		$this->assertSame(2, $data['total']);

	}//end testWeigeringsgrondenReturnsResultsAndTotal()

	public function testWeigeringsgrondenPassesSearchTermThrough(): void {
		$this->authenticate();
		$this->withParams(['search' => 'Kroon']);

		$this->wooService->expects($this->once())
			->method('getWeigeringsgronden')
			->with(search: 'Kroon')
			->willReturn([['code' => '5.1.1a', 'label' => 'eenheid van de Kroon']]);

		$response = $this->controller->weigeringsgronden();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(1, $response->getData()['total']);

	}//end testWeigeringsgrondenPassesSearchTermThrough()

	public function testWeigeringsgrondenEmptyVocabularyReportsZeroTotal(): void {
		$this->authenticate();
		$this->withParams(['search' => 'no-such-ground']);
		$this->wooService->method('getWeigeringsgronden')->willReturn([]);

		$response = $this->controller->weigeringsgronden();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame([], $response->getData()['results']);
		$this->assertSame(0, $response->getData()['total']);

	}//end testWeigeringsgrondenEmptyVocabularyReportsZeroTotal()

	/*
	 * ------------------------------------------------------------------
	 * verifyRedaction — POST /api/woo/batches/{batchId}/documents/{docId}/verify-redaction
	 * ------------------------------------------------------------------
	 */

	/**
	 * REQ-WDA-004: marking a redaction verified needs a verified file; a refusal
	 * answers 409 with the reason, and a success returns the stored assessment.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	public function testVerifyRedactionNeedsAVerifiedFile(): void {
		$this->wooService->expects($this->exactly(2))
			->method('verifyRedaction')
			->with('batch-1', 'a3')
			->willReturnOnConsecutiveCalls(
				$this->throwException(
					exception: new \OCA\OpenCatalogi\Service\Disclosure\RedactionNotVerifiableException(
						message: 'The redaction status is failed, not verified.'
					)
				),
				['id' => 'a3', 'redactionVerifiedBy' => 'alice']
			);

		$refused = $this->controller->verifyRedaction(batchId: 'batch-1', docId: 'a3');
		$this->assertSame(409, $refused->getStatus());
		$this->assertSame(['error' => 'The redaction status is failed, not verified.'], $refused->getData());

		$stored = $this->controller->verifyRedaction(batchId: 'batch-1', docId: 'a3');
		$this->assertSame(200, $stored->getStatus());
		$this->assertSame(['id' => 'a3', 'redactionVerifiedBy' => 'alice'], $stored->getData());
	}//end testVerifyRedactionNeedsAVerifiedFile()

	/**
	 * A document-only verification answers 409 for a refusal, 400 for a missing document and 200 with the record.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/declarative-pages-own-gap/specs/woo-transparency/spec.md
	 */
	public function testVerifyDocumentRedactionAnswersByOutcome(): void {
		$this->wooService->expects($this->exactly(3))
			->method('verifyRedactionOfDocument')
			->with('a3')
			->willReturnOnConsecutiveCalls(
				$this->throwException(new \OCA\OpenCatalogi\Service\Disclosure\RedactionNotVerifiableException(message: 'failed')),
				$this->throwException(new \RuntimeException('Assessment not found: a3')),
				['id' => 'a3', 'redactionVerifiedBy' => 'alice']
			);

		$this->assertSame(409, $this->controller->verifyDocumentRedaction(docId: 'a3')->getStatus());
		$this->assertSame(400, $this->controller->verifyDocumentRedaction(docId: 'a3')->getStatus());
		$stored = $this->controller->verifyDocumentRedaction(docId: 'a3');
		$this->assertSame(200, $stored->getStatus());
		$this->assertSame('alice', $stored->getData()['redactionVerifiedBy']);
	}//end testVerifyDocumentRedactionAnswersByOutcome()

	/**
	 * A missing assessment is a 400, not a 409, and the route is a POST.
	 *
	 * @return void
	 */
	public function testVerifyRedactionOfAMissingAssessmentIs400AndTheRouteIsAPost(): void {
		$this->wooService->method('verifyRedaction')->willThrowException(new \RuntimeException('Assessment not found: x'));

		$response = $this->controller->verifyRedaction(batchId: 'batch-1', docId: 'x');
		$this->assertSame(400, $response->getStatus());
		$this->assertSame(['error' => 'Assessment not found: x'], $response->getData());

		$routes = require __DIR__ . '/../../../appinfo/routes.php';
		$found = array_values(array_filter($routes['routes'], static fn (array $r): bool => $r['name'] === 'woo#verifyRedaction' && isset($r['postfix']) === false));
		$this->assertSame([['name' => 'woo#verifyRedaction', 'url' => '/api/woo/batches/{batchId}/documents/{docId}/verify-redaction', 'verb' => 'POST']], $found);

		$attributes = (new \ReflectionMethod(WooController::class, 'verifyRedaction'))->getAttributes(\OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting::class);
		$this->assertCount(1, $attributes, 'the same right as updateAssessment');
	}//end testVerifyRedactionOfAMissingAssessmentIs400AndTheRouteIsAPost()

	/**
	 * A category the administrator hid is not offered to an officer (REQ-WVL-004).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/tasks.md#task-4.2
	 */
	public function testAHiddenCategoryIsNotOffered(): void {
		$this->authenticate();
		$registry = $this->createMock(originalClassName: \OCA\OpenCatalogi\Contract\InformationCategoryRegistryInterface::class);
		$registry->method('all')->willReturn([
			'infocat007' => self::categoryRecord(code: 'infocat007', label: 'Vergaderstukken Staten-Generaal', hidden: true),
			'infocat011' => self::categoryRecord(code: 'infocat011', label: 'Convenanten', hidden: false),
		]);
		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$controller = new WooController(
			appName: 'opencatalogi',
			request: $this->request,
			wooService: $this->wooService,
			l10n: $l10n,
			caller: new CallerRights(userSession: $this->userSession),
			categories: $registry
		);

		$rows = $controller->categories()->getData()['results'];

		$this->assertSame(expected: ['infocat011'], actual: array_column($rows, 'code'));
	}//end testAHiddenCategoryIsNotOffered()

	/*
	 * ------------------------------------------------------------------
	 * Batch endpoints: every one refuses an anonymous caller, hands the
	 * service its arguments and turns a service failure into an error.
	 * ------------------------------------------------------------------
	 */

	public function testBatchEndpointsRefuseACallerWithoutTheRight(): void {
		$this->authenticate('clerk');
		$rights = new \Unit\Support\AllowingCapabilityRights(false);
		$l10n   = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$controller = new WooController(
			'opencatalogi',
			$this->request,
			$this->wooService,
			$l10n,
			new CallerRights(userSession: $this->userSession, capabilities: $rights),
			$this->createMock(\OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry::class)
		);
		$this->wooService->expects($this->never())->method('createBatch');
		$this->wooService->expects($this->never())->method('getBatch');
		$this->wooService->expects($this->never())->method('updateAssessment');
		$this->wooService->expects($this->never())->method('markReadyForReview');
		$this->wooService->expects($this->never())->method('publishBatch');
		$this->inventarislijst->expects($this->never())->method('buildInventarislijst');

		$this->assertSame(403, $controller->createBatch()->getStatus());
		$this->assertSame(403, $controller->getBatch('b-1')->getStatus());
		$this->assertSame(403, $controller->updateAssessment('b-1', 'd-1')->getStatus());
		$this->assertSame(403, $controller->markReadyForReview('b-1')->getStatus());
		$this->assertSame(403, $controller->inventarislijst('b-1')->getStatus());
		$refused = $controller->publishBatch('b-1');
		$this->assertSame(403, $refused->getStatus());
		$this->assertSame('publishWooBatch', $refused->getData()['right']);
		$this->assertSame(
			['processWooBatch', 'processWooBatch', 'processWooBatch', 'processWooBatch', 'processWooBatch', 'publishWooBatch'],
			array_column($rights->asked, 0)
		);

	}//end testBatchEndpointsRefuseACallerWithoutTheRight()

	public function testGetBatchReturnsTheBatch(): void {
		$this->authenticate();
		$this->wooService->expects($this->once())->method('getBatch')->with('b-1')
			->willReturn(['id' => 'b-1', 'documentSummary' => ['openbaar' => 2]]);

		$response = $this->controller->getBatch('b-1');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['id' => 'b-1', 'documentSummary' => ['openbaar' => 2]], $response->getData());

	}//end testGetBatchReturnsTheBatch()

	public function testGetBatchOfAnUnknownBatchIs404(): void {
		$this->authenticate();
		$this->wooService->method('getBatch')->willThrowException(new \RuntimeException('Batch not found'));

		$response = $this->controller->getBatch('nope');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Batch not found'], $response->getData());

	}//end testGetBatchOfAnUnknownBatchIs404()

	public function testUpdateAssessmentPassesTheRequestThrough(): void {
		$this->authenticate();
		$this->withParams(['assessment' => 'niet_openbaar', 'weigeringsgronden' => ['5.1.2e']]);
		$this->wooService->expects($this->once())->method('updateAssessment')
			->with('d-1', 'niet_openbaar', ['5.1.2e'], 'b-1')
			->willReturn(['id' => 'd-1', 'assessment' => 'niet_openbaar']);

		$response = $this->controller->updateAssessment('b-1', 'd-1');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['id' => 'd-1', 'assessment' => 'niet_openbaar'], $response->getData());

	}//end testUpdateAssessmentPassesTheRequestThrough()

	public function testUpdateAssessmentDefaultsAndRefusalIs400(): void {
		$this->authenticate();
		$this->withParams([]);
		$this->wooService->expects($this->once())->method('updateAssessment')
			->with('d-1', '', [], 'b-1')
			->willThrowException(new \InvalidArgumentException('Unknown assessment'));

		$response = $this->controller->updateAssessment('b-1', 'd-1');

		$this->assertSame(400, $response->getStatus());
		$this->assertSame(['error' => 'Unknown assessment'], $response->getData());

	}//end testUpdateAssessmentDefaultsAndRefusalIs400()

	public function testMarkReadyForReviewReturnsTheBatchOr400(): void {
		$this->authenticate();
		$this->wooService->expects($this->exactly(2))->method('markReadyForReview')
			->with('b-1')
			->willReturnOnConsecutiveCalls(
				['id' => 'b-1', 'status' => 'ready_for_review'],
				$this->throwException(new \RuntimeException('Not all documents assessed'))
			);

		$ok = $this->controller->markReadyForReview('b-1');
		$this->assertSame(200, $ok->getStatus());
		$this->assertSame(['id' => 'b-1', 'status' => 'ready_for_review'], $ok->getData());

		$refused = $this->controller->markReadyForReview('b-1');
		$this->assertSame(400, $refused->getStatus());
		$this->assertSame(['error' => 'Not all documents assessed'], $refused->getData());

	}//end testMarkReadyForReviewReturnsTheBatchOr400()

	public function testPublishBatchReturnsThePublicationOr400(): void {
		$this->authenticate();
		$this->wooService->expects($this->exactly(2))->method('publishBatch')
			->with('b-1')
			->willReturnOnConsecutiveCalls(
				['publication' => 'p-1', 'url' => 'https://example.org/leeszaal/p-1'],
				$this->throwException(new \RuntimeException('Batch is not ready for review'))
			);

		$ok = $this->controller->publishBatch('b-1');
		$this->assertSame(200, $ok->getStatus());
		$this->assertSame('https://example.org/leeszaal/p-1', $ok->getData()['url']);

		$refused = $this->controller->publishBatch('b-1');
		$this->assertSame(400, $refused->getStatus());
		$this->assertSame(['error' => 'Batch is not ready for review'], $refused->getData());

	}//end testPublishBatchReturnsThePublicationOr400()

	/**
	 * One category record as the registry answers it.
	 *
	 * @param string $code   The code.
	 * @param string $label  The label.
	 * @param bool   $hidden Whether the administrator hid it.
	 *
	 * @return array<string, mixed>
	 */
	private static function categoryRecord(string $code, string $label, bool $hidden): array {
		return [
			'label' => $label,
			'labelEn' => $label,
			'tooiUri' => 'https://identifier.overheid.nl/tooi/def/thes/kern/' . $code,
			'mapsTo' => $code,
			'origin' => 'waardelijst',
			'sitemapFile' => 'sitemapindex-diwoo-' . $code . '.xml',
			'hidden' => $hidden,
		];
	}//end categoryRecord()
}//end class
