<?php

/**
 * Turns an administrator's submitted setting into the value that is stored.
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
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Contract\SettingsServiceInterface;
use OCA\OpenCatalogi\Service\Publication\NationalIndexService;

/**
 * The value to store for the settings whose submitted form needs cleaning: channel
 * sources, public API cache time, publication languages, embargo lift groups and
 * the search indexing mode. Any other setting is stored as it was sent.
 *
 * @spec openspec/specs/admin-settings/spec.md
 */
class SettingValueNormaliser {

	/**
	 * The lift groups stored when none is given, so an embargo can always be lifted.
	 */
	public const DEFAULT_LIFT_GROUPS = '["admin"]';

	/**
	 * The value to store for a setting: channel sources normalised, the cache time clamped.
	 *
	 * @param string $key   The config key.
	 * @param mixed  $value The value the caller sent.
	 *
	 * @return mixed The value to store.
	 *
	 * @spec openspec/specs/admin-settings/spec.md
	 */
	public function storable(string $key, mixed $value): mixed {
		return match ($key) {
			'channel_sources' => $this->channelSources(value: $value),
			'public_api_cache_seconds' => $this->publicApiCacheSeconds(value: $value),
			'publication_languages' => $this->publicationLanguages(value: $value),
			'publication_embargo_lift_groups' => $this->liftGroups(value: $value),
			'search_indexing' => $this->searchIndexing(value: $value),
			default => $value,
		};
	}//end storable()

	/**
	 * Keep only the known national channels that name a source slug.
	 *
	 * @param mixed $value The submitted map, as an array or as a JSON string.
	 *
	 * @return string The map as JSON.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-hand-over-to-a-national-channel-calls-the-gateway-with-a-real-source-req-wnd-001
	 */
	private function channelSources(mixed $value): string {
		if (is_string($value) === true) {
			$value = json_decode($value, true);
		}

		$sources = [];
		foreach (NationalIndexService::CONFIGURABLE_CHANNELS as $channel) {
			$slug = $this->slugOf(value: $value, channel: $channel);
			if ($slug !== '') {
				$sources[$channel] = $slug;
			}
		}

		return (string)json_encode((object)$sources);
	}//end channelSources()

	/**
	 * The trimmed source slug the submitted map names for one channel, or an empty string.
	 *
	 * @param mixed  $value   The decoded submitted map.
	 * @param string $channel The channel.
	 *
	 * @return string The slug, or '' when the map names none.
	 */
	private function slugOf(mixed $value, string $channel): string {
		if (is_array($value) === false || is_string($value[$channel] ?? null) === false) {
			return '';
		}

		return trim($value[$channel]);
	}//end slugOf()

	/**
	 * The stored search indexing mode: only 'blocked' blocks, anything else keeps the default 'allowed' (REQ-WAB-003).
	 *
	 * @param mixed $value The submitted value
	 *
	 * @return string 'blocked' or 'allowed'
	 *
	 * @spec openspec/specs/admin-settings/spec.md
	 */
	private function searchIndexing(mixed $value): string {
		if ($value === 'blocked') {
			return 'blocked';
		}

		return 'allowed';
	}//end searchIndexing()

	/**
	 * The publication languages to store: a JSON list of BCP 47 tags, Dutch first.
	 *
	 * Accepts a list or its JSON text. Tags are trimmed and their primary subtag
	 * lower-cased; a value that is not a language tag and a repeat are dropped.
	 * Dutch is the source language of every publication, so it is always offered.
	 *
	 * @param mixed $value The languages the caller sent.
	 *
	 * @return string The JSON list to store.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/design.md
	 */
	private function publicationLanguages(mixed $value): string {
		if (is_string($value) === true) {
			$value = json_decode($value, true);
		}

		$languages = ['nl'];
		foreach (array_filter([$value], 'is_array')[0] ?? [] as $tag) {
			$tag = $this->languageTag(tag: $tag);
			if ($tag !== null && in_array($tag, $languages, true) === false) {
				$languages[] = $tag;
			}
		}

		return (string)json_encode($languages);
	}//end publicationLanguages()

	/**
	 * The embargo lift groups to store: a JSON list of group ids, trimmed and each once.
	 *
	 * Accepts a list, its JSON text or comma separated text. An empty list keeps the
	 * default `["admin"]`, so there is always a group that can lift an embargo.
	 *
	 * @param mixed $value The groups the caller sent.
	 *
	 * @return string The JSON list to store.
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-2.1
	 */
	private function liftGroups(mixed $value): string {
		$groups = [];
		foreach ($this->liftGroupCandidates(value: $value) as $group) {
			if (is_string($group) === true && trim($group) !== '') {
				$groups[trim($group)] = true;
			}
		}

		if ($groups === []) {
			return self::DEFAULT_LIFT_GROUPS;
		}

		return json_encode(array_keys($groups), JSON_THROW_ON_ERROR);
	}//end liftGroups()

	/**
	 * The raw group entries of an embargo-lift setting: a JSON list, a comma list, or an array.
	 *
	 * @param mixed $value The submitted value.
	 *
	 * @return array The entries, empty when the value is neither text nor a list.
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-2.1
	 */
	private function liftGroupCandidates(mixed $value): array {
		if (is_string($value) === true) {
			$decoded = json_decode($value, true);
			if (is_array($decoded) === true) {
				return $decoded;
			}

			return explode(',', $value);
		}

		if (is_array($value) === true) {
			return $value;
		}

		return [];
	}//end liftGroupCandidates()

	/**
	 * One language tag trimmed with its primary subtag lower-cased, or null
	 * when it is not a string or not a language tag.
	 *
	 * @param mixed $tag The tag the caller sent.
	 *
	 * @return string|null The tag to store, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/design.md
	 */
	private function languageTag(mixed $tag): ?string {
		if (is_string($tag) === false) {
			return null;
		}

		$parts = explode('-', trim($tag));
		$parts[0] = strtolower($parts[0]);
		$tag = implode('-', $parts);

		if (preg_match('/^[a-z]{2,3}(-[a-zA-Z0-9]{2,8})*$/', $tag) !== 1) {
			return null;
		}

		return $tag;
	}//end languageTag()

	/**
	 * The public API cache time to store.
	 *
	 * A negative or unreadable time switches caching off rather than storing something
	 * the cache headers cannot use; more than an hour is stored as an hour, the ceiling
	 * the headers apply too.
	 *
	 * @param mixed $value The time the caller sent.
	 *
	 * @return int The seconds to store.
	 *
	 * @spec openspec/specs/admin-settings/spec.md
	 */
	private function publicApiCacheSeconds(mixed $value): int {
		if (is_numeric($value) === false) {
			return 0;
		}

		return min(SettingsServiceInterface::PUBLIC_API_CACHE_MAX_SECONDS, max(0, (int)$value));
	}//end publicApiCacheSeconds()
}//end class
