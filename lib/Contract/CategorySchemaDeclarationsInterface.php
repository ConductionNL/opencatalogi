<?php

/**
 * Whether any information category may declare a schema, without building the category set.
 *
 * @category Contract
 * @package  OCA\OpenCatalogi\Contract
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
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Contract;

/**
 * Whether any information category may declare a schema, without building the category set.
 *
 * Only a local category (an `informationCategory` object) declares schemas; a waardelijst
 * member declares none. Building the whole set reads the vocabulary register and the
 * value-list choices, which a write that only asks "does any category declare this
 * schema?" does not need when no stored category names the schema at all.
 *
 * An optional capability beside InformationCategoryRegistryInterface: a caller that
 * holds a registry without it asks the registry itself.
 */
interface CategorySchemaDeclarationsInterface {
	/**
	 * False when no category can declare the schema; true when one might.
	 *
	 * True is not an answer: the caller then asks the registry which categories do,
	 * since a stored category that names the schema can still be refused.
	 *
	 * @param string $schemaSlug The schema slug.
	 *
	 * @return bool Whether a category may declare the schema.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-a-field-with-one-lawful-value-for-this-officer-fills-itself-req-wms-004
	 */
	public function mayDeclare(string $schemaSlug): bool;

	/**
	 * False when no category can declare any schema; true when one might.
	 *
	 * For a caller that has no schema slug at hand yet, such as a write check that
	 * would first read the object's schema: false means no category declares any
	 * schema, so it need not read the schema or build the set.
	 *
	 * @return bool Whether some category may declare a schema.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function mayDeclareAny(): bool;
}//end interface
