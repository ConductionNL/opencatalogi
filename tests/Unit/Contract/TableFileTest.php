<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Contract;

use OCA\OpenCatalogi\Contract\TableFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TableFile::class)]
final class TableFileTest extends TestCase {

	public function testItCarriesThePathIdAndName(): void {
		$file = new TableFile(path: '/admin/files/a.csv', id: '12', name: 'a.csv');
		self::assertSame('/admin/files/a.csv', $file->path);
		self::assertSame('12', $file->id);
		self::assertSame('a.csv', $file->name);
	}
}
