<?php

/**
 * Tests for ValueListsController and ValueListsService: every controlled-list entry on one route.
 *
 * @category Test
 * @package  Unit\Controller
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @version GIT: <git_id>
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\ValueListsController;
use OCA\OpenCatalogi\Service\DcatVocabularyService;
use OCA\OpenCatalogi\Service\TooiVocabularyService;
use OCA\OpenCatalogi\Service\ValueListsService;
use OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds;
use OCP\AppFramework\Http\Attribute\CORS;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * The real list services answer; only the request, the app config and the
 * logger are doubles. Without dossiq the refusal grounds come from the
 * vendored snapshot.
 *
 * @covers \OCA\OpenCatalogi\Controller\ValueListsController
 * @covers \OCA\OpenCatalogi\Service\ValueListsService
 * @uses   \OCA\OpenCatalogi\Service\TooiVocabularyService
 * @uses   \OCA\OpenCatalogi\Service\DcatVocabularyService
 * @uses   \OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds
 */
class ValueListsControllerTest extends TestCase {

	/**
	 * The controller over the real lists.
	 *
	 * @param array<string, mixed> $params        The request parameters.
	 * @param string               $refreshState  The stored refresh state.
	 * @param string               $snapshotPath  The refusal grounds snapshot.
	 *
	 * @return ValueListsController
	 */
	private function controller(
		array $params = [],
		string $refreshState = '{}',
		string $snapshotPath = RefusalGrounds::SNAPSHOT_PATH,
		?\OCA\OpenCatalogi\Service\TooiVocabularyService $tooi = null
	): ValueListsController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => ($params[$key] ?? $default)
		);

		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')
			->with('opencatalogi', ValueListsService::REFRESH_STATE_KEY, '{}')
			->willReturn($refreshState);

		$service = new ValueListsService(
			tooi: ($tooi ?? \Unit\Support\RecordedTooiRegister::service()),
			dcat: new DcatVocabularyService(),
			grounds: new RefusalGrounds(snapshotPath: $snapshotPath),
			appConfig: $config
		);

		return new ValueListsController(
			appName: 'opencatalogi',
			request: $request,
			valueLists: $service,
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);
	}//end controller()

	/**
	 * PublicTemplateResponse reads the initial state service from the server container.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		if (method_exists(object_or_class: \OC::$server, method: 'registerService') === true) {
			\OC::$server->registerService(
				'OCP\\IInitialStateService',
				static fn () => new class {
					/**
					 * Every call answers nothing: the page provides no initial state.
					 *
					 * @param string            $name      The method.
					 * @param array<int, mixed> $arguments Its arguments.
					 *
					 * @return null
					 */
					public function __call(string $name, array $arguments) {
						return null;
					}
				}
			);
		}
	}//end setUp()

	/**
	 * Every row names the URI of the scheme it belongs to: the TOOI sets, the DCAT sets, and none for the HVD categories.
	 *
	 * @return void
	 */
	public function testEveryRowCarriesTheUriOfItsOwnScheme(): void {
		$rows = $this->controller()->index()->getData()['results'];
		$uris = [];
		foreach ($rows as $row) {
			$uris[$row['scheme']][$row['schemeUri']] = true;
		}

		$this->assertSame([TooiVocabularyService::HANDLING_SCHEME], array_keys($uris['soortHandeling']));
		$this->assertSame([TooiVocabularyService::DOCUMENT_TYPE_SCHEME], array_keys($uris['documentsoorten']));
		$this->assertSame([TooiVocabularyService::LANGUAGE_SCHEME], array_keys($uris['talen']));
		$this->assertSame(['https://identifier.overheid.nl/tooi/set/scw_woo_informatiecategorieen'], array_keys($uris['informatiecategorieen']));
		$this->assertSame(['http://publications.europa.eu/resource/authority/data-theme'], array_keys($uris['dataThemes']));
		$this->assertSame([''], array_keys($uris['hvdCategories']));
	}//end testEveryRowCarriesTheUriOfItsOwnScheme()

	/**
	 * Every scheme OpenCatalogi uses is answered, each entry with a code, label and URI.
	 *
	 * @return void
	 */
	public function testEveryUsedSchemeIsListedWithUris(): void {
		$response = $this->controller()->index();

		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertSame([], $data['unavailable']);
		$this->assertSame(ValueListsService::SCHEMES, $data['schemes']);
		$this->assertSame(count($data['results']), $data['total']);

		$seen = array_unique(array_column($data['results'], 'scheme'));
		$this->assertSame(ValueListsService::SCHEMES, array_values($seen));

		foreach ($data['results'] as $row) {
			$this->assertSame(['scheme', 'schemeUri', 'code', 'label', 'uri', 'status', 'lastRefreshAt'], array_keys($row));
			$this->assertNotSame('', $row['code']);
			$this->assertMatchesRegularExpression('#^https?://#', $row['uri'], $row['scheme'] . ' ' . $row['code'] . ' has no URI');
		}

		$infocat = array_values(array_filter($data['results'], static fn (array $row): bool => $row['code'] === 'infocat012'));
		$this->assertSame(
			[
				'scheme' => 'informatiecategorieen',
				'schemeUri' => 'https://identifier.overheid.nl/tooi/set/scw_woo_informatiecategorieen',
				'code' => 'infocat012',
				'label' => 'Jaarplannen en jaarverslagen',
				'uri' => 'https://identifier.overheid.nl/tooi/def/thes/kern/c_c6cd1213',
				'status' => 'active',
				'lastRefreshAt' => null,
			],
			$infocat[0]
		);
	}//end testEveryUsedSchemeIsListedWithUris()

	/**
	 * REQ-WVC-001: lists the vocabulary register cannot answer are named unavailable, never served from a copy.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 */
	public function testListsTheRegisterCannotAnswerAreUnavailable(): void {
		$data = $this->controller(tooi: \Unit\Support\RecordedTooiRegister::unreadableService())->index()->getData();

		$this->assertSame(expected: ['informatiecategorieen', 'soortHandeling', 'documentsoorten', 'talen'], actual: $data['unavailable']);
		$served = array_values(array_unique(array_column($data['results'], 'scheme')));
		$this->assertSame(expected: [], actual: array_intersect($served, $data['unavailable']));
		$this->assertContains(needle: 'dataThemes', haystack: $served);
	}//end testListsTheRegisterCannotAnswerAreUnavailable()

	/**
	 * A scheme filter answers that scheme only, with the refresh moment a refresh recorded.
	 *
	 * @return void
	 */
	public function testTheSchemeFilterAndTheRefreshMoment(): void {
		$response = $this->controller(
			params: ['scheme' => 'documentsoorten'],
			refreshState: '{"documentsoorten":{"lastRefreshAt":"2026-11-17T03:00:00+00:00","created":1}}'
		)->index();

		$data = $response->getData();
		$this->assertSame(['documentsoorten'], $data['schemes']);
		$this->assertNotEmpty($data['results']);
		foreach ($data['results'] as $row) {
			$this->assertSame('documentsoorten', $row['scheme']);
			$this->assertSame('2026-11-17T03:00:00+00:00', $row['lastRefreshAt']);
			$this->assertStringStartsWith('https://identifier.overheid.nl/tooi/set/ccw_plooi_documentsoorten', $row['schemeUri']);
		}
	}//end testTheSchemeFilterAndTheRefreshMoment()

	/**
	 * An unreadable stored refresh state leaves every row without a refresh moment rather than failing.
	 *
	 * @return void
	 */
	public function testAnUnreadableRefreshStateGivesNoRefreshMoment(): void {
		$data = $this->controller(params: ['scheme' => 'documentsoorten'], refreshState: 'not json')->index()->getData();

		$this->assertNotEmpty($data['results']);
		foreach ($data['results'] as $row) {
			$this->assertNull($row['lastRefreshAt']);
		}
	}//end testAnUnreadableRefreshStateGivesNoRefreshMoment()

	/**
	 * An unknown scheme is a 400 naming the schemes, not an empty list.
	 *
	 * @return void
	 */
	public function testAnUnknownSchemeIsRefused(): void {
		$response = $this->controller(params: ['scheme' => 'nope'])->index();

		$this->assertSame(400, $response->getStatus());
		$this->assertSame(['error' => 'unknown_scheme', 'schemes' => ValueListsService::SCHEMES], $response->getData());
	}//end testAnUnknownSchemeIsRefused()

	/**
	 * An unreadable list is named in `unavailable` and the others still answer.
	 *
	 * @return void
	 */
	public function testAnUnreadableListIsNamedNotEmptied(): void {
		$data = $this->controller(snapshotPath: '/nonexistent/snapshot.json')->index()->getData();

		$this->assertSame(['weigeringsgronden'], $data['unavailable']);
		$this->assertNotContains('weigeringsgronden', array_column($data['results'], 'scheme'));
		$this->assertContains('informatiecategorieen', array_column($data['results'], 'scheme'));
	}//end testAnUnreadableListIsNamedNotEmptied()

	/**
	 * The route is public and CORS-enabled for integrators.
	 *
	 * @return void
	 */
	public function testTheRouteIsPublicAndCrossOrigin(): void {
		$method = new ReflectionMethod(ValueListsController::class, 'index');

		$this->assertCount(1, $method->getAttributes(PublicPage::class));
		$this->assertCount(1, $method->getAttributes(CORS::class));
	}//end testTheRouteIsPublicAndCrossOrigin()
	/**
	 * The page lists each scheme in its own section, every entry with a URI to copy.
	 *
	 * @return void
	 */
	public function testThePageGroupsEveryEntryPerScheme(): void {
		$response = $this->controller()->page();

		$this->assertInstanceOf(expected: PublicTemplateResponse::class, actual: $response);
		$this->assertSame(expected: 'value-lists', actual: $response->getTemplateName());

		$params = $response->getParams();
		$this->assertSame(expected: ValueListsService::SCHEMES, actual: array_column(array: $params['groups'], column_key: 'scheme'));
		$this->assertSame(expected: '', actual: $params['selected']);
		foreach ($params['groups'] as $group) {
			if ($group['unavailable'] === true) {
				continue;
			}

			$this->assertNotEmpty(actual: $group['entries'], message: $group['scheme'] . ' has no entries');
			foreach ($group['entries'] as $entry) {
				$this->assertSame(expected: $group['scheme'], actual: $entry['scheme']);
				$this->assertMatchesRegularExpression(pattern: '#^https?://#', string: $entry['uri']);
			}
		}
	}//end testThePageGroupsEveryEntryPerScheme()

	/**
	 * Filtering on documentsoorten shows that list only; an unknown scheme shows every list.
	 *
	 * @return void
	 */
	public function testThePageFiltersOnAKnownSchemeAndIgnoresAnUnknownOne(): void {
		$groups = $this->controller(params: ['scheme' => 'documentsoorten'])->page()->getParams()['groups'];
		$this->assertSame(expected: ['documentsoorten'], actual: array_column(array: $groups, column_key: 'scheme'));
		$this->assertNotEmpty(actual: $groups[0]['entries']);
		$this->assertNotSame(expected: '', actual: $groups[0]['schemeUri']);

		$params = $this->controller(params: ['scheme' => 'nope'])->page()->getParams();
		$this->assertSame(expected: '', actual: $params['selected']);
		$this->assertSame(expected: ValueListsService::SCHEMES, actual: array_column(array: $params['groups'], column_key: 'scheme'));
	}//end testThePageFiltersOnAKnownSchemeAndIgnoresAnUnknownOne()

	/**
	 * A list the register cannot answer keeps its section and says it is unavailable.
	 *
	 * @return void
	 */
	public function testThePageSaysWhichListCannotBeRead(): void {
		$groups = $this->controller(snapshotPath: '/nonexistent/snapshot.json')->page()->getParams()['groups'];
		$byScheme = array_column(array: $groups, column_key: null, index_key: 'scheme');

		$this->assertTrue(condition: $byScheme['weigeringsgronden']['unavailable']);
		$this->assertSame(expected: [], actual: $byScheme['weigeringsgronden']['entries']);
		$this->assertFalse(condition: $byScheme['documentsoorten']['unavailable']);
	}//end testThePageSaysWhichListCannotBeRead()

	/**
	 * When nothing can be read, every asked list is shown as unavailable rather than the page failing.
	 *
	 * @return void
	 */
	public function testThePageShowsEveryListUnavailableWhenTheServiceFails(): void {
		$service = $this->createMock(originalClassName: ValueListsService::class);
		$service->method('grouped')->willThrowException(new \RuntimeException('register down'));
		$service->method('unavailableGroups')->willReturnCallback(
			static fn (?string $scheme = null) => (new \ReflectionClass(objectOrClass: ValueListsService::class))
				->newInstanceWithoutConstructor()
				->unavailableGroups(scheme: $scheme)
		);
		$request = $this->createMock(originalClassName: IRequest::class);
		$request->method('getParam')->willReturn('talen');

		$controller = new ValueListsController(
			appName: 'opencatalogi',
			request: $request,
			valueLists: $service,
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);
		$groups = $controller->page()->getParams()['groups'];

		$this->assertSame(expected: ['talen'], actual: array_column(array: $groups, column_key: 'scheme'));
		$this->assertTrue(condition: $groups[0]['unavailable']);
		$this->assertSame(expected: [], actual: $groups[0]['entries']);
	}//end testThePageShowsEveryListUnavailableWhenTheServiceFails()

	/**
	 * The page carries the refresh moment of its scheme.
	 *
	 * @return void
	 */
	public function testThePageShowsTheRefreshMoment(): void {
		$groups = $this->controller(
			params: ['scheme' => 'documentsoorten'],
			refreshState: '{"documentsoorten":{"lastRefreshAt":"2026-11-29T03:00:00+00:00"}}'
		)->page()->getParams()['groups'];

		$this->assertSame(expected: '2026-11-29T03:00:00+00:00', actual: $groups[0]['lastRefreshAt']);
	}//end testThePageShowsTheRefreshMoment()

	/**
	 * The page is public, like its JSON twin.
	 *
	 * @return void
	 */
	public function testThePageIsPublic(): void {
		$method = new ReflectionMethod(objectOrMethod: ValueListsController::class, method: 'page');

		$this->assertCount(expectedCount: 1, haystack: $method->getAttributes(name: PublicPage::class));
	}//end testThePageIsPublic()

	/**
	 * A value-list read that throws is logged and answered with a 500, not leaked.
	 *
	 * @return void
	 */
	public function testAFailingReadIsLoggedAndAnsweredWith500(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturn(null);
		$service = $this->createMock(ValueListsService::class);
		$service->expects($this->once())->method('entries')->with(null)
			->willThrowException(new \RuntimeException('snapshot unreadable'));
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('error')
			->with('OpenCatalogi: value lists failed', ['reason' => 'snapshot unreadable']);

		$response = (new ValueListsController(appName: 'opencatalogi', request: $request, valueLists: $service, logger: $logger))->index();

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'failed'], $response->getData());
	}//end testAFailingReadIsLoggedAndAnsweredWith500()
}//end class
