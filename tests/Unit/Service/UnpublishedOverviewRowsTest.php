<?php

/**
 * Tests for UnpublishedOverviewRows.
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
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
 * @spec openspec/changes/publications-unpublished-overview/specs/dashboard/spec.md#requirement-unpublished-content-dashboard-widgets-dsh-011
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\UnpublishedOverviewRows;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Pins when a moment counts as passed and how a publication or document row is shaped.
 */
#[CoversClass(UnpublishedOverviewRows::class)]
class UnpublishedOverviewRowsTest extends TestCase
{
    /**
     * Only a set moment that is not in the future is live.
     *
     * @return void
     */
    public function testOnlyASetPastMomentIsLive(): void
    {
        $subject = new UnpublishedOverviewRows();

        $this->assertTrue(condition: $subject->isLive(moment: '2020-01-01T00:00:00+00:00'));
        $this->assertFalse(condition: $subject->isLive(moment: '2999-01-01T00:00:00+00:00'));
        $this->assertFalse(condition: $subject->isLive(moment: ''));
        $this->assertFalse(condition: $subject->isLive(moment: null));
        $this->assertFalse(condition: $subject->isLive(moment: 12345));
        $this->assertFalse(condition: $subject->isLive(moment: 'not a date'));
    }

    /**
     * The catalogues read for the rows.
     *
     * @return array<int, array<string, mixed>>
     */
    private function catalogs(): array
    {
        return [
            ['slug' => 'other', 'registers' => [9], 'schemas' => [9]],
            ['slug' => 'main', 'registers' => [1, '2'], 'schemas' => ['5']],
            ['slug' => '', 'registers' => [3], 'schemas' => [3]],
        ];
    }

    /**
     * A publication row carries its title, dates, id and the slug of the catalogue that holds it.
     *
     * @return void
     */
    public function testPublicationRowIsShapedAndFindsItsCatalogue(): void
    {
        $publication = [
            'title'           => 'Annual report',
            'publicationDate' => '2026-06-01',
            '@self'           => ['register' => '2', 'schema' => 5, 'uuid' => 'uuid-1', 'updated' => '2026-05-01T10:00:00+00:00'],
        ];

        $this->assertSame(
            expected: [
                'title'           => 'Annual report',
                'updated'         => '2026-05-01T10:00:00+00:00',
                'publicationId'   => 'uuid-1',
                'catalogSlug'     => 'main',
                'publicationDate' => '2026-06-01',
            ],
            actual: (new UnpublishedOverviewRows())->publicationRow(publication: $publication, catalogs: $this->catalogs())
        );
    }

    /**
     * A row falls back to the object name and id, and has no catalogue when none holds it or its slug is empty.
     *
     * @return void
     */
    public function testPublicationRowFallsBackAndMayHaveNoCatalogue(): void
    {
        $subject = new UnpublishedOverviewRows();

        $publication = ['id' => 'fallback-id', '@self' => ['name' => 'Named', 'register' => '1', 'schema' => '7']];
        $row         = $subject->publicationRow(publication: $publication, catalogs: $this->catalogs());
        $this->assertSame(expected: 'Named', actual: $row['title']);
        $this->assertSame(expected: 'fallback-id', actual: $row['publicationId']);
        $this->assertNull(actual: $row['catalogSlug']);
        $this->assertNull(actual: $row['publicationDate']);

        $emptySlug = $subject->publicationRow(publication: ['@self' => ['register' => '3', 'schema' => '3']], catalogs: $this->catalogs());
        $this->assertNull(actual: $emptySlug['catalogSlug']);
    }

    /**
     * A document row carries the file, its publication and that publication's catalogue.
     *
     * @return void
     */
    public function testDocumentRowCarriesTheFileAndItsPublication(): void
    {
        $file        = ['name' => 'plan.pdf', 'fileid' => '42', 'mtime' => 86400, 'published' => '2026-01-01'];
        $publication = ['title' => 'Plans', '@self' => ['register' => '1', 'schema' => '5', 'uuid' => 'uuid-2']];

        $this->assertSame(
            expected: [
                'title'            => 'plan.pdf',
                'updated'          => date('c', 86400),
                'fileId'           => 42,
                'publicationTitle' => 'Plans',
                'publicationId'    => 'uuid-2',
                'catalogSlug'      => 'main',
                'published'        => '2026-01-01',
            ],
            actual: (new UnpublishedOverviewRows())->documentRow(file: $file, publication: $publication, catalogs: $this->catalogs())
        );
    }

    /**
     * A file without a numeric mtime has no updated date.
     *
     * @return void
     */
    public function testAFileWithoutANumericMtimeHasNoUpdatedDate(): void
    {
        $subject = new UnpublishedOverviewRows();

        $this->assertNull(actual: $subject->documentRow(file: ['name' => 'a'], publication: [], catalogs: [])['updated']);
        $this->assertNull(actual: $subject->documentRow(file: ['name' => 'a', 'mtime' => 'soon'], publication: [], catalogs: [])['updated']);
    }
}
