<?php

/**
 * OpenCatalogi DCAT values.
 *
 * The value shapes the DCAT mapping reads from a publication: mapped fields,
 * lists and scalars, ISO dates, http URIs, and language-tagged literals keyed
 * by a BCP 47 language.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/dcat-ap-harvest/tasks.md#task-2-dcat-mapping-layer-x-dcat-defaults
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

/**
 * Reads publication values into the shapes the DCAT mapping writes.
 *
 * @spec openspec/changes/dcat-ap-harvest/tasks.md#task-2-dcat-mapping-layer-x-dcat-defaults
 */
final class DcatValues {

	/**
	 * Basic BCP 47 shape of a language key.
	 *
	 * @var string
	 */
	private const LANGUAGE_KEY = '/^[a-z]{2,3}(-[a-zA-Z0-9]{2,8})*$/';

	/**
	 * One language-tagged literal per language of a language-keyed value, the
	 * source language (Dutch) first; null when no language has text.
	 *
	 * A value that is not keyed by language is left as it is.
	 *
	 * @param array<mixed> $value The mapped value.
	 *
	 * @return array<mixed>|null The literals, the value unchanged, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function languageTaggedLiterals(array $value): ?array {
		if ($this->isKeyedByLanguage(value: $value) === false) {
			return $value;
		}

		$literals = $this->literalsByLanguage(value: $value);
		if ($literals === []) {
			return null;
		}

		return $literals;
	}//end languageTaggedLiterals()

	/**
	 * One literal per language that has text, Dutch first.
	 *
	 * @param array<mixed> $value A language-keyed value.
	 *
	 * @return list<array{'@value': string, '@language': string}> The literals.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	private function literalsByLanguage(array $value): array {
		if (array_key_exists('nl', $value) === true) {
			$value = (['nl' => $value['nl']] + $value);
		}

		$literals = [];
		foreach ($value as $language => $text) {
			if (is_scalar($text) === true && (string)$text !== '') {
				$literals[] = ['@value' => (string)$text, '@language' => (string)$language];
			}
		}

		return $literals;
	}//end literalsByLanguage()

	/**
	 * Whether a value is a non-empty map whose every key is a language tag.
	 *
	 * @param array<mixed> $value The mapped value.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	private function isKeyedByLanguage(array $value): bool {
		if ($value === [] || array_is_list($value) === true) {
			return false;
		}

		foreach (array_keys($value) as $key) {
			if (preg_match(self::LANGUAGE_KEY, (string)$key) !== 1) {
				return false;
			}
		}

		return true;
	}//end isKeyedByLanguage()

	/**
	 * The publication value at each mapped path, leaving out empty values.
	 *
	 * @param array<string, mixed> $publication The publication object.
	 * @param array<string, string> $mapping The resolved DCAT property map.
	 *
	 * @return array<string, mixed> The non-empty values, in mapping order.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
	 */
	public function mappedValues(array $publication, array $mapping): array {
		$values = [];
		foreach ($mapping as $dcatProperty => $sourcePath) {
			$value = $this->extractValue(object: $publication, path: $sourcePath);
			if (in_array($value, [null, '', []], true) === false) {
				$values[$dcatProperty] = $value;
			}
		}

		return $values;
	}//end mappedValues()

	/**
	 * Extract a value from a publication object by a dot/bracket source path.
	 *
	 * Supports `a.b.c` nesting and a trailing `[]` denoting a list-valued field.
	 *
	 * @param array<string, mixed> $object The source object.
	 * @param string $path The source path (e.g. `title`, `meta.summary`, `tags[]`).
	 *
	 * @return mixed The resolved value or null when absent.
	 *
	 * @spec openspec/changes/dcat-ap-harvest/tasks.md#task-2-dcat-mapping-layer-x-dcat-defaults
	 */
	public function extractValue(array $object, string $path): mixed {
		$cursor = $object;
		foreach (explode('.', rtrim($path, '[]')) as $segment) {
			if (is_array($cursor) === false) {
				return null;
			}

			// A missing step is null, which the next step cannot index.
			$cursor = ($cursor[$segment] ?? null);
		}

		return $cursor;
	}//end extractValue()

	/**
	 * The scalar elements of each array value mapped through a `[]` path.
	 *
	 * @param array<string, mixed> $values The non-empty mapped values.
	 * @param array<string, string> $mapping The resolved DCAT property map.
	 *
	 * @return array<string, array<int, string>> The list properties.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
	 */
	public function listValues(array $values, array $mapping): array {
		$lists = [];
		foreach ($values as $dcatProperty => $value) {
			if (str_ends_with($mapping[$dcatProperty], '[]') === true && is_array($value) === true) {
				$lists[$dcatProperty] = $this->scalarList(values: $value);
			}
		}

		return $lists;
	}//end listValues()

	/**
	 * The non-empty scalar elements of a list, as strings.
	 *
	 * @param array<mixed> $values The list value.
	 *
	 * @return array<int, string> The scalar elements, reindexed.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
	 */
	public function scalarList(array $values): array {
		$strings = [];
		foreach ($values as $entry) {
			if (is_scalar($entry) === true && (string)$entry !== '') {
				$strings[] = (string)$entry;
			}
		}

		return $strings;
	}//end scalarList()

	/**
	 * Normalise an arbitrary date string to ISO-8601 (DCAT `dct:modified` shape).
	 *
	 * @param string $value The source date string.
	 *
	 * @return string The ISO-8601 representation (falls back to the input on parse failure).
	 *
	 * @spec openspec/changes/dcat-ap-harvest/tasks.md#task-2-dcat-mapping-layer-x-dcat-defaults
	 */
	public function isoDate(string $value): string {
		$timestamp = strtotime($value);
		if ($timestamp === false) {
			return $value;
		}

		return date('c', $timestamp);
	}//end isoDate()

	/**
	 * Whether a value is set and not the empty string.
	 *
	 * @param mixed $value The value to test.
	 *
	 * @return bool False for null and for ''.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md
	 */
	public function filled(mixed $value): bool {
		return $value !== null && $value !== '';
	}//end filled()

	/**
	 * Whether a value is an http(s) URI string.
	 *
	 * @param mixed $value The value to test.
	 *
	 * @return bool True for a string starting with `http://` or `https://`.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md
	 */
	public function isHttpUri(mixed $value): bool {
		return is_string($value) === true
			&& (str_starts_with($value, 'http://') === true || str_starts_with($value, 'https://') === true);
	}//end isHttpUri()

	/**
	 * A node pointing at an http(s) URI, or null when the value is not one.
	 *
	 * @param mixed $value The value to point at.
	 *
	 * @return array{'@id': string}|null The `@id` node, or null.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md
	 */
	public function httpUriNode(mixed $value): ?array {
		if ($this->isHttpUri(value: $value) === true) {
			return ['@id' => $value];
		}

		return null;
	}//end httpUriNode()
}//end class
