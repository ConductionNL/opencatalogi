<?php

/**
 * Tests for the fields a harvest feed save writes: type, conflict policy and overrides.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Harvest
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
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Harvest;

use OCA\OpenCatalogi\Service\Harvest\HarvestFeedFields;
use OCA\OpenCatalogi\Service\Harvest\HarvestFeedRefused;
use PHPUnit\Framework\TestCase;

/**
 * Policy and overrides become source fields; a stored feed reads back into the form's choices.
 */
class HarvestFeedFieldsTest extends TestCase {

	/**
	 * A table someone set in OpenRegister: more inputs than conflictReason.
	 *
	 * @var array<string, mixed>
	 */
	private const FOREIGN = [
		'hitPolicy' => 'FIRST',
		'inputs' => [['name' => 'conflictReason'], ['name' => 'schema']],
		'outputs' => [['name' => 'strategy']],
		'rules' => [],
	];

	/**
	 * A table set in OpenRegister is kept when the form sends overrides, and reads as foreign.
	 *
	 * @return void
	 */
	public function testAForeignTableIsKeptAndReadsAsForeign(): void {
		$conflicts = new HarvestFeedFields();

		$data   = ['conflictOverrides' => ['local-edited' => 'overlay']];
		$fields = $conflicts->conflictFields(data: $data, storedRules: self::FOREIGN, alwaysStrategy: false);
		$this->assertSame(expected: ['conflictRules' => self::FOREIGN], actual: $fields);

		$feed = $conflicts->describe(feed: ['conflictStrategy' => 'newest-wins', 'conflictRules' => self::FOREIGN]);
		$this->assertTrue(condition: $feed['conflictRulesForeign']);
		$this->assertSame(expected: 'manual-review', actual: $feed['conflictPolicy']);

	}//end testAForeignTableIsKeptAndReadsAsForeign()

	/**
	 * A compiled table reads back into the overrides it came from.
	 *
	 * @return void
	 */
	public function testACompiledTableReadsBack(): void {
		$conflicts = new HarvestFeedFields();
		$overrides = ['local-edited' => 'default', 'pre-existing-claim' => 'shadow-local'];

		$data      = ['conflictPolicy' => 'reject-on-conflict', 'conflictOverrides' => $overrides];
		$fields    = $conflicts->conflictFields(data: $data, storedRules: null, alwaysStrategy: true);
		$feed   = $conflicts->describe(feed: $fields);

		$this->assertSame(expected: 'reject', actual: $fields['conflictStrategy']);
		$this->assertSame(expected: 'reject-on-conflict', actual: $feed['conflictPolicy']);
		$this->assertSame(expected: $overrides, actual: $feed['conflictOverrides']);
		$this->assertFalse(condition: $feed['conflictRulesForeign']);

	}//end testACompiledTableReadsBack()

	/**
	 * A policy that is not a string, or overrides that are not a map, are refused on their field.
	 *
	 * @return void
	 */
	public function testMalformedChoicesAreRefused(): void {
		$conflicts = new HarvestFeedFields();
		$cases     = [
			'conflictPolicy' => ['conflictPolicy' => ['overlay']],
			'conflictOverrides' => ['conflictOverrides' => 'overlay'],
		];

		foreach ($cases as $field => $data) {
			try {
				$conflicts->conflictFields(data: $data, storedRules: null, alwaysStrategy: false);
				$this->fail(message: 'Expected a refusal on '.$field);
			} catch (HarvestFeedRefused $e) {
				$this->assertSame(expected: $field, actual: $e->field);
				$this->assertSame(expected: 422, actual: $e->status);
			}
		}

	}//end testMalformedChoicesAreRefused()
}//end class
