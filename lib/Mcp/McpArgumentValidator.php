<?php

/**
 * Checks the arguments of OpenCatalogi's governed agent write tools.
 *
 * @category Mcp
 * @package  OCA\OpenCatalogi\Mcp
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
 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-write-actions-are-curated-tools-with-allow-listed-properties-req-007
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Mcp;

/**
 * The property allow-list of the draft tool, enforced before anything is saved.
 *
 * A publication is public once its publication date has passed, so a field that
 * sets a date, the lifecycle state or the retention of a publication is the
 * publish act itself. The draft tool takes only the five descriptive fields; a
 * forbidden or unknown field rejects the whole call, so nothing is half-saved.
 * Every message is a fixed text.
 *
 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-write-actions-are-curated-tools-with-allow-listed-properties-req-007
 */
class McpArgumentValidator {

	/**
	 * The fields a draft may carry, with whether each is a list.
	 *
	 * @var array<string, bool>
	 */
	public const DRAFT_FIELDS = [
		'title'        => false,
		'summary'      => false,
		'description'  => false,
		'organization' => false,
		'themes'       => true,
	];

	/**
	 * The fields that publish, withdraw or change the lifecycle of a publication.
	 *
	 * @var list<string>
	 */
	public const PUBLISH_FIELDS = ['publicationDate', 'depublicationDate', 'status'];

	/**
	 * The longest reason a withdrawal or archive request carries.
	 *
	 * @var int
	 */
	public const MAX_REASON = 2000;

	/**
	 * The fields of a draft, or the refusal of the whole call.
	 *
	 * @param array<array-key, mixed> $fields The draft the agent sent.
	 *
	 * @return array{fields: array<string, string|list<string>>}|array{error: array{code: string, message: string}}
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-write-actions-are-curated-tools-with-allow-listed-properties-req-007
	 */
	public function draftFields(array $fields): array {
		$refusal = $this->namesRefusal(names: array_map('strval', array_keys($fields)));
		if ($refusal !== null) {
			return $refusal;
		}

		$draft = $this->collect(fields: $fields);
		if (isset($draft['error']) === true) {
			return $draft;
		}

		if (isset($draft['title']) === false) {
			return self::error(message: 'Field "title" is required.');
		}

		return ['fields' => $draft];
	}//end draftFields()

	/**
	 * The refusal of the first field name the draft may not carry, or null.
	 *
	 * @param list<string> $names The field names the agent sent.
	 *
	 * @return array{error: array{code: string, message: string}}|null The refusal.
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-write-actions-are-curated-tools-with-allow-listed-properties-req-007
	 */
	private function namesRefusal(array $names): ?array {
		foreach ($names as $name) {
			$refusal = $this->fieldRefusal(name: $name);
			if ($refusal !== null) {
				return $refusal;
			}
		}

		return null;
	}//end namesRefusal()

	/**
	 * The non-empty allow-listed fields of a draft, or the refusal of a mistyped one.
	 *
	 * @param array<array-key, mixed> $fields The draft the agent sent, already free of refused names.
	 *
	 * @return array<string, mixed> The fields, or an `error` envelope.
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-write-actions-are-curated-tools-with-allow-listed-properties-req-007
	 */
	private function collect(array $fields): array {
		$draft = [];
		foreach (self::DRAFT_FIELDS as $name => $isList) {
			if (isset($fields[$name]) === false) {
				continue;
			}

			$value = $this->fieldValue(value: $fields[$name], isList: $isList);
			if ($value === null) {
				return self::typeRefusal(name: $name, isList: $isList);
			}

			$draft[$name] = $value;
		}

		return array_filter($draft, static fn (mixed $value): bool => $value !== '' && $value !== []);
	}//end collect()

	/**
	 * The refusal of a field with the wrong type.
	 *
	 * @param string $name   The field name.
	 * @param bool   $isList Whether the field is a list of ids.
	 *
	 * @return array{error: array{code: string, message: string}} The refusal.
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-write-actions-are-curated-tools-with-allow-listed-properties-req-007
	 */
	private static function typeRefusal(string $name, bool $isList): array {
		if ($isList === true) {
			return self::error(message: 'Field "' . $name . '" must be a list of ids.');
		}

		return self::error(message: 'Field "' . $name . '" must be text.');
	}//end typeRefusal()

	/**
	 * The refusal of one field name, or null when the draft may carry it.
	 *
	 * @param string $name The field name.
	 *
	 * @return array{error: array{code: string, message: string}}|null The refusal.
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-write-actions-are-curated-tools-with-allow-listed-properties-req-007
	 */
	private function fieldRefusal(string $name): ?array {
		if (in_array($name, self::PUBLISH_FIELDS, true) === true || str_starts_with($name, 'retention') === true) {
			return self::error(
				message: 'Field "' . $name . '" cannot be set by this tool: a draft carries no publication date, '
					. 'withdrawal date, lifecycle state or retention. Publishing is a separate, approved step.'
			);
		}

		if (array_key_exists($name, self::DRAFT_FIELDS) === false) {
			return self::error(
				message: 'Field "' . $name . '" is not accepted. A draft takes only: ' . implode(', ', array_keys(self::DRAFT_FIELDS)) . '.'
			);
		}

		return null;
	}//end fieldRefusal()

	/**
	 * The trimmed value of one field, or null when its type is wrong.
	 *
	 * @param mixed $value  The value.
	 * @param bool  $isList Whether the field is a list of ids.
	 *
	 * @return string|list<string>|null The value.
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-write-actions-are-curated-tools-with-allow-listed-properties-req-007
	 */
	private function fieldValue(mixed $value, bool $isList): string|array|null {
		if ($isList === false && is_string($value) === true) {
			return trim($value);
		}

		if ($isList === false || self::isIdList(value: $value) === false) {
			return null;
		}

		return array_values(array_unique(array_map('trim', $value)));
	}//end fieldValue()

	/**
	 * Whether the value is a list whose every entry is a non-empty string; an empty list is one.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool
	 *
	 * @psalm-assert-if-true list<string> $value
	 */
	private static function isIdList(mixed $value): bool {
		if (is_array($value) === false || array_is_list($value) === false) {
			return false;
		}

		return count(array_filter($value, static fn (mixed $id): bool => self::isId(id: $id))) === count($value);
	}//end isIdList()

	/**
	 * Whether the value is a non-empty string once trimmed.
	 *
	 * @param mixed $id The value.
	 *
	 * @return bool
	 */
	private static function isId(mixed $id): bool {
		return is_string($id) === true && trim($id) !== '';
	}//end isId()

	/**
	 * The publication ids of a publish call: a non-empty list of distinct non-empty strings, at most $max.
	 *
	 * @param mixed $ids What the agent sent.
	 * @param int   $max The most ids one call takes.
	 *
	 * @return array{ids: list<string>}|array{error: array{code: string, message: string}} The ids, or the refusal.
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-write-actions-are-curated-tools-with-allow-listed-properties-req-007
	 */
	public function publicationIds(mixed $ids, int $max): array {
		$refusal = self::idsRefusal(ids: $ids);
		if ($refusal !== null) {
			return $refusal;
		}

		$clean = array_values(array_unique(array_map('trim', $ids)));
		if (count($clean) > $max) {
			return self::error(message: 'At most ' . $max . ' publications can be published in one call.');
		}

		return ['ids' => $clean];
	}//end publicationIds()

	/**
	 * The refusal of ids that are not a non-empty list of publication ids, or null when they are.
	 *
	 * @param mixed $ids What the agent sent.
	 *
	 * @return array{error: array{code: string, message: string}}|null
	 */
	private static function idsRefusal(mixed $ids): ?array {
		if (self::isNonEmptyList(value: $ids) === false) {
			return self::error(message: 'Field "ids" must be a non-empty list of publication ids.');
		}

		if (self::isIdList(value: $ids) === false) {
			return self::error(message: 'Every entry of "ids" must be a publication id.');
		}

		return null;
	}//end idsRefusal()

	/**
	 * Whether the value is a list with at least one entry.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool
	 */
	private static function isNonEmptyList(mixed $value): bool {
		return is_array($value) === true && $value !== [] && array_is_list($value) === true;
	}//end isNonEmptyList()

	/**
	 * The reason an agent gives for a withdrawal or an archive, trimmed.
	 *
	 * The reason travels on the task a publisher completes, so a call without one is refused.
	 *
	 * @param mixed $reason The reason argument.
	 *
	 * @return array{reason: string}|array{error: array{code: string, message: string}} The reason, or the envelope.
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
	 */
	public function reason(mixed $reason): array {
		if (is_string($reason) === false || trim($reason) === '') {
			return self::error(message: 'Field "reason" must say why, in a sentence a publisher can act on.');
		}

		if (mb_strlen(trim($reason)) > self::MAX_REASON) {
			return self::error(message: 'Field "reason" may be at most ' . self::MAX_REASON . ' characters.');
		}

		return ['reason' => trim($reason)];
	}//end reason()

	/**
	 * The invalid-arguments envelope.
	 *
	 * @param string $message The fixed message.
	 *
	 * @return array{error: array{code: string, message: string}} The envelope.
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-write-actions-are-curated-tools-with-allow-listed-properties-req-007
	 */
	private static function error(string $message): array {
		return ['error' => ['code' => 'invalid_arguments', 'message' => $message]];
	}//end error()
}//end class
