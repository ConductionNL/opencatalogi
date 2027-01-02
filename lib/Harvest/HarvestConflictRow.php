<?php

/**
 * One row of the harvest conflict list.
 *
 * @category Service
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
 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

/**
 * The row of one conflict: its feed, the dataset and the publication it collides with.
 *
 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
 */
class HarvestConflictRow {

	/**
	 * The keys a feed's raw data may carry its title under.
	 */
	private const RAW_TITLE_KEYS = ['title', 'dct:title', 'http://purl.org/dc/terms/title'];

	/**
	 * The dataset title a record carries, else its external id.
	 *
	 * @param array<string, mixed> $record The sync record.
	 *
	 * @return string The title.
	 *
	 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
	 */
	public function datasetTitle(array $record): string {
		$mapped = ($record['mappedData']['title'] ?? null);
		if (is_string($mapped) === true && $mapped !== '') {
			return $mapped;
		}

		return ($this->rawTitle(raw: $record['rawData'] ?? null) ?? (string) ($record['externalId'] ?? ''));
	}//end datasetTitle()

	/**
	 * The title in a record's raw data, or null.
	 *
	 * @param mixed $raw The raw data.
	 *
	 * @return string|null The title.
	 */
	private function rawTitle(mixed $raw): ?string {
		foreach (self::RAW_TITLE_KEYS as $key) {
			$value = $this->plain(value: ($raw[$key] ?? null));
			if ($value !== null) {
				return $value;
			}
		}

		return null;
	}//end rawTitle()

	/**
	 * A non-empty string out of a value or its `@value`, or null.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string|null The string.
	 */
	private function plain(mixed $value): ?string {
		if (is_array($value) === true) {
			$value = ($value['@value'] ?? null);
		}

		if (is_string($value) === true && $value !== '') {
			return $value;
		}

		return null;
	}//end plain()

	/**
	 * The route to a publication, or null when the catalogue slug or the uuid is unknown.
	 *
	 * @param string|null $slug The catalogue slug.
	 * @param string      $uuid The publication.
	 *
	 * @return array<string, mixed>|null The route.
	 *
	 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
	 */
	public function route(?string $slug, string $uuid): ?array {
		if ($slug === null || $slug === '' || $uuid === '') {
			return null;
		}

		return ['name' => 'PublicationDetail', 'params' => ['catalogSlug' => $slug, 'id' => $uuid]];
	}//end route()

	/**
	 * The row of a conflict.
	 *
	 * @param array<string, mixed> $record The sync record.
	 * @param array<string, mixed> $shared The source's `sourceId`, `feed` and catalogue `slug`, and the publication as `local`.
	 *
	 * @return array<string, mixed> The row.
	 *
	 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
	 */
	public function build(array $record, array $shared): array {
		$uuid    = (string) ($record['objectUuid'] ?? '');
		$dataset = $this->datasetTitle(record: $record);

		return array_merge(
			$this->identity(record: $record, shared: $shared),
			[
				'title'      => ($this->plain(value: ($shared['local']['title'] ?? null)) ?? $dataset),
				'dataset'    => $dataset,
				'route'      => $this->route(slug: ($shared['slug'] ?? null), uuid: $uuid),
				'objectUuid' => $this->nonEmpty(value: $uuid),
			]
		);
	}//end build()

	/**
	 * A string, or null when it is empty.
	 *
	 * @param string $value The string.
	 *
	 * @return string|null The string or null.
	 */
	private function nonEmpty(string $value): ?string {
		if ($value === '') {
			return null;
		}

		return $value;
	}//end nonEmpty()

	/**
	 * The fields of a row that come from the source and the record alone.
	 *
	 * @param array<string, mixed> $record The sync record.
	 * @param array<string, mixed> $shared The source's fields.
	 *
	 * @return array<string, mixed> The key, ids, feed, reason and date.
	 */
	private function identity(array $record, array $shared): array {
		return [
			'key'      => $shared['sourceId'] . ':' . (string) ($record['id'] ?? ''),
			'sourceId' => $shared['sourceId'],
			'recordId' => ($record['id'] ?? null),
			'feed'     => $shared['feed'],
			'reason'   => ($record['conflictReason'] ?? null),
			'since'    => ($record['updated'] ?? ($record['created'] ?? null)),
		];
	}//end identity()
}//end class
