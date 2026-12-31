<?php

/**
 * Tests for TableImportMessages.
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Table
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
 * @spec openspec/changes/data-file-import-failure-alert/tasks.md#1.4
 */

declare(strict_types=1);

namespace Unit\Service\Table;

use OCA\OpenCatalogi\Service\Table\TableImportMessages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Pins how a refused row, a failed state and an exception are worded as a table's last error.
 */
#[CoversClass(TableImportMessages::class)]
class TableImportMessagesTest extends TestCase
{
    /**
     * Build a preview double that answers the getters the messages read.
     *
     * @param array<string, mixed>|null $report   The import report
     * @param int                       $toRefuse The number of rows to refuse
     * @param string                    $state    The state
     * @param int                       $failed   The failed count
     *
     * @return object
     */
    private function preview(?array $report=[], int $toRefuse=0, string $state='ready', int $failed=0): object
    {
        return new class ($report, $toRefuse, $state, $failed) extends stdClass {
            /**
             * Hold the answers.
             *
             * @param array<string, mixed>|null $report   The report
             * @param int                       $toRefuse Rows to refuse
             * @param string                    $state    The state
             * @param int                       $failed   Failed count
             */
            public function __construct(
                private readonly ?array $report,
                private readonly int $toRefuse,
                private readonly string $state,
                private readonly int $failed
            ) {
            }

            /**
             * The report.
             *
             * @return array<string, mixed>|null
             */
            public function getReport(): ?array
            {
                return $this->report;
            }

            /**
             * Rows to refuse.
             *
             * @return int
             */
            public function getToRefuse(): int
            {
                return $this->toRefuse;
            }

            /**
             * The state.
             *
             * @return string
             */
            public function getState(): string
            {
                return $this->state;
            }

            /**
             * The failed count.
             *
             * @return int
             */
            public function getFailed(): int
            {
                return $this->failed;
            }
        };
    }

    /**
     * The first refused row is named with its row number and reason, ahead of any state failure.
     *
     * @return void
     */
    public function testFirstRefusedRowIsNamedBeforeAnyStateFailure(): void
    {
        $preview = $this->preview(
            report: ['refusals' => [['row' => 7, 'reason' => 'Missing title'], ['row' => 9, 'reason' => 'Bad date']]],
            toRefuse: 2,
            state: 'failed'
        );

        $this->assertSame(expected: 'Row 7: Missing title', actual: (new TableImportMessages())->firstFailure(preview: $preview));
    }

    /**
     * A refusal without a reason or a row number still gives a readable line.
     *
     * @return void
     */
    public function testARefusalWithoutDetailStillReads(): void
    {
        $preview = $this->preview(report: ['refusals' => [[]]]);

        $this->assertSame(expected: 'Row 0: refused', actual: (new TableImportMessages())->firstFailure(preview: $preview));
    }

    /**
     * Rows to refuse without a refusal entry report the count.
     *
     * @return void
     */
    public function testRowsToRefuseReportTheirCount(): void
    {
        $this->assertSame(
            expected: 'The import refused 3 rows.',
            actual: (new TableImportMessages())->firstFailure(preview: $this->preview(toRefuse: 3))
        );
    }

    /**
     * A failed state gives the report's error, or a generic line without one.
     *
     * @return void
     */
    public function testFailedStateGivesTheReportErrorOrAGenericLine(): void
    {
        $subject = new TableImportMessages();

        $this->assertSame(
            expected: 'Disk full',
            actual: $subject->firstFailure(preview: $this->preview(report: ['error' => 'Disk full'], state: 'failed'))
        );
        $this->assertSame(
            expected: 'The import failed.',
            actual: $subject->firstFailure(preview: $this->preview(report: null, failed: 2))
        );
    }

    /**
     * A clean preview has no failure.
     *
     * @return void
     */
    public function testACleanPreviewHasNoFailure(): void
    {
        $this->assertNull(actual: (new TableImportMessages())->firstFailure(preview: $this->preview()));
    }

    /**
     * An exception message is trimmed, never empty and at most 2000 characters.
     *
     * @return void
     */
    public function testErrorTextIsTrimmedNeverEmptyAndCapped(): void
    {
        $subject = new TableImportMessages();

        $this->assertSame(expected: 'Boom', actual: $subject->errorText(message: "  Boom \n"));
        $this->assertSame(expected: 'The import failed.', actual: $subject->errorText(message: '   '));
        $this->assertSame(expected: 2000, actual: mb_strlen($subject->errorText(message: str_repeat('é', 2500))));
    }
}
