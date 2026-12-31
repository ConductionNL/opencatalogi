<?php

/**
 * Unit tests for ReadingHost: what an attachment read asks of its host.
 *
 * @category Test
 * @package  Unit\BackgroundJob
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
 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
 */

declare(strict_types=1);

namespace Unit\BackgroundJob;

use OCA\OpenCatalogi\BackgroundJob\ReadingHost;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The host answers the file's MIME type and runs a read, in the system scope when there is one.
 */
class ReadingHostTest extends TestCase {
	/**
	 * A container that hands out the given root folder.
	 *
	 * @param IRootFolder $root The root folder.
	 *
	 * @return ContainerInterface
	 */
	private function containerWith(IRootFolder $root): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($root): object {
				if ($id === IRootFolder::class) {
					return $root;
				}

				throw new \RuntimeException('unavailable');
			}
		);

		return $container;
	}//end containerWith()

	/**
	 * A found file answers its MIME type; a missing node, a folder and a failing lookup answer null.
	 *
	 * @return void
	 */
	public function testTheMimeTypeIsKnownOnlyForAFile(): void {
		$file = $this->createMock(File::class);
		$file->method('getMimeType')->willReturn('application/pdf');
		$root = $this->createMock(IRootFolder::class);
		$root->method('getFirstNodeById')->willReturnMap([[1, $file], [2, null]]);

		$host = new ReadingHost(container: $this->containerWith(root: $root));

		$this->assertSame(expected: 'application/pdf', actual: $host->mimeType(fileId: 1));
		$this->assertNull(actual: $host->mimeType(fileId: 2));
		$this->assertNull(actual: (new ReadingHost(container: $this->createMock(ContainerInterface::class)))->mimeType(fileId: 1));
	}//end testTheMimeTypeIsKnownOnlyForAFile()

	/**
	 * Without OpenRegister's scope the read comes back as it is, and still runs.
	 *
	 * @return void
	 */
	public function testAReadRunsUnscopedWhenOpenRegisterOffersNoScope(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new \RuntimeException('unavailable'));
		$read = static fn (): string => 'read';

		$scoped = (new ReadingHost(container: $container))->inSystemScope(read: $read);

		$this->assertSame(expected: 'read', actual: $scoped());
	}//end testAReadRunsUnscopedWhenOpenRegisterOffersNoScope()
}//end class
