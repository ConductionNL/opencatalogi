<?php

/**
 * Unit tests for AgentTaskActions.
 *
 * @category Test
 * @package  Unit\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\AgentTaskActions;
use OCA\OpenCatalogi\Service\Publication\PublicationTakeDown;
use OCA\OpenCatalogi\Service\Publication\PublicationTakeDownRefused;
use OCA\OpenCatalogi\Service\Publication\PublicationTakeDownRequest;
use OCA\OpenCatalogi\Service\Publication\PublishTransition;
use OCA\OpenCatalogi\Service\Publication\WithdrawalReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * An approved agent task withdraws or archives as the signed-in user and
 * answers with a short word for how it ended.
 *
 * @covers \OCA\OpenCatalogi\Service\Publication\AgentTaskActions
 * @uses \OCA\OpenCatalogi\Service\Publication\PublicationTakeDownRefused
 * @uses \OCA\OpenCatalogi\Service\Publication\PublicationTakeDownRequest
 * @uses \OCA\OpenCatalogi\Service\Publication\WithdrawalReason
 */
class AgentTaskActionsTest extends TestCase {

	/**
	 * The withdraw button's path.
	 *
	 * @var PublicationTakeDown&MockObject
	 */
	private PublicationTakeDown&MockObject $takeDown;

	/**
	 * The lifecycle transitions.
	 *
	 * @var PublishTransition&MockObject
	 */
	private PublishTransition&MockObject $transition;

	/**
	 * The actions under test.
	 *
	 * @var AgentTaskActions
	 */
	private AgentTaskActions $actions;

	/**
	 * Build the actions over mocked take-down and transition services.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->takeDown   = $this->createMock(originalClassName: PublicationTakeDown::class);
		$this->transition = $this->createMock(originalClassName: PublishTransition::class);
		$this->actions    = new AgentTaskActions($this->takeDown, $this->transition);
	}//end setUp()

	/**
	 * A request to withdraw publication p-1.
	 *
	 * @return PublicationTakeDownRequest
	 */
	private function request(): PublicationTakeDownRequest {
		return new PublicationTakeDownRequest(
			id: 'p-1',
			properties: ['title' => 'Home'],
			why: new WithdrawalReason(reason: 'duplicate', actor: 'alice')
		);
	}//end request()

	/**
	 * A withdrawal that goes through is reported as withdrawn, and the request is passed on as is.
	 *
	 * @return void
	 */
	public function testWithdrawReportsWithdrawn(): void {
		$request = $this->request();
		$this->takeDown->expects($this->once())->method('withdraw')->with(request: $request)->willReturn([]);

		$this->assertSame(expected: 'withdrawn', actual: $this->actions->withdraw(request: $request));
	}//end testWithdrawReportsWithdrawn()

	/**
	 * A refused withdrawal answers with the take-down's own reason.
	 *
	 * @param string $reason The refusal reason.
	 *
	 * @return void
	 */
	#[DataProvider('refusalReasons')]
	public function testWithdrawAnswersWithTheRefusalReason(string $reason): void {
		$this->takeDown->method('withdraw')->willThrowException(
			new PublicationTakeDownRefused(reason: $reason, state: 'draft')
		);

		$this->assertSame(expected: $reason, actual: $this->actions->withdraw(request: $this->request()));
	}//end testWithdrawAnswersWithTheRefusalReason()

	/**
	 * The reasons a take-down refuses with.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function refusalReasons(): array {
		return [
			'wrong state' => [PublicationTakeDownRefused::WRONG_STATE],
			'not saved'   => [PublicationTakeDownRefused::NOT_SAVED],
			'unstored'    => [PublicationTakeDownRefused::UNSTORED],
		];
	}//end refusalReasons()

	/**
	 * An archive that goes through is reported as archived, for the given publication.
	 *
	 * @return void
	 */
	public function testArchiveReportsArchived(): void {
		$this->transition->expects($this->once())->method('archive')->with(id: 'p-1')->willReturn(new \stdClass());

		$this->assertSame(expected: 'archived', actual: $this->actions->archive(id: 'p-1'));
	}//end testArchiveReportsArchived()

	/**
	 * Any failure of the lifecycle transition is reported as not archived, never thrown.
	 *
	 * @return void
	 */
	public function testArchiveReportsNotArchivedWhenTheLifecycleRefuses(): void {
		$this->transition->method('archive')->willThrowException(new RuntimeException('not allowed from draft'));

		$this->assertSame(expected: 'not_archived', actual: $this->actions->archive(id: 'p-1'));
	}//end testArchiveReportsNotArchivedWhenTheLifecycleRefuses()
}//end class
