<?php

/**
 * The container of an installed Nextcloud with OpenRegister, or a skipped test.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/tasks.md#task-2.4
 */

declare(strict_types=1);

namespace Unit\Support;

use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Hands a test the server container when this app runs inside an installed
 * Nextcloud with OpenRegister enabled, so the test can read rows back through
 * OpenRegister's own mappers instead of a double of them.
 *
 * A pure-unit run (no Nextcloud tree, or a tree that was never installed, see
 * tests/bootstrap.php) skips the test with the reason, so the suite stays green
 * where there is no database and the proof runs where there is one.
 */
final class InstalledOpenRegister {

	/**
	 * OpenRegister's audit trail mapper.
	 *
	 * @var string
	 */
	public const AUDIT_MAPPER = 'OCA\\OpenRegister\\Db\\AuditTrailMapper';

	/**
	 * The server container, or a skip naming why there is none.
	 *
	 * @param TestCase $test The test that needs it.
	 *
	 * @return ContainerInterface The container.
	 */
	public static function container(TestCase $test): ContainerInterface {
		$server = null;
		if (class_exists('OC', false) === true && isset(\OC::$server) === true) {
			$server = \OC::$server;
		}

		if ($server instanceof ContainerInterface === false || class_exists(self::AUDIT_MAPPER) === false) {
			$test->markTestSkipped(
				'Needs an installed Nextcloud with OpenRegister enabled: this test reads the audit trail back through OpenRegister\'s AuditTrailMapper.'
			);
		}

		try {
			$apps = $server->get(IAppManager::class);
			$enabled = $apps->isEnabledForAnyone('openregister') === true && $apps->isEnabledForAnyone('opencatalogi') === true;
			$server->get(self::AUDIT_MAPPER);
		} catch (Throwable $e) {
			$test->markTestSkipped('OpenRegister\'s AuditTrailMapper cannot be resolved: ' . $e->getMessage());
		}

		if ($enabled === false) {
			$test->markTestSkipped('Needs OpenRegister and OpenCatalogi enabled on the installed Nextcloud: the test writes through their registers.');
		}

		return $server;
	}//end container()
}//end class
