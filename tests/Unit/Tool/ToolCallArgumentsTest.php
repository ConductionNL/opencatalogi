<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Tool;

use OCA\OpenCatalogi\Tool\ToolCallArguments;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A call target whose parameters exercise every casting branch.
 */
final class ToolCallArgumentsTarget {
	/**
	 * Typed and untyped parameters, with and without defaults.
	 *
	 * @param int $count A count.
	 * @param float $ratio A ratio.
	 * @param bool $flag A flag.
	 * @param mixed $loose An untyped value.
	 * @param int|string $either A union-typed value.
	 * @param string $label A label with a default.
	 * @param int|null $nullable A nullable value without a default.
	 *
	 * @return void
	 */
	public function call(int $count, float $ratio, bool $flag, $loose, int|string $either, string $label = 'fallback', ?int $nullable = null): void {
	}
}

/**
 * Positional tool-call arguments are cast to the called method's parameter types.
 */
#[CoversClass(ToolCallArguments::class)]
final class ToolCallArgumentsTest extends TestCase {
	public function testPositionalArgumentsAreCastToParameterTypes(): void {
		$result = (new ToolCallArguments())->forCall(
			target: new ToolCallArgumentsTarget(),
			method: 'call',
			arguments: ['7', '2.5', 'true', '  raw ', '42', 'null', null]
		);

		$this->assertSame([7, 2.5, true, '  raw ', '42', 'fallback', null], $result);
	}

	public function testNullWithoutDefaultStaysNull(): void {
		$target = new class {
			/**
			 * @param int $required A required value.
			 * @return void
			 */
			public function call(int $required): void {
			}
		};

		$this->assertSame([null], (new ToolCallArguments())->forCall(target: $target, method: 'call', arguments: ['null']));
	}

	public function testFalseyBoolStringBecomesFalse(): void {
		$result = (new ToolCallArguments())->forCall(
			target: new ToolCallArgumentsTarget(),
			method: 'call',
			arguments: ['0', '0', 'no', 1, 3]
		);

		$this->assertSame([0, 0.0, false, 1, 3], array_slice($result, 0, 5));
	}

	public function testNamedArgumentsPassThroughUntouched(): void {
		$named = ['count' => '7', 'flag' => 'yes'];

		$this->assertSame($named, (new ToolCallArguments())->forCall(target: new ToolCallArgumentsTarget(), method: 'call', arguments: $named));
	}
}
