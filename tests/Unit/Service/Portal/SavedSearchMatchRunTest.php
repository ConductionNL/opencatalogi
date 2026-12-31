<?php

/**
 * Tests for SavedSearchMatchRun.
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Portal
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
 * @spec openspec/changes/saved-searches-and-alerts/specs/saved-searches/spec.md#requirement-the-frequency-decides-when-and-how-the-resident-hears-req-ssa-003
 */

declare(strict_types=1);

namespace Unit\Service\Portal;

use DateTimeImmutable;
use OCA\OpenCatalogi\Service\Portal\SavedSearchMatchRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Pins that a run starts with every counter at zero and reports exactly what was counted.
 */
#[CoversClass(SavedSearchMatchRun::class)]
class SavedSearchMatchRunTest extends TestCase
{
    /**
     * A new run has counted nothing.
     *
     * @return void
     */
    public function testANewRunReportsZeroForEveryCounter(): void
    {
        $this->assertSame(
            expected: ['handled' => 0, 'notices' => 0, 'baselined' => 0, 'failed' => 0],
            actual: (new SavedSearchMatchRun())->stats()
        );
    }

    /**
     * Each counter is reported under its own key, so none is swapped with another.
     *
     * @return void
     */
    public function testEachCounterIsReportedUnderItsOwnKey(): void
    {
        $run            = new SavedSearchMatchRun();
        $run->handled   = 4;
        $run->notices   = 3;
        $run->baselined = 2;
        $run->failed    = 1;

        $this->assertSame(
            expected: ['handled' => 4, 'notices' => 3, 'baselined' => 2, 'failed' => 1],
            actual: $run->stats()
        );
    }

    /**
     * The run keeps the moment it was given, in both forms.
     *
     * @return void
     */
    public function testTheRunKeepsItsMoment(): void
    {
        $run         = new SavedSearchMatchRun();
        $run->now    = new DateTimeImmutable('2026-12-29T10:00:00+01:00');
        $run->nowUtc = '2026-12-29T09:00:00+00:00';

        $this->assertSame(expected: '2026-12-29T10:00:00+01:00', actual: $run->now->format('c'));
        $this->assertSame(expected: '2026-12-29T09:00:00+00:00', actual: $run->nowUtc);
    }
}
