<?php

/**
 * Tests for WithheldResolution.
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Disclosure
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
 * @spec openspec/changes/archive/2026-12-05-woo-decision-shows-what-was-withheld/specs/publications/spec.md#requirement-dossiq-records-the-withheld-documents-through-one-named-method-req-wdw-002
 */

declare(strict_types=1);

namespace Unit\Service\Disclosure;

use OCA\OpenCatalogi\Service\Disclosure\WithheldDocuments;
use OCA\OpenCatalogi\Service\Disclosure\WithheldResolution;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Pins that each position is accepted once, a repeat is refused as invalid and a refusal stays refused.
 */
#[CoversClass(WithheldResolution::class)]
class WithheldResolutionTest extends TestCase
{
    /**
     * A new resolution has accepted and refused nothing.
     *
     * @return void
     */
    public function testANewResolutionIsEmpty(): void
    {
        $this->assertSame(expected: [[], []], actual: (new WithheldResolution())->result());
    }

    /**
     * Entries at different positions are all accepted, in the order they came.
     *
     * @return void
     */
    public function testEntriesAtDifferentPositionsAreAcceptedInOrder(): void
    {
        $resolution = new WithheldResolution();
        $resolution->add(entry: ['position' => 2, 'grounds' => ['5.1']], resolved: ['entry' => ['document' => 'b']]);
        $resolution->add(entry: ['position' => 1, 'grounds' => ['5.2']], resolved: ['entry' => ['document' => 'a']]);

        $this->assertSame(expected: [[['document' => 'b'], ['document' => 'a']], []], actual: $resolution->result());
    }

    /**
     * A second entry for an accepted position is refused as invalid, under its first ground.
     *
     * @return void
     */
    public function testARepeatOfAnAcceptedPositionIsRefusedAsInvalid(): void
    {
        $resolution = new WithheldResolution();
        $resolution->add(entry: ['position' => 1, 'grounds' => ['5.1']], resolved: ['entry' => ['document' => 'a']]);
        $resolution->add(entry: ['position' => 1, 'grounds' => ['5.2', '5.3']], resolved: ['entry' => ['document' => 'dup']]);

        $this->assertSame(
            expected: [
                [['document' => 'a']],
                [['position' => 1, 'code' => '5.2', 'reason' => WithheldDocuments::REASON_INVALID_ENTRY]],
            ],
            actual: $resolution->result()
        );
    }

    /**
     * A refusal is kept as given and does not claim its position.
     *
     * @return void
     */
    public function testARefusalIsKeptAndDoesNotClaimItsPosition(): void
    {
        $refusal    = ['position' => 1, 'code' => '5.1', 'reason' => 'unknown document'];
        $resolution = new WithheldResolution();
        $resolution->add(entry: ['position' => 1, 'grounds' => ['5.1']], resolved: ['refused' => $refusal]);
        $resolution->add(entry: ['position' => 1, 'grounds' => ['5.1']], resolved: ['entry' => ['document' => 'a']]);

        $this->assertSame(expected: [[['document' => 'a']], [$refusal]], actual: $resolution->result());
    }
}
