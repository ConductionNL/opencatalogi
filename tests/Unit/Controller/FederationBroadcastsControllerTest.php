<?php

/**
 * Tests for the federation broadcast status route.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Controller;

use OCA\OpenCatalogi\Controller\FederationBroadcastsController;
use OCA\OpenCatalogi\Contract\BroadcastStatusInterface;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

/**
 * GET /api/federation/broadcasts answers the status lines, for administrators only.
 */
class FederationBroadcastsControllerTest extends TestCase {

	/**
	 * The controller over an adapter double.
	 *
	 * @param bool                     $available What available() answers.
	 * @param list<array<string,mixed>> $lines     What status() answers.
	 *
	 * @return FederationBroadcastsController
	 */
	private function controller(bool $available, array $lines): FederationBroadcastsController {
		$webhook = $this->createMock(originalClassName: BroadcastStatusInterface::class);
		$webhook->method('available')->willReturn($available);
		$webhook->method('status')->willReturn($lines);

		return new FederationBroadcastsController(
			appName: 'opencatalogi',
			request: $this->createMock(originalClassName: IRequest::class),
			webhook: $webhook
		);
	}//end controller()

	/**
	 * With OpenRegister's delivery the route answers the status lines.
	 *
	 * @return void
	 */
	public function testTheStatusLinesAreAnswered(): void {
		$lines = [['url' => 'https://peer.example.org/dir', 'status' => 'dead-letter', 'attempts' => 3]];

		$response = $this->controller(available: true, lines: $lines)->index();

		$this->assertSame(expected: ['delegated' => true, 'results' => $lines], actual: $response->getData());
	}//end testTheStatusLinesAreAnswered()

	/**
	 * Without it the route says broadcasts are not delegated and lists nothing.
	 *
	 * @return void
	 */
	public function testWithoutDelegationNothingIsListed(): void {
		$response = $this->controller(available: false, lines: [['url' => 'x']])->index();

		$this->assertSame(expected: ['delegated' => false, 'results' => []], actual: $response->getData());
	}//end testWithoutDelegationNothingIsListed()

	/**
	 * The route is for administrators: an admin-setting attribute, never NoAdminRequired.
	 *
	 * @return void
	 */
	public function testANonAdministratorIsRefused(): void {
		$method = new \ReflectionMethod(objectOrMethod: FederationBroadcastsController::class, method: 'index');

		$this->assertCount(expectedCount: 1, haystack: $method->getAttributes(name: AuthorizedAdminSetting::class));
		$this->assertCount(expectedCount: 0, haystack: $method->getAttributes(name: NoAdminRequired::class));
		$this->assertStringNotContainsString(needle: '@NoAdminRequired', haystack: (string)$method->getDocComment());
	}//end testANonAdministratorIsRefused()
}//end class
