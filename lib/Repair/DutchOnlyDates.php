<?php

/**
 * OpenCatalogi publication dates a schema declares only under the Dutch name.
 *
 * @category Repair
 * @package  OCA\OpenCatalogi\Repair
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
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-server-reads-the-publication-dates-under-either-name-psa-006
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Repair;

use OCA\OpenCatalogi\Service\PublicationDates;

/**
 * Which publication dates a schema declares under the Dutch name without the English one.
 * Its objects carry the Dutch property, so a read rule keyed on the English name would never match them.
 *
 * The schema is typed as object so the repair step compiles without an OpenRegister dependency at analysis time.
 *
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-server-reads-the-publication-dates-under-either-name-psa-006
 */
final class DutchOnlyDates {
	/**
	 * The Dutch 1.x date names and the English names WOO-573 renames them to.
	 *
	 * @var array<string, string> Dutch name => English name.
	 */
	public const DUTCH_TO_ENGLISH = [
		PublicationDates::PUBLICATION[1] => PublicationDates::PUBLICATION[0],
		PublicationDates::DEPUBLICATION[1] => PublicationDates::DEPUBLICATION[0],
	];

	/**
	 * The dates a schema declares under the Dutch name without the English one.
	 * None for a schema whose data RenameDutchPublicationColumns moved to the English columns, whatever names it still declares.
	 *
	 * @param object $schema The OpenRegister Schema entity.
	 *
	 * @return array<string, string> English name => Dutch name, per such date.
	 *
	 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-server-reads-the-publication-dates-under-either-name-psa-006
	 */
	public function forSchema(object $schema): array {
		if ($this->hasRenamedColumns(schema: $schema) === true) {
			return [];
		}

		$properties = ($this->propertiesOf(schema: $schema) ?? []);
		$dutchOnly = [];
		foreach (self::DUTCH_TO_ENGLISH as $dutch => $english) {
			if (array_key_exists($dutch, $properties) === true && array_key_exists($english, $properties) === false) {
				$dutchOnly[$english] = $dutch;
			}
		}

		return $dutchOnly;
	}//end forSchema()

	/**
	 * Whether RenameDutchPublicationColumns moved this schema's data to the English columns.
	 * The title is compared trimmed and case-insensitively, so it agrees with that step's SQL `IN` on MySQL,
	 * whose default collation ignores trailing spaces and case.
	 *
	 * @param object $schema The schema.
	 *
	 * @return bool
	 */
	private function hasRenamedColumns(object $schema): bool {
		$title = $this->attributeOf(schema: $schema, getter: 'getTitle');
		if (is_string($title) === false) {
			return false;
		}

		$titles = array_map('mb_strtolower', RenameDutchPublicationColumns::SCHEMA_TITLES);

		return in_array(mb_strtolower(trim($title)), $titles, true);
	}//end hasRenamedColumns()

	/**
	 * A schema's properties, or null when the schema does not expose them.
	 *
	 * @param object $schema The schema.
	 *
	 * @return array|null The properties.
	 */
	private function propertiesOf(object $schema): ?array {
		$properties = $this->attributeOf(schema: $schema, getter: 'getProperties');
		if (is_array($properties) === false) {
			return null;
		}

		return $properties;
	}//end propertiesOf()

	/**
	 * One attribute of a schema through its getter, or null when it has none.
	 * OpenRegister's Schema serves most getters through Entity::__call, which method_exists() does not see.
	 *
	 * @param object $schema The schema.
	 * @param string $getter The getter, e.g. `getTitle`.
	 *
	 * @return mixed The value.
	 */
	private function attributeOf(object $schema, string $getter): mixed {
		if (is_callable([$schema, $getter]) === false) {
			return null;
		}

		try {
			return $schema->$getter();
		} catch (\BadFunctionCallException) {
			return null;
		}
	}//end attributeOf()
}//end class
