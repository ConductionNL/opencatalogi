<?php

/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use OCA\OpenCatalogi\Service\EmptyValuePruner;
use PHPUnit\Framework\TestCase;

/**
 * Pins what the public answer's pruner drops and the one empty value it keeps:
 * a publication's `@self.files`, `[]` when it has no files (opt-in-files-extend).
 */
final class EmptyValuePrunerTest extends TestCase {

	/**
	 * Null, '' and [] go; 0, false and '0' stay.
	 *
	 * @return void
	 */
	public function testEmptyValuesGoAndMeaningfulFalsyValuesStay(): void {
		$pruned = (new EmptyValuePruner())->stripEmptyValues(
			data: ['a' => null, 'b' => '', 'c' => [], 'd' => 0, 'e' => false, 'f' => '0', 'g' => ['x' => null, 'y' => 1]]
		);

		$this->assertSame(['d' => 0, 'e' => false, 'f' => '0', 'g' => ['y' => 1]], $pruned);
	}

	/**
	 * A publication without files keeps `@self.files: []`.
	 *
	 * @return void
	 */
	public function testAPublicationWithoutFilesKeepsAnEmptyFilesList(): void {
		$pruned = (new EmptyValuePruner())->stripEmptyValues(
			data: ['title' => 'Zonder bijlagen', 'keywords' => [], '@self' => ['id' => 'u-1', 'files' => [], 'folder' => null]]
		);

		$this->assertSame(['title' => 'Zonder bijlagen', '@self' => ['id' => 'u-1', 'files' => []]], $pruned);
	}

	/**
	 * A publication with files keeps its file IDs.
	 *
	 * @return void
	 */
	public function testAPublicationWithFilesKeepsItsFileIds(): void {
		$pruned = (new EmptyValuePruner())->stripEmptyValues(data: ['@self' => ['id' => 'u-2', 'files' => [111, 110]]]);

		$this->assertSame(['@self' => ['id' => 'u-2', 'files' => [111, 110]]], $pruned);
	}

	/**
	 * An empty `files` outside `@self` is pruned like any other empty value.
	 *
	 * @return void
	 */
	public function testAnEmptyFilesKeyOutsideSelfStillGoes(): void {
		$pruned = (new EmptyValuePruner())->stripEmptyValues(data: ['files' => [], 'title' => 't']);

		$this->assertSame(['title' => 't'], $pruned);
	}
}
