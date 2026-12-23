<?php

/**
 * Test helper: answer the OpenRegister configuration import on a mock.
 *
 * OpenRegisterAppImport calls importApp(AppImport) when the importer has it and
 * importFromApp(...) otherwise, so a mock must answer whichever one it carries.
 *
 * @category  Test
 * @package   Unit\Service
 * @author    Conduction <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 * @link      https://github.com/ConductionNL/opencatalogi
 */

declare(strict_types=1);

namespace Unit\Service;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;

trait StubsConfigurationImport {

	/**
	 * Make the mock answer an import with the callback, through either import method.
	 *
	 * @param MockObject $mock The ConfigurationService mock.
	 * @param callable $answer Receives (appId, data, version, force) and returns the result.
	 * @param InvocationOrder|null $expected Optional invocation count matcher.
	 *
	 * @return void
	 */
	private function stubImport(MockObject $mock, callable $answer, ?InvocationOrder $expected = null): void {
		$method = 'importFromApp';
		if (method_exists($mock, 'importApp') === true) {
			$method = 'importApp';
		}

		$matcher = $expected;
		if ($matcher === null) {
			$matcher = new \PHPUnit\Framework\MockObject\Rule\AnyInvokedCount();
		}

		$builder = $mock->expects($matcher)->method($method);

		$builder->willReturnCallback(
			static function (mixed ...$args) use ($answer, $method): array {
				if ($method === 'importApp') {
					$import = $args[0];
					return $answer($import->appId, $import->data, $import->version, $import->force);
				}

				return $answer(...$args);
			}
		);
	}//end stubImport()
}//end trait
