<?php

/**
 * OpenCatalogi feed consumer records.
 *
 * Reads the parts of a feed consumer and its keys: a checked text field, the
 * catalogue a consumer belongs to, its key list, one key by id, a stored
 * moment, and the parts of a presented key.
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
 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use InvalidArgumentException;

/**
 * Reads feed consumer records and presented keys, without state.
 *
 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
 */
final class FeedConsumerRecords {

	/**
	 * Split a presented key into its consumer id, key id and secret.
	 *
	 * @param string $presented The key as sent.
	 *
	 * @return array{consumerId: string, keyId: string, secret: string}|null Null when it is not shaped like a key.
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
	 */
	public function parseKey(string $presented): ?array {
		if (str_starts_with($presented, FeedConsumerService::KEY_PREFIX) === false) {
			return null;
		}

		$parts = explode('.', substr($presented, strlen(FeedConsumerService::KEY_PREFIX)));
		if (count($parts) !== 3 || in_array('', $parts, true) === true) {
			return null;
		}

		return ['consumerId' => $parts[0], 'keyId' => $parts[1], 'secret' => $parts[2]];
	}//end parseKey()

	/**
	 * The consumer's keys as a list.
	 *
	 * @param array<string, mixed> $consumer The consumer.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
	 */
	public function keysOf(array $consumer): array {
		$keys = $consumer['keys'] ?? [];
		if (is_array($keys) === false) {
			return [];
		}

		return array_values(array_filter($keys, 'is_array'));
	}//end keysOf()

	/**
	 * The index of a key by id.
	 *
	 * @param array<int, array<string, mixed>> $keys  The keys.
	 * @param string                           $keyId The key id.
	 *
	 * @return int|null
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
	 */
	public function keyIndex(array $keys, string $keyId): ?int {
		foreach ($keys as $index => $key) {
			if ($keyId !== '' && (string)($key['id'] ?? '') === $keyId) {
				return $index;
			}
		}

		return null;
	}//end keyIndex()

	/**
	 * The catalogue's id.
	 *
	 * @param array<string, mixed> $catalog The catalogue.
	 *
	 * @return string
	 *
	 * @throws InvalidArgumentException When it has none.
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
	 */
	public function catalogId(array $catalog): string {
		$id = (string)($catalog['id'] ?? ($catalog['@self']['id'] ?? ''));
		if ($id === '') {
			throw new InvalidArgumentException('The catalogue has no id');
		}

		return $id;
	}//end catalogId()

	/**
	 * A trimmed text field.
	 *
	 * @param array<string, mixed> $input    The input.
	 * @param string               $field    The field.
	 * @param int                  $max      The most characters.
	 * @param bool                 $required Whether it must be present.
	 *
	 * @return string
	 *
	 * @throws InvalidArgumentException When it is not text, too long, or missing while required.
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
	 */
	public function text(array $input, string $field, int $max, bool $required): string {
		$value = $input[$field] ?? '';
		if (is_string($value) === false) {
			throw new InvalidArgumentException($field.' must be text');
		}

		$value = trim($value);
		if (($required === true && $value === '') || mb_strlen($value) > $max) {
			throw new InvalidArgumentException($field.' needs between '.(int)$required.' and '.$max.' characters');
		}

		return $value;
	}//end text()

	/**
	 * A date as a Unix timestamp, or null when it is empty or not a date.
	 *
	 * @param mixed $value The date.
	 *
	 * @return int|null
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
	 */
	public function timestamp(mixed $value): ?int {
		if (is_string($value) === false || $value === '') {
			return null;
		}

		$stamp = strtotime($value);
		if ($stamp === false) {
			return null;
		}

		return $stamp;
	}//end timestamp()

	/**
	 * Whether a key is neither revoked nor expired at a moment.
	 *
	 * @param array<string, mixed> $key The key.
	 * @param int                  $now The moment, as a Unix timestamp.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
	 */
	public function isActive(array $key, int $now): bool {
		if (($key['revokedAt'] ?? null) !== null) {
			return false;
		}

		$expires = $this->timestamp(value: ($key['expiresAt'] ?? null));
		return $expires === null || $expires > $now;
	}//end isActive()

	/**
	 * The key's expiry: none, or a moment after the given one.
	 *
	 * @param array<string, mixed> $input The input.
	 * @param int                  $now   The moment, as a Unix timestamp.
	 *
	 * @return string|null The expiry in ISO 8601, or null.
	 *
	 * @throws InvalidArgumentException When it is not a date or not in the future.
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
	 */
	public function expiryAfter(array $input, int $now): ?string {
		$value = $input['expiresAt'] ?? null;
		if ($value === null || $value === '') {
			return null;
		}

		$stamp = $this->timestamp(value: $value);
		if ($stamp === null || $stamp <= $now) {
			throw new InvalidArgumentException('expiresAt must be a date in the future');
		}

		return gmdate('c', $stamp);
	}//end expiryAfter()
}//end class
