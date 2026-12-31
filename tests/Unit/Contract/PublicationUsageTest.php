<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Contract;

use OCA\OpenCatalogi\Contract\PublicationUsage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PublicationUsage::class)]
class PublicationUsageTest extends TestCase {
	public function testHoldsThePublicationKindAndCatalog(): void {
		$usage = new PublicationUsage(publicationId: 'p-1', kind: 'download', catalog: 'main');

		$this->assertSame('p-1', $usage->publicationId);
		$this->assertSame('download', $usage->kind);
		$this->assertSame('main', $usage->catalog);
	}

	public function testTheCatalogIsOptionalAndDefaultsToNone(): void {
		$usage = new PublicationUsage(publicationId: 'p-2', kind: 'view');

		$this->assertSame('view', $usage->kind);
		$this->assertNull($usage->catalog);
	}
}
