<?php

/**
 * Makes a mocked OpenRegister ConfigurationService answer the import API the installed version offers.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Support;

use PHPUnit\Framework\MockObject\MockObject;

/**
 * With a real OpenRegister installed, OpenRegisterAppImport calls importApp(), which a mock answers
 * with null; without one it calls importFromApp(). A test stubs importFromApp(), so this forwards
 * importApp() to it and the test reads the same on both.
 */
final class ImporterMock {

	/**
	 * Forward importApp() to the mock's importFromApp() when the mocked class has importApp().
	 *
	 * @param MockObject $importer The mocked ConfigurationService.
	 *
	 * @return MockObject The same mock.
	 */
	public static function forwarding(MockObject $importer): MockObject {
		if (method_exists($importer, 'importApp') === false) {
			return $importer;
		}

		$importer->method('importApp')->willReturnCallback(
			static fn (object $import): mixed => $importer->importFromApp($import->appId, $import->data, $import->version, $import->force)
		);

		return $importer;
	}//end forwarding()
}//end class
