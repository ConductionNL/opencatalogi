<?php

/**
 * Unit tests for resolving document references to files.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\DocumentReferenceResolver;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for {@see DocumentReferenceResolver}.
 *
 * @covers \OCA\OpenCatalogi\Service\Publication\DocumentReferenceResolver
 */
class DocumentReferenceResolverTest extends TestCase {

	/**
	 * A resolver over a root folder holding file 42, `/alice/files/a.pdf`, a folder and alice's `Woo/b.pdf`.
	 *
	 * @return DocumentReferenceResolver
	 */
	private function resolver(): DocumentReferenceResolver {
		$byId = $this->file(name: 'by-id.pdf');
		$absolute = $this->file(name: 'a.pdf');
		$relative = $this->file(name: 'b.pdf');
		$folder = $this->createMock(originalClassName: Folder::class);

		$userFolder = $this->createMock(originalClassName: Folder::class);
		$userFolder->method('get')->willReturnCallback(
			callback: static function (string $path) use ($relative): mixed {
				if ($path === 'Woo/b.pdf') {
					return $relative;
				}

				throw new NotFoundException(message: $path);
			}
		);

		$root = $this->createMock(originalClassName: IRootFolder::class);
		$root->method('getFirstNodeById')->willReturnCallback(
			callback: static function (int $id) use ($byId): ?File {
				if ($id === 42) {
					return $byId;
				}

				return null;
			}
		);
		$root->method('get')->willReturnCallback(
			callback: static function (string $path) use ($absolute, $folder): mixed {
				$nodes = ['/alice/files/a.pdf' => $absolute, '/alice/files/map' => $folder];
				if (isset($nodes[$path]) === true) {
					return $nodes[$path];
				}

				throw new NotFoundException(message: $path);
			}
		);
		$root->method('getUserFolder')->willReturn(value: $userFolder);

		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(
			callback: static fn (string $text, array $parameters = []): string => vsprintf(format: $text, values: $parameters)
		);

		return new DocumentReferenceResolver(rootFolder: $root, l10n: $l10n);
	}//end resolver()

	/**
	 * A file with a name.
	 *
	 * @param string $name The name.
	 *
	 * @return File
	 */
	private function file(string $name): File {
		$file = $this->createMock(originalClassName: File::class);
		$file->method('getName')->willReturn(value: $name);

		return $file;
	}//end file()

	/**
	 * A file id, an absolute path and a path in the owner's files each name a file; a folder or nothing does not.
	 *
	 * @return void
	 */
	public function testEachReferenceFormResolves(): void {
		$resolver = $this->resolver();

		$this->assertSame(expected: 'by-id.pdf', actual: $resolver->resolve(reference: ' 42 ', owner: 'alice')?->getName());
		$this->assertSame(expected: 'a.pdf', actual: $resolver->resolve(reference: '/alice/files/a.pdf', owner: '')?->getName());
		$this->assertSame(expected: 'b.pdf', actual: $resolver->resolve(reference: '/Woo/b.pdf', owner: 'alice')?->getName());
		$this->assertNull(actual: $resolver->resolve(reference: '/alice/files/map', owner: ''));
		$this->assertNull(actual: $resolver->resolve(reference: '7', owner: 'alice'));
		$this->assertNull(actual: $resolver->resolve(reference: 'Woo/b.pdf', owner: ''));
		$this->assertNull(actual: $resolver->resolve(reference: '', owner: 'alice'));
	}//end testEachReferenceFormResolves()

	/**
	 * Every document is found in order, or the refusal names each missing one by its title or else its reference.
	 *
	 * @return void
	 */
	public function testResolveAllNamesEveryMissingDocument(): void {
		$resolver = $this->resolver();

		$files = $resolver->resolveAll(listings: [['document' => '42'], ['document' => 'Woo/b.pdf']], owner: 'alice');
		$this->assertSame(expected: ['by-id.pdf', 'b.pdf'], actual: array_map(callback: static fn (File $file): string => $file->getName(), array: $files));

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'these documents cannot be found: Besluit, /gone.pdf');
		$resolver->resolveAll(
			listings: [['document' => '42'], ['title' => 'Besluit', 'document' => '7'], ['title' => '', 'document' => '/gone.pdf']],
			owner: 'alice'
		);
	}//end testResolveAllNamesEveryMissingDocument()
}//end class
