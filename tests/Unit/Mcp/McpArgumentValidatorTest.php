<?php

/**
 * Unit tests for McpArgumentValidator::draftFields(): a theme list holds only non-empty ids.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-write-actions-are-curated-tools-with-allow-listed-properties-req-007
 */

declare(strict_types=1);

namespace Unit\Mcp;

use OCA\OpenCatalogi\Mcp\McpArgumentValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for McpArgumentValidator.
 */
#[CoversClass(McpArgumentValidator::class)]
final class McpArgumentValidatorTest extends TestCase {

	public function testAThemeListWithAnEmptyOrNonTextIdIsRefused(): void {
		$validator = new McpArgumentValidator();
		$refusal = ['error' => ['code' => 'invalid_arguments', 'message' => 'Field "themes" must be a list of ids.']];

		$this->assertSame($refusal, $validator->draftFields(['title' => 'Besluit', 'themes' => ['t1', '  ']]));
		$this->assertSame($refusal, $validator->draftFields(['title' => 'Besluit', 'themes' => ['t1', 7]]));
	}

	public function testAThemeListIsTrimmedAndDeduplicated(): void {
		$this->assertSame(
			['fields' => ['title' => 'Besluit', 'themes' => ['t1', 't2']]],
			(new McpArgumentValidator())->draftFields(['title' => ' Besluit ', 'themes' => [' t1', 't2', 't1 ']])
		);
	}

	public function testAFieldOfTheWrongShapeIsRefused(): void {
		$validator = new McpArgumentValidator();

		$this->assertSame(
			['error' => ['code' => 'invalid_arguments', 'message' => 'Field "themes" must be a list of ids.']],
			$validator->draftFields(['title' => 'Besluit', 'themes' => 't1'])
		);
		$this->assertSame(
			['error' => ['code' => 'invalid_arguments', 'message' => 'Field "title" must be text.']],
			$validator->draftFields(['title' => ['Besluit']])
		);
	}

	public function testAnIdListUpToTheMaximumIsAcceptedAfterTrimmingAndDeduplicating(): void {
		$validator = new McpArgumentValidator();

		$this->assertSame(['ids' => ['p1', 'p2']], $validator->publicationIds([' p1', 'p2', 'p1 '], 2));
		$this->assertSame(
			['error' => ['code' => 'invalid_arguments', 'message' => 'At most 2 publications can be published in one call.']],
			$validator->publicationIds(['p1', 'p2', 'p3'], 2)
		);
	}
}//end class
