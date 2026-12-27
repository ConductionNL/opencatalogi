<?php

/**
 * Unit tests for the ResolvesRegisterConfiguration trait's app-config fallback.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Controller;

use OCA\OpenCatalogi\Controller\ResolvesRegisterConfiguration;
use OCA\OpenRegister\Service\Resolver\Exception\MissingConfigException;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

// OpenRegister's exception, when OpenRegister itself is not on the autoload path.
if (class_exists(MissingConfigException::class) === false) {
	require_once __DIR__ . '/../../Stubs/OpenRegister/Service/Resolver/Exception/MissingConfigException.php';
}

/**
 * Without a resolver that has resolveRegisterId() (OpenRegister 2.2 has none),
 * the trait reads the app config and names the empty key when one is missing.
 */
final class ResolvesRegisterConfigurationTest extends TestCase {
	/**
	 * A controller stand-in using the trait, whose container has no resolver
	 * and whose app config answers from the given map.
	 *
	 * @param array<string, string> $values The configured keys.
	 *
	 * @return object
	 */
	private function controller(array $values): object {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default=''): string => ($values[$key] ?? $default)
		);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($config): object {
				if ($id === IAppConfig::class) {
					return $config;
				}

				throw new RuntimeException('not registered: ' . $id);
			}
		);

		return new class($container) {
			use ResolvesRegisterConfiguration {
				resolveRegisterConfiguration as public;
				registerConfigErrorResponse as public;
			}

			/**
			 * @var string
			 */
			protected $appName = 'opencatalogi';

			/**
			 * @param ContainerInterface $container The server container.
			 */
			public function __construct(
				private ContainerInterface $container,
			) {
			}
		};
	}//end controller()

	/**
	 * Both keys set: the configured register and schema come back.
	 *
	 * @return void
	 */
	public function testConfiguredKeysAreReturned(): void {
		$controller = $this->controller(['theme_register' => '7', 'theme_schema' => '12']);

		$this->assertSame(
			['register' => '7', 'schema' => '12'],
			$controller->resolveRegisterConfiguration('theme_register', 'theme_schema')
		);
	}//end testConfiguredKeysAreReturned()

	/**
	 * An empty register key raises MissingConfigException naming that key.
	 *
	 * @return void
	 */
	public function testAnEmptyRegisterKeyIsNamed(): void {
		$controller = $this->controller(['theme_schema' => '12']);

		try {
			$controller->resolveRegisterConfiguration('theme_register', 'theme_schema');
			$this->fail('An empty register key must raise MissingConfigException.');
		} catch (MissingConfigException $e) {
			$this->assertSame('opencatalogi', $e->getAppId());
			$this->assertSame('theme_register', $e->getConfigKey());
		}
	}//end testAnEmptyRegisterKeyIsNamed()

	/**
	 * An empty schema key raises MissingConfigException naming that key, and
	 * the 503 the controllers answer names it and says how to fix it.
	 *
	 * @return void
	 */
	public function testAnEmptySchemaKeyIsNamedInTheResponse(): void {
		$controller = $this->controller(['theme_register' => '7']);

		try {
			$controller->resolveRegisterConfiguration('theme_register', 'theme_schema');
			$this->fail('An empty schema key must raise MissingConfigException.');
		} catch (MissingConfigException $e) {
			$this->assertSame('theme_schema', $e->getConfigKey());
			$response = $controller->registerConfigErrorResponse($e);
		}

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('register_not_configured', $response->getData()['error']);
		$this->assertStringContainsString('theme_schema', $response->getData()['detail']);
		$this->assertStringContainsString('setup wizard', $response->getData()['detail']);
	}//end testAnEmptySchemaKeyIsNamedInTheResponse()

	/**
	 * Any other resolver failure is answered with its own message only.
	 *
	 * @return void
	 */
	public function testAnotherFailureKeepsItsMessage(): void {
		$response = $this->controller([])->registerConfigErrorResponse(new RuntimeException('OpenRegister unavailable'));

		$this->assertSame('OpenRegister unavailable', $response->getData()['detail']);
	}//end testAnotherFailureKeepsItsMessage()
}//end class
