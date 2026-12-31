<?php

/**
 * Tests for UnlistedPublications.
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Publication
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
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-public-publication-can-be-unlisted-and-put-back-req-plc-006
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use JsonSerializable;
use OCA\OpenCatalogi\Service\Publication\UnlistedPublications;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins which stored flags count as unlisted and that a list drops those rows and lowers its total.
 */
#[CoversClass(UnlistedPublications::class)]
class UnlistedPublicationsTest extends TestCase
{
    /**
     * Flag values and whether each reads as unlisted.
     *
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function flagProvider(): array
    {
        return [
            'true'          => [true, true],
            'int one'       => [1, true],
            'string one'    => ['1', true],
            'string true'   => ['true', true],
            'false'         => [false, false],
            'int zero'      => [0, false],
            'int two'       => [2, false],
            'string yes'    => ['yes', false],
            'string TRUE'   => ['TRUE', false],
            'null'          => [null, false],
        ];
    }

    /**
     * Only a true-looking flag makes a row unlisted.
     *
     * @param mixed $flag     The stored flag
     * @param bool  $expected Whether the row is unlisted
     *
     * @return void
     */
    #[DataProvider('flagProvider')]
    public function testOnlyATrueFlagCountsAsUnlisted(mixed $flag, bool $expected): void
    {
        $this->assertSame(expected: $expected, actual: UnlistedPublications::isUnlisted(row: ['unlisted' => $flag]));
    }

    /**
     * A row without the flag, and a value that is not a row, are listed.
     *
     * @return void
     */
    public function testMissingFlagAndNonRowsAreListed(): void
    {
        $this->assertFalse(condition: UnlistedPublications::isUnlisted(row: ['title' => 'x']));
        $this->assertFalse(condition: UnlistedPublications::isUnlisted(row: 'unlisted'));
        $this->assertFalse(condition: UnlistedPublications::isUnlisted(row: null));
    }

    /**
     * A serialisable entity is read through its serialised form.
     *
     * @return void
     */
    public function testASerialisableEntityIsReadThroughItsJsonForm(): void
    {
        $entity = new class (['unlisted' => true]) implements JsonSerializable {
            /**
             * Hold the serialised form.
             *
             * @param array<string, mixed> $data The serialised form
             */
            public function __construct(private readonly array $data)
            {
            }

            /**
             * The serialised form.
             *
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                return $this->data;
            }
        };

        $this->assertTrue(condition: UnlistedPublications::isUnlisted(row: $entity));
        $this->assertTrue(condition: (new UnlistedPublications())->unlisted(row: $entity));
    }

    /**
     * Unlisted rows leave the page and the total drops by as many.
     *
     * @return void
     */
    public function testUnlistedRowsAreDroppedAndTheTotalLowered(): void
    {
        $page = [
            'results' => [
                ['id' => 1, 'unlisted' => true],
                ['id' => 2],
                ['id' => 3, 'unlisted' => '1'],
                ['id' => 4, 'unlisted' => false],
            ],
            'total'   => 10,
            'page'    => 1,
        ];

        $this->assertSame(
            expected: [
                'results' => [['id' => 2], ['id' => 4, 'unlisted' => false]],
                'total'   => 8,
                'page'    => 1,
            ],
            actual: UnlistedPublications::withoutUnlisted(page: $page)
        );
    }

    /**
     * The total never falls below the rows kept on the page.
     *
     * @return void
     */
    public function testTheTotalNeverFallsBelowTheKeptRows(): void
    {
        $page = ['results' => [['id' => 1], ['id' => 2, 'unlisted' => true]], 'total' => 1];

        $this->assertSame(expected: 1, actual: UnlistedPublications::withoutUnlisted(page: $page)['total']);
    }

    /**
     * A page without results, or without a numeric total, is left as it is.
     *
     * @return void
     */
    public function testAPageWithoutResultsOrTotalIsLeftAlone(): void
    {
        $this->assertSame(expected: ['total' => 3], actual: UnlistedPublications::withoutUnlisted(page: ['total' => 3]));

        $noTotal = UnlistedPublications::withoutUnlisted(page: ['results' => [['unlisted' => true], ['id' => 2]]]);
        $this->assertSame(expected: ['results' => [['id' => 2]]], actual: $noTotal);
    }
}
