<?php
/**
 * Finds the publication date properties of the schemas a catalogue search covers.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
 */

namespace OCA\OpenCatalogi\Service;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Groups a search's schemas by the names of their publication and depublication
 * date. Each name is resolved on its own, as the frontend's `schemaDateFields`
 * does: the publication date is `publicationDate`, else `publicatiedatum`; the
 * depublication date `depublicationDate`, else `depublicatiedatum`, or none. A
 * schema without a publication date has no status.
 *
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
 */
final class PublicationStatusSchemas {

	/**
	 * The names a schema may give its publication date, in the order they are tried.
	 *
	 * @var string[]
	 */
	private const PUBLICATION_FIELDS = ['publicationDate', 'publicatiedatum'];

	/**
	 * The names a schema may give its depublication date, in the order they are tried.
	 *
	 * @var string[]
	 */
	private const DEPUBLICATION_FIELDS = ['depublicationDate', 'depublicatiedatum'];

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface   $container The container, to reach OpenRegister's SchemaMapper.
	 * @param LoggerInterface|null $logger    The logger.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly ?LoggerInterface $logger=null
	) {

	}//end __construct()

	/**
	 * The schemas grouped by the names of their date properties. A schema without
	 * a publication date, or that cannot be read, is left out: it has no status.
	 *
	 * @param int[] $schemaIds The schema ids.
	 *
	 * @return array<int, array{fields: array{0: string, 1: string|null}, schemas: int[]}> The groups.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public function groups(array $schemaIds): array {
		try {
			$schemaMapper = $this->container->get('OCA\\OpenRegister\\Db\\SchemaMapper');
		} catch (\Throwable $e) {
			$this->logger?->warning(
				'[PublicationStatusFilter] SchemaMapper unavailable — the status filter matches nothing',
				['error' => $e->getMessage()]
			);
			return [];
		}

		$groups = [];
		foreach ($schemaIds as $schemaId) {
			$fields = $this->dateFields(schemaMapper: $schemaMapper, schemaId: $schemaId);
			if ($fields === null) {
				continue;
			}

			$key = implode('|', [$fields[0], (string) $fields[1]]);
			$groups[$key] ??= ['fields' => $fields, 'schemas' => []];
			$groups[$key]['schemas'][] = $schemaId;
		}

		return array_values($groups);

	}//end groups()

	/**
	 * The publication and depublication date property a schema declares, or null
	 * when it declares no publication date.
	 *
	 * @param object $schemaMapper OpenRegister's SchemaMapper.
	 * @param int    $schemaId     The schema id.
	 *
	 * @return array{0: string, 1: string|null}|null The two property names, the second null when it has none.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function dateFields(object $schemaMapper, int $schemaId): ?array {
		try {
			$properties = (array) ($schemaMapper->find($schemaId)->getProperties() ?? []);
		} catch (\Throwable $e) {
			$this->logger?->warning(
				'[PublicationStatusFilter] Schema lookup failed — the schema is left out of the status filter',
				['schemaId' => $schemaId, 'error' => $e->getMessage()]
			);
			return null;
		}

		$publication = $this->firstDeclared(properties: $properties, names: self::PUBLICATION_FIELDS);
		if ($publication === null) {
			return null;
		}

		return [$publication, $this->firstDeclared(properties: $properties, names: self::DEPUBLICATION_FIELDS)];

	}//end dateFields()

	/**
	 * The first of some property names a schema declares.
	 *
	 * @param array    $properties The schema's properties, by name.
	 * @param string[] $names      The names, in the order to try them.
	 *
	 * @return string|null The name, or null when it declares none of them.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function firstDeclared(array $properties, array $names): ?string {
		foreach ($names as $name) {
			if (isset($properties[$name]) === true) {
				return $name;
			}
		}

		return null;

	}//end firstDeclared()
}//end class
