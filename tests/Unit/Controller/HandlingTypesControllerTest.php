<?php

/**
 * Unit tests for HandlingTypesController and CuratedHandlingTypes.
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
 *
 * @spec openspec/changes/woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\HandlingTypesController;
use OCA\OpenCatalogi\Service\ValueList\CuratedHandlingTypes;
use OCA\OpenCatalogi\Service\ValueList\ValueListChoiceStore;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The publication form's soortHandeling picker reads the curated kinds of handling (REQ-WVL-002).
 */
class HandlingTypesControllerTest extends TestCase {

	private IUserSession|MockObject $userSession;

	protected function setUp(): void {
		$this->userSession = $this->createMock(originalClassName: IUserSession::class);

	}//end setUp()

	/**
	 * The controller over the recorded register and the given choices.
	 *
	 * @param array<string, array<string, mixed>>|null $choices    The choices, or null when they cannot be read.
	 * @param bool                                     $unreadable Whether the register cannot be read.
	 *
	 * @return HandlingTypesController
	 */
	private function controller(?array $choices = [], bool $unreadable = false): HandlingTypesController {
		$store = $this->createMock(originalClassName: ValueListChoiceStore::class);
		if ($choices === null) {
			$store->method('forScheme')->willThrowException(exception: new \RuntimeException(message: 'OpenRegister is not there'));
		} else {
			$store->method('forScheme')->with('soortHandeling')->willReturn(value: $choices);
		}

		$vocabulary = \Unit\Support\RecordedTooiRegister::service();
		if ($unreadable === true) {
			$vocabulary = \Unit\Support\RecordedTooiRegister::unreadableService();
		}

		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new HandlingTypesController(
			'opencatalogi',
			$this->createMock(originalClassName: IRequest::class),
			$l10n,
			$this->userSession,
			new CuratedHandlingTypes(vocabulary: $vocabulary, choices: $store)
		);

	}//end controller()

	/**
	 * Authenticate the session.
	 *
	 * @return void
	 */
	private function authenticate(): void {
		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('getUID')->willReturn('officer');
		$this->userSession->method('getUser')->willReturn($user);

	}//end authenticate()

	/**
	 * The three kinds of handling the national index accepts, each named by the code the publication stores.
	 *
	 * @return void
	 */
	public function testTheListAnswersTheThreeCodesTheSchemaAccepts(): void {
		$this->authenticate();

		$response = $this->controller()->index();
		$data = $response->getData();

		$this->assertSame(expected: 200, actual: $response->getStatus());
		$this->assertSame(expected: 3, actual: $data['total']);
		$codes = array_column($data['results'], 'code');
		sort($codes);
		$this->assertSame(expected: ['ondertekening', 'ontvangst', 'vaststelling'], actual: $codes);
		foreach ($data['results'] as $row) {
			$this->assertStringStartsWith(prefix: 'https://identifier.overheid.nl/tooi/', string: $row['uri']);
		}

	}//end testTheListAnswersTheThreeCodesTheSchemaAccepts()

	/**
	 * The picker gets the administrator's order and own label, without the hidden kind.
	 *
	 * @return void
	 */
	public function testThePickerReadsTheAdministratorsOrder(): void {
		$this->authenticate();
		$source = $this->controller()->index()->getData()['results'];
		[$first, $second, $third] = $source;

		$results = $this->controller(
			choices: [
				$third['uri'] => ['order' => 1, 'localLabel' => 'Getekend', 'explanation' => '', 'hidden' => false, 'active' => false],
				$second['uri'] => ['order' => 2, 'localLabel' => '', 'explanation' => '', 'hidden' => false, 'active' => false],
				$first['uri'] => ['order' => null, 'localLabel' => '', 'explanation' => '', 'hidden' => true, 'active' => false],
			]
		)->index()->getData()['results'];

		$this->assertSame(
			expected: [
				['code' => $third['code'], 'label' => 'Getekend', 'uri' => $third['uri']],
				$second,
			],
			actual: $results
		);

	}//end testThePickerReadsTheAdministratorsOrder()

	/**
	 * Without the choices the national list answers in its own order, so the picker never empties.
	 *
	 * @return void
	 */
	public function testUnreadableChoicesKeepTheNationalOrder(): void {
		$this->authenticate();

		$this->assertSame(
			expected: $this->controller()->index()->getData()['results'],
			actual: $this->controller(choices: null)->index()->getData()['results']
		);

	}//end testUnreadableChoicesKeepTheNationalOrder()

	/**
	 * An unreadable vocabulary register is a 503, not an empty list.
	 *
	 * @return void
	 */
	public function testAnUnreadableRegisterIsA503(): void {
		$this->authenticate();

		$response = $this->controller(unreadable: true)->index();

		$this->assertSame(expected: 503, actual: $response->getStatus());
		$this->assertSame(expected: ['error' => 'value-list-unavailable'], actual: $response->getData());

	}//end testAnUnreadableRegisterIsA503()

	/**
	 * An anonymous caller is refused, like the document types.
	 *
	 * @return void
	 */
	public function testAnAnonymousCallerIsRefused(): void {
		$this->userSession->method('getUser')->willReturn(null);

		$this->assertSame(expected: 401, actual: $this->controller()->index()->getStatus());

	}//end testAnAnonymousCallerIsRefused()

	/**
	 * The codes the service offers are exactly the publication schema's soortHandeling enum.
	 *
	 * @return void
	 */
	public function testTheOfferedCodesAreTheSchemaEnum(): void {
		$fragment = json_decode(
			json: (string)file_get_contents(dirname(__DIR__, 3).'/lib/Settings/register.d/woo-information-categories-as-data.json'),
			associative: true,
			flags: JSON_THROW_ON_ERROR
		);

		$this->assertSame(
			expected: $fragment['components']['schemas']['publication']['properties']['soortHandeling']['enum'],
			actual: CuratedHandlingTypes::CODES
		);

	}//end testTheOfferedCodesAreTheSchemaEnum()

	/**
	 * The method has a caller: a GET route beside the document types.
	 *
	 * @return void
	 */
	public function testTheRouteIsAGet(): void {
		$routes = require __DIR__.'/../../../appinfo/routes.php';
		$found = array_values(array_filter($routes['routes'], static fn (array $route): bool => $route['name'] === 'handlingTypes#index'));

		// ApiPathAliases serves every unversioned route under /api/v1/ as well, by the same name.
		$urls = array_column($found, 'url');
		sort($urls);
		$this->assertSame(expected: ['/api/v1/woo/documenthandelingen', '/api/woo/documenthandelingen'], actual: $urls);
		$this->assertSame(expected: ['GET', 'GET'], actual: array_column($found, 'verb'));

	}//end testTheRouteIsAGet()
}//end class
