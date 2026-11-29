<?php

/**
 * Unit tests for DocumentsoortenController.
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

use OCA\OpenCatalogi\Controller\DocumentsoortenController;
use OCA\OpenCatalogi\Service\TooiVocabularyService;
use OCA\OpenCatalogi\Service\ValueList\ValueListChoiceStore;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for DocumentsoortenController.
 */
class DocumentsoortenControllerTest extends TestCase {

	private IUserSession|MockObject $userSession;
	private DocumentsoortenController $controller;
	private ValueListChoiceStore|MockObject $choices;

	protected function setUp(): void {
		$this->userSession = $this->createMock(IUserSession::class);
		$this->choices = $this->createMock(ValueListChoiceStore::class);
		$this->choices->method('forScheme')->willReturn([]);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->controller = new DocumentsoortenController(
			'opencatalogi',
			$this->createMock(IRequest::class),
			$l10n,
			$this->userSession,
			\Unit\Support\RecordedTooiRegister::service(),
			$this->choices
		);

	}//end setUp()

	/**
	 * Authenticate the session as $uid.
	 */
	private function authenticate(string $uid = 'admin'): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$this->userSession->method('getUser')->willReturn($user);

	}//end authenticate()

	/**
	 * REQ-DWP-002: the documentsoorten endpoint lists the members the
	 * vocabulary register holds as `{code, label, uri}`.
	 *
	 * @return void
	 */
	public function testDocumentsoortenListsTheRegisteredMembers(): void {
		$this->authenticate();

		$response = $this->controller->index();
		$data = $response->getData();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(91, $data['total']);
		$this->assertCount(91, $data['results']);
		$this->assertContains(
			needle: [
				'code' => 'c_852da199',
				'label' => 'Afkondigingsblad',
				'uri' => 'https://identifier.overheid.nl/tooi/def/thes/kern/c_852da199',
			],
			haystack: $data['results']
		);

	}//end testDocumentsoortenListsTheRegisteredMembers()

	/**
	 * REQ-WVC-001: an unreadable vocabulary register is a 503, not an empty or stale list.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 */
	public function testAnUnreadableRegisterIsA503(): void {
		$this->authenticate();
		$l10n = $this->createMock(originalClassName: IL10N::class);
		$controller = new DocumentsoortenController(
			'opencatalogi',
			$this->createMock(originalClassName: IRequest::class),
			$l10n,
			$this->userSession,
			\Unit\Support\RecordedTooiRegister::unreadableService(),
			$this->choices
		);

		$response = $controller->index();

		$this->assertSame(expected: 503, actual: $response->getStatus());
		$this->assertSame(expected: ['error' => 'value-list-unavailable'], actual: $response->getData());

	}//end testAnUnreadableRegisterIsA503()

	/**
	 * The documentsoorten endpoint refuses an anonymous caller, like categories().
	 *
	 * @return void
	 */
	public function testDocumentsoortenAnonymousReturns401(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->assertSame(401, $this->controller->index()->getStatus());

	}//end testDocumentsoortenAnonymousReturns401()

	/**
	 * The method has a caller: a GET route beside woo#categories, at the same url.
	 *
	 * @return void
	 */
	public function testTheDocumentsoortenRouteIsAGet(): void {
		$routes = require __DIR__ . '/../../../appinfo/routes.php';
		$found = array_values(array_filter($routes['routes'], static fn (array $route): bool => $route['name'] === 'documentsoorten#index'));

		// ApiPathAliases serves every unversioned route under /api/v1/ as well, by the same name.
		$urls = array_column($found, 'url');
		sort($urls);
		$this->assertSame(['/api/v1/woo/documentsoorten', '/api/woo/documentsoorten'], $urls);
		$this->assertSame(['GET', 'GET'], array_column($found, 'verb'));

	}//end testTheDocumentsoortenRouteIsAGet()
	/**
	 * The picker gets the administrator's order and own labels, without the hidden members (REQ-WVL-002).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
	 */
	public function testThePickerReadsTheAdministratorsOrder(): void {
		$this->authenticate();
		$source = $this->controller->index()->getData()['results'];
		[$first, $second, $third] = $source;

		$choices = $this->createMock(ValueListChoiceStore::class);
		$choices->expects($this->once())->method('forScheme')->with('documentsoorten')->willReturn(
			[
				$third['uri'] => ['order' => 1, 'localLabel' => 'Our own name', 'explanation' => '', 'hidden' => false, 'active' => false],
				$second['uri'] => ['order' => 2, 'localLabel' => '', 'explanation' => '', 'hidden' => false, 'active' => false],
				$first['uri'] => ['order' => null, 'localLabel' => '', 'explanation' => '', 'hidden' => true, 'active' => false],
			]
		);
		$controller = new DocumentsoortenController(
			'opencatalogi',
			$this->createMock(IRequest::class),
			$this->createMock(IL10N::class),
			$this->userSession,
			\Unit\Support\RecordedTooiRegister::service(),
			$choices
		);

		$results = $controller->index()->getData()['results'];

		$this->assertSame(
			['code' => $third['code'], 'label' => 'Our own name', 'uri' => $third['uri']],
			$results[0]
		);
		$this->assertSame($second, $results[1]);
		$this->assertSame($source[3], $results[2]);
		$this->assertCount(count($source) - 1, $results);
		$this->assertNotContains($first['uri'], array_column($results, 'uri'));

	}//end testThePickerReadsTheAdministratorsOrder()

	/**
	 * Unreadable choices leave the national list in its own order, so the picker never empties.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
	 */
	public function testUnreadableChoicesKeepTheNationalOrder(): void {
		$this->authenticate();
		$expected = $this->controller->index()->getData()['results'];

		$choices = $this->createMock(ValueListChoiceStore::class);
		$choices->method('forScheme')->willThrowException(new \RuntimeException('OpenRegister is not there'));
		$controller = new DocumentsoortenController(
			'opencatalogi',
			$this->createMock(IRequest::class),
			$this->createMock(IL10N::class),
			$this->userSession,
			\Unit\Support\RecordedTooiRegister::service(),
			$choices
		);

		$this->assertSame($expected, $controller->index()->getData()['results']);

	}//end testUnreadableChoicesKeepTheNationalOrder()
}//end class
