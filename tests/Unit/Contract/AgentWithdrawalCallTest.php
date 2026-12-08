<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Contract;

use OCA\OpenCatalogi\Contract\AgentWithdrawalCall;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AgentWithdrawalCall::class)]
class AgentWithdrawalCallTest extends TestCase {
	public function testHoldsTheActionIdsAndReason(): void {
		$call = new AgentWithdrawalCall(action: 'withdraw', ids: ['a', 'b'], reason: 'Published by mistake.');

		$this->assertSame('withdraw', $call->action);
		$this->assertSame(['a', 'b'], $call->ids);
		$this->assertSame('Published by mistake.', $call->reason);
	}
}
