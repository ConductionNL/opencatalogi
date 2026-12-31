<?php

/**
 * Unit tests for RetentionEvaluator.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\OpenCatalogi\Service\RetentionEvaluator;
use OCA\OpenCatalogi\Service\RetentionHotspotHold;
use OCA\OpenCatalogi\Service\RetentionRun;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The evaluator counts each outcome, plans on a dry run, saves only on a real run, and skips an unconfigured run.
 */
#[CoversClass(RetentionEvaluator::class)]
final class RetentionEvaluatorTest extends TestCase {

	/**
	 * A date relative to today, in the ISO form the publications store.
	 *
	 * @param string $modifier The relative modifier, for example '-5 days'.
	 *
	 * @return string The date.
	 */
	private function date(string $modifier): string {
		return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify($modifier)->format(DATE_ATOM);
	}//end date()

	/**
	 * A run over an object service that returns the rows and records every save.
	 *
	 * @param array<int, array<string, mixed>> $rows The candidate publications.
	 * @param array<int, array<string, mixed>> $saves Receives every saved publication.
	 *
	 * @return RetentionRun The run.
	 */
	private function makeRun(array $rows, array &$saves): RetentionRun {
		$service = new class ($rows, $saves) {

			/**
			 * @param array<int, array<string, mixed>> $rows The rows.
			 * @param array<int, array<string, mixed>> $saves The saves, by reference.
			 */
			public function __construct(private array $rows, private array &$saves) {
			}

			/**
			 * @param array<string, mixed> $query The query.
			 * @param bool $_rbac Ignored.
			 * @param bool $_multitenancy Ignored.
			 *
			 * @return array<string, mixed>
			 */
			public function searchObjectsPaginated(array $query, bool $_rbac = true, bool $_multitenancy = true): array {
				return ['results' => $this->rows];
			}

			/**
			 * @param array<string, mixed> $object The object.
			 * @param mixed $options Ignored.
			 * @param bool $_rbac Ignored.
			 * @param bool $_multitenancy Ignored.
			 *
			 * @return array<string, mixed>
			 */
			public function saveObject(array $object, mixed $options = null, bool $_rbac = true, bool $_multitenancy = true): array {
				$this->saves[] = $object;
				return $object;
			}
		};

		return new RetentionRun(objectService: $service, register: '1', schema: '2');
	}//end makeRun()

	/**
	 * The evaluator under test.
	 *
	 * @param LoggerInterface|null $logger The logger.
	 *
	 * @return RetentionEvaluator The evaluator.
	 */
	private function evaluator(?LoggerInterface $logger = null): RetentionEvaluator {
		return new RetentionEvaluator(
			windowDays: static fn (): int => 30,
			decide: static fn (array $data, string $decision, string $note): array => $data + ['decided' => $decision],
			hotspots: new RetentionHotspotHold(config: $this->createMock(originalClassName: IAppConfig::class)),
			logger: ($logger ?? $this->createMock(originalClassName: LoggerInterface::class))
		);
	}//end evaluator()

	/**
	 * An unconfigured run logs and returns zero counts.
	 *
	 * @return void
	 */
	public function testAnUnconfiguredRunLogsAndCountsNothing(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('info');

		$result = $this->evaluator(logger: $logger)->evaluate(run: null, dryRun: false);

		$this->assertSame(expected: ['expiringSoon' => 0, 'reviewRequired' => 0, 'depublished' => 0, 'archived' => 0], actual: $result);
	}//end testAnUnconfiguredRunLogsAndCountsNothing()

	/**
	 * A dry run counts every outcome and plans the actions, but saves nothing.
	 *
	 * @return void
	 */
	public function testADryRunPlansTheOutcomesAndSavesNothing(): void {
		$saves = [];
		$run = $this->makeRun(
			rows: [
				['id' => 'soon', 'title' => 'Soon', 'retentionExpiresAt' => $this->date(modifier: '+5 days')],
				['id' => 'review', 'title' => 'Review', 'retentionExpiresAt' => $this->date(modifier: '-5 days')],
				['id' => 'depub', 'title' => 'Depub', 'retentionExpiresAt' => $this->date(modifier: '-5 days'), 'retentionAction' => 'depublish'],
				['id' => 'no-expiry', 'title' => 'None'],
			],
			saves: $saves
		);

		$result = $this->evaluator()->evaluate(run: $run, dryRun: true);

		$this->assertSame(expected: 1, actual: $result['expiringSoon']);
		$this->assertSame(expected: 1, actual: $result['reviewRequired']);
		$this->assertSame(expected: 1, actual: $result['depublished']);
		$this->assertSame(expected: 0, actual: $result['archived']);
		$this->assertSame(
			expected: [
				['id' => 'soon', 'title' => 'Soon', 'action' => 'expiringSoon'],
				['id' => 'review', 'title' => 'Review', 'action' => 'reviewRequired'],
				['id' => 'depub', 'title' => 'Depub', 'action' => 'depublished'],
			],
			actual: $result['planned']
		);
		$this->assertSame(expected: [], actual: $saves);
	}//end testADryRunPlansTheOutcomesAndSavesNothing()

	/**
	 * A real run stamps a publication that only needs review and withdraws one whose action is depublish, without a plan.
	 *
	 * @return void
	 */
	public function testARealRunSavesTheStampAndTheWithdrawal(): void {
		$saves = [];
		$run = $this->makeRun(
			rows: [
				['id' => 'review', 'retentionExpiresAt' => $this->date(modifier: '-5 days')],
				['id' => 'depub', 'retentionExpiresAt' => $this->date(modifier: '-5 days'), 'retentionAction' => 'depublish'],
			],
			saves: $saves
		);

		$result = $this->evaluator()->evaluate(run: $run, dryRun: false);

		$this->assertArrayNotHasKey(key: 'planned', array: $result);
		$this->assertSame(expected: 2, actual: count($saves));
		$this->assertArrayHasKey(key: 'retentionLastEvaluatedAt', array: $saves[0]);
		$this->assertSame(expected: 'auto-depublish', actual: $saves[1]['decided']);
	}//end testARealRunSavesTheStampAndTheWithdrawal()

	/**
	 * A publication already evaluated today is neither counted nor saved again.
	 *
	 * @return void
	 */
	public function testAPublicationEvaluatedTodayIsSkipped(): void {
		$saves = [];
		$run = $this->makeRun(
			rows: [['id' => 'done', 'retentionExpiresAt' => $this->date(modifier: '-5 days'), 'retentionLastEvaluatedAt' => $this->date(modifier: '+0 days')]],
			saves: $saves
		);

		$result = $this->evaluator()->evaluate(run: $run, dryRun: false);

		$this->assertSame(expected: 0, actual: ($result['reviewRequired'] + $result['depublished'] + $result['archived'] + $result['expiringSoon']));
		$this->assertSame(expected: [], actual: $saves);
	}//end testAPublicationEvaluatedTodayIsSkipped()
}//end class
