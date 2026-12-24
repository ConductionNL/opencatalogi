<?php

/**
 * Unit tests for the RunsAsAnonymous trait: a read runs through OpenRegister's
 * runAsAnonymous() when the object service offers it, and directly when it does not.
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

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use Closure;
use OCA\OpenCatalogi\Service\RunsAsAnonymous;
use PHPUnit\Framework\TestCase;

/**
 * Exposes the trait's private static helper.
 */
final class RunsAsAnonymousProbe {
	use RunsAsAnonymous;

	/**
	 * Call asAnonymous().
	 *
	 * @param object  $objects The object service.
	 * @param Closure $read    The read.
	 *
	 * @return mixed What the read returns.
	 */
	public static function run(object $objects, Closure $read): mixed {
		return self::asAnonymous(objects: $objects, read: $read);
	}//end run()
}//end class

/**
 * Tests for RunsAsAnonymous.
 */
final class RunsAsAnonymousTest extends TestCase {
	/**
	 * A service with runAsAnonymous() runs the read through it.
	 *
	 * @return void
	 */
	public function testReadRunsThroughRunAsAnonymousWhenOffered(): void {
		$objects = new class {
			/**
			 * How often the switch was used.
			 *
			 * @var integer
			 */
			public int $calls = 0;

			/**
			 * Run the read as anonymous.
			 *
			 * @param Closure $read The read.
			 *
			 * @return mixed
			 */
			public function runAsAnonymous(Closure $read): mixed {
				$this->calls++;
				return ['anonymous' => $read()];
			}//end runAsAnonymous()
		};

		$result = RunsAsAnonymousProbe::run(objects: $objects, read: static fn (): string => 'rows');

		$this->assertSame(['anonymous' => 'rows'], $result);
		$this->assertSame(1, $objects->calls);
	}//end testReadRunsThroughRunAsAnonymousWhenOffered()

	/**
	 * A service without runAsAnonymous() runs the read as it is.
	 *
	 * @return void
	 */
	public function testReadRunsDirectlyWithoutTheSwitch(): void {
		$ran    = 0;
		$result = RunsAsAnonymousProbe::run(
			objects: new \stdClass(),
			read: static function () use (&$ran): string {
				$ran++;
				return 'rows';
			}
		);

		$this->assertSame('rows', $result);
		$this->assertSame(1, $ran);
	}//end testReadRunsDirectlyWithoutTheSwitch()
}//end class
