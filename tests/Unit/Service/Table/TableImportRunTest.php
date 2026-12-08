<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service\Table;

use OCA\OpenCatalogi\Contract\TableFile;
use OCA\OpenCatalogi\Service\Table\TableImportRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TableImportRun::class)]
#[UsesClass(TableFile::class)]
class TableImportRunTest extends TestCase {
	public function testDefaultsToNoUserImporterOrSchema(): void {
		$file = new TableFile(path: '/tmp/a.csv', id: '1', name: 'a.csv');
		$run  = new TableImportRun(file: $file);

		$this->assertSame($file, $run->file);
		$this->assertNull($run->user);
		$this->assertNull($run->importedBy);
		$this->assertNull($run->schema);
	}

	public function testKeepsTheImporterAndSchema(): void {
		$schema = new \stdClass();
		$run    = new TableImportRun(file: new TableFile(path: '/tmp/b.csv', id: '2', name: 'b.csv'), importedBy: 'alice', schema: $schema);

		$this->assertSame('alice', $run->importedBy);
		$this->assertSame($schema, $run->schema);
	}
}
