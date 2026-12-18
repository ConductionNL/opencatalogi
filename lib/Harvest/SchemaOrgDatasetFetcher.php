<?php

/**
 * Reads the schema.org Dataset pages of a website for OpenRegister's harvest.
 *
 * What the website fetcher does, with the type fixed to `Dataset`: every page
 * the sitemap lists is read for its schema.org Dataset JSON-LD, keyed by the
 * page's canonical URL.
 *
 * @category Harvest
 * @package  OCA\OpenCatalogi\Harvest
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
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-the-other-protocols-read-whole-sources-incrementally-req-hpp-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

/**
 * The `opencatalogi.schema-org-dataset` source fetcher.
 *
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-the-other-protocols-read-whole-sources-incrementally-req-hpp-003
 */
class SchemaOrgDatasetFetcher extends WebsiteSitemapFetcher {

	/**
	 * The source type this fetcher serves.
	 */
	public const TYPE = 'opencatalogi.schema-org-dataset';

	/**
	 * The name forms list the type under.
	 */
	public const DISPLAY_NAME = 'Website datasets (schema.org Dataset)';

	/**
	 * What `sourceUrl` points at.
	 *
	 * @return string The description.
	 */
	protected function sourceUrlDescription(): string {
		return 'The address of the sitemap that lists the website\'s dataset pages.';
	}//end sourceUrlDescription()

	/**
	 * No page types to choose: this fetcher reads Dataset only.
	 *
	 * @return array<string, array<string, mixed>> No extra properties.
	 */
	protected function extraConfigProperties(): array {
		return [];
	}//end extraConfigProperties()

	/**
	 * Dataset, whatever the feed's config says.
	 *
	 * @param HarvestRead $read The run.
	 *
	 * @return array<int, string> The type.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The type is fixed; the run has nothing to add.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.5
	 */
	protected function typesOf(HarvestRead $read): array {
		return ['Dataset'];
	}//end typesOf()
}//end class
