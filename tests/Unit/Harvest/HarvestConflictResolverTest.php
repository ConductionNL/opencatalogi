<?php

/**
 * Unit tests for the bulk resolution of harvest conflicts.
 *
 * @category Test
 * @package  Unit\Harvest
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
 */

declare(strict_types=1);

namespace Unit\Harvest;

use InvalidArgumentException;
use OCA\OpenCatalogi\Harvest\HarvestConflictResolver;
use OCA\OpenCatalogi\Harvest\OpenRegisterReader;
use PHPUnit\Framework\TestCase;

/**
 * Tests for HarvestConflictResolver.
 *
 * @covers \OCA\OpenCatalogi\Harvest\HarvestConflictResolver
 */
class HarvestConflictResolverTest extends TestCase {

	/**
	 * Two conflicts of two sources are each resolved with the action through their own source.
	 *
	 * @return void
	 */
	public function testAKeepOursSelectionOfTwoSourcesResolvesEachKey(): void {
		$reader = $this->createMock(OpenRegisterReader::class);
		$seen   = [];
		$reader->method('resolveRecord')->willReturnCallback(
			static function (int $sourceId, int $recordId, string $action) use (&$seen): array {
				$seen[] = [$sourceId, $recordId, $action];
				return ['ok' => true];
			}
		);

		$result = (new HarvestConflictResolver($reader))->resolve(['3:11', '7:20', '3:11'], 'keep-local');

		$this->assertSame([[3, 11, 'keep-local'], [7, 20, 'keep-local']], $seen);
		$this->assertSame(['settled' => ['3:11', '7:20'], 'failed' => []], $result);
	}

	/**
	 * A refused or malformed key is named with its reason and the others are still resolved.
	 *
	 * @return void
	 */
	public function testOneFailingKeyIsNamedAndTheRestAreResolved(): void {
		$reader = $this->createMock(OpenRegisterReader::class);
		$reader->method('resolveRecord')->willReturnCallback(
			static fn (int $sourceId, int $recordId, string $action): array => ($recordId === 12)
				? ['ok' => false, 'error' => 'You may not update this publication']
				: ['ok' => true]
		);

		$result = (new HarvestConflictResolver($reader))->resolve(['3:11', '3:12', 'nonsense', '4:13'], 'discard');

		$this->assertSame(['3:11', '4:13'], $result['settled']);
		$this->assertSame(
			[
				['key' => '3:12', 'error' => 'You may not update this publication'],
				['key' => 'nonsense', 'error' => 'Not a conflict key'],
			],
			$result['failed']
		);
	}

	/**
	 * A merge is decided one conflict at a time, so it is no bulk action.
	 *
	 * @return void
	 */
	public function testAMergeOrUnknownActionIsRefused(): void {
		$resolver = new HarvestConflictResolver($this->createMock(OpenRegisterReader::class));

		$this->expectException(InvalidArgumentException::class);
		$resolver->resolve(['3:11'], 'merge');
	}

	/**
	 * An empty selection is refused instead of answering an empty success.
	 *
	 * @return void
	 */
	public function testAnEmptySelectionIsRefused(): void {
		$resolver = new HarvestConflictResolver($this->createMock(OpenRegisterReader::class));

		$this->expectException(InvalidArgumentException::class);
		$resolver->resolve([], 'keep-local');
	}
}
