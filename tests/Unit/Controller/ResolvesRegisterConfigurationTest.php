<?php

/**
 * Tests for the register configuration error answer.
 *
 * @category  Test
 * @package   OCA\OpenCatalogi\Tests\Unit\Controller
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

namespace OCA\OpenCatalogi\Tests\Unit\Controller;

use OCA\OpenCatalogi\Controller\ResolvesRegisterConfiguration;
use OCA\OpenRegister\Service\Resolver\Exception\MissingConfigException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use PHPUnit\Framework\TestCase;

/**
 * The 503 for a failed register lookup names a missing key and hides every other failure.
 */
class ResolvesRegisterConfigurationTest extends TestCase {
	/**
	 * Answer the trait's error response for a failure.
	 */
	private function answerFor(\Throwable $failure): JSONResponse {
		$host = new class() {
			use ResolvesRegisterConfiguration;

			public function answer(\Throwable $failure): JSONResponse {
				return $this->registerConfigErrorResponse($failure);
			}
		};

		return $host->answer($failure);
	}//end answerFor()

	public function testAnotherFailureIsAnsweredGenerically(): void {
		$response = $this->answerFor(new \RuntimeException('SQLSTATE[HY000] in /var/www/html/apps/openregister/lib/Db/Mapper.php'));

		self::assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		self::assertSame('register_not_configured', $response->getData()['error']);
		self::assertStringNotContainsString('SQLSTATE', $response->getData()['detail']);
		self::assertStringNotContainsString('/var/www', $response->getData()['detail']);
		self::assertSame(
			'The register for this page could not be loaded. Ask an administrator to check the OpenCatalogi settings.',
			$response->getData()['detail']
		);
	}//end testAnotherFailureIsAnsweredGenerically()

	public function testAMissingKeyIsStillNamed(): void {
		$response = $this->answerFor(new MissingConfigException(appId: 'opencatalogi', configKey: 'opencatalogi_register'));

		self::assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		self::assertStringContainsString('opencatalogi_register', $response->getData()['detail']);
	}//end testAMissingKeyIsStillNamed()
}//end class
