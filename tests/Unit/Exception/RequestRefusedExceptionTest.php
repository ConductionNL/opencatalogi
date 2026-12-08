<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Exception;

use OCA\OpenCatalogi\Exception\RequestRefusedException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RequestRefusedException::class)]
class RequestRefusedExceptionTest extends TestCase {
	public function testCarriesTheErrorAndStatus(): void {
		$e = new RequestRefusedException(error: 'Not allowed.', status: 403);

		$this->assertSame('Not allowed.', $e->error());
		$this->assertSame(403, $e->status());
		$this->assertSame('Not allowed.', $e->getMessage());
		$this->assertSame(403, $e->getCode());
	}
}
