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
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The 503 for a failed register lookup names a missing key and hides every other failure.
 */
class ResolvesRegisterConfigurationTest extends TestCase {
	/**
	 * Answer the trait's error response for a failure.
	 *
	 * @param \Throwable $failure The failure.
	 *
	 * @return JSONResponse
	 */
	private function answerFor(\Throwable $failure): JSONResponse {
		$host = new class() {
			use ResolvesRegisterConfiguration;

			/**
			 * Expose the trait's private answer.
			 *
			 * @param \Throwable $failure The failure.
			 *
			 * @return JSONResponse
			 */
			public function answer(\Throwable $failure): JSONResponse {
				return $this->registerConfigErrorResponse(e: $failure);
			}
		};

		return $host->answer(failure: $failure);
	}//end answerFor()

	/**
	 * Any failure other than a missing key is answered with the fixed message.
	 *
	 * @return void
	 */
	public function testAnotherFailureIsAnsweredGenerically(): void {
		$response = $this->answerFor(failure: new \RuntimeException('SQLSTATE[HY000] in /var/www/html/apps/openregister/lib/Db/Mapper.php'));

		self::assertSame(expected: Http::STATUS_SERVICE_UNAVAILABLE, actual: $response->getStatus());
		self::assertSame(expected: 'register_not_configured', actual: $response->getData()['error']);
		self::assertSame(
			expected: 'The register for this page could not be loaded. Ask an administrator to check the OpenCatalogi settings.',
			actual: $response->getData()['detail']
		);
	}//end testAnotherFailureIsAnsweredGenerically()

	/**
	 * A missing config key is still named in the answer.
	 *
	 * @return void
	 */
	public function testAMissingKeyIsStillNamed(): void {
		$response = $this->answerFor(failure: new MissingConfigException(appId: 'opencatalogi', configKey: 'opencatalogi_register'));

		self::assertSame(expected: Http::STATUS_SERVICE_UNAVAILABLE, actual: $response->getStatus());
		self::assertStringContainsString(needle: 'opencatalogi_register', haystack: $response->getData()['detail']);
	}//end testAMissingKeyIsStillNamed()

	/**
	 * A host that declares a logger and a translator logs the failure and answers
	 * with the translated text, never the failure's own text.
	 *
	 * @return void
	 */
	public function testAHostWithLoggerAndTranslatorLogsAndTranslates(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects(self::once())->method('error')->with(self::stringContains(string: '/var/www/secret'));
		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturn('translated');

		$host = new class($logger, $l10n) {
			use ResolvesRegisterConfiguration;

			/**
			 * Hold the controller's own logger and translator.
			 *
			 * @param LoggerInterface $logger The logger.
			 * @param IL10N           $l10n   The translator.
			 */
			public function __construct(private readonly LoggerInterface $logger, private readonly IL10N $l10n) {
			}

			/**
			 * Expose the trait's private answer.
			 *
			 * @param \Throwable $failure The failure.
			 *
			 * @return JSONResponse
			 */
			public function answer(\Throwable $failure): JSONResponse {
				return $this->registerConfigErrorResponse(e: $failure);
			}
		};

		$response = $host->answer(failure: new \RuntimeException('failed in /var/www/secret'));

		self::assertSame(expected: Http::STATUS_SERVICE_UNAVAILABLE, actual: $response->getStatus());
		self::assertSame(expected: 'translated', actual: $response->getData()['detail']);
	}//end testAHostWithLoggerAndTranslatorLogsAndTranslates()
}//end class
