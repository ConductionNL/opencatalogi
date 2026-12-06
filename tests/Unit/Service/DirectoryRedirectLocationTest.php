<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 * @author   Conduction B.V. <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://www.conduction.nl
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\DirectoryService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * A redirect's target is resolved to an absolute URL before it is validated and followed.
 *
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
 */
class DirectoryRedirectLocationTest extends TestCase {

	/**
	 * Resolve a Location header against the URL that answered it.
	 *
	 * @param string $location The Location header.
	 * @param string $current  The URL that answered.
	 *
	 * @return string The absolute URL.
	 */
	private function resolve(string $location, string $current): string {
		$method = new ReflectionMethod(objectOrMethod: DirectoryService::class, method: 'absoluteLocation');
		return (string)$method->invoke(null, $location, $current);
	}//end resolve()

	/**
	 * An absolute Location is followed as it is.
	 *
	 * @return void
	 */
	public function testAnAbsoluteLocationIsKept(): void {
		$this->assertSame(
			expected: 'https://elsewhere.example/api/directory',
			actual: $this->resolve(location: 'https://elsewhere.example/api/directory', current: 'https://peer.example/api')
		);
	}//end testAnAbsoluteLocationIsKept()

	/**
	 * A relative Location keeps the answering URL's scheme, host and port.
	 *
	 * @return void
	 */
	public function testARelativeLocationKeepsSchemeHostAndPort(): void {
		$this->assertSame(
			expected: 'http://peer.example:8080/apps/opencatalogi/api/directory',
			actual: $this->resolve(location: '/apps/opencatalogi/api/directory', current: 'http://peer.example:8080/index.php/old')
		);
	}//end testARelativeLocationKeepsSchemeHostAndPort()

	/**
	 * A Location without a leading slash is taken from the root.
	 *
	 * @return void
	 */
	public function testALocationWithoutASlashIsTakenFromTheRoot(): void {
		$this->assertSame(
			expected: 'https://peer.example/directory',
			actual: $this->resolve(location: 'directory', current: 'https://peer.example/api/old')
		);
	}//end testALocationWithoutASlashIsTakenFromTheRoot()
}//end class
