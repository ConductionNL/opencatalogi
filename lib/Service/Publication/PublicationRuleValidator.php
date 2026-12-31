<?php

/**
 * OpenCatalogi publication rule validator.
 *
 * What makes a publication rule unusable: no record type, no anonymous
 * properties, no information category this app serves, or a condition that
 * cannot be read.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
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
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-a-record-type-is-readable-without-an-account-with-the-visible-parts-chosen-req-pin-101
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

/**
 * Lists the errors of a publication rule.
 *
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-a-record-type-is-readable-without-an-account-with-the-visible-parts-chosen-req-pin-101
 */
final class PublicationRuleValidator {

	/**
	 * Every error of a rule: the rule's own, then each condition's, in order.
	 *
	 * @param array<string, mixed> $rule The publication rule.
	 * @param string|null $category The information category the rule names, null when it names none this app serves.
	 *
	 * @return array<int, string> The errors.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-a-record-type-is-readable-without-an-account-with-the-visible-parts-chosen-req-pin-101
	 */
	public function errors(array $rule, ?string $category): array {
		return array_merge(
			$this->ruleErrors(rule: $rule, category: $category),
			$this->conditionsErrors(conditions: ($rule['conditions'] ?? []))
		);
	}//end errors()

	/**
	 * What a rule lacks: the record type it governs, the properties an
	 * anonymous reader may read, the category it files its records under.
	 *
	 * @param array<string, mixed> $rule The publication rule.
	 * @param string|null $category The category it names, null for none this app serves.
	 *
	 * @return array<int, string> The errors.
	 */
	private function ruleErrors(array $rule, ?string $category): array {
		$errors = [];
		if (trim((string)($rule['recordType'] ?? '')) === '') {
			$errors[] = 'A publication rule must name the record type it governs.';
		}

		if (self::listsAnonymousProperties(rule: $rule) === false) {
			$errors[] = 'A publication rule must name the properties an anonymous reader may read, even if that is none.';
		}

		if ($category === null) {
			$errors[] = 'A publication rule must name, in wooCategory, one of the Woo information categories this app serves.';
		}

		return $errors;
	}//end ruleErrors()

	/**
	 * Whether a rule lists its `anonymousProperties` as a non-empty array.
	 *
	 * @param array<string, mixed> $rule The publication rule.
	 *
	 * @return bool
	 */
	private static function listsAnonymousProperties(array $rule): bool {
		$properties = ($rule['anonymousProperties'] ?? null);
		return is_array($properties) === true && $properties !== [];
	}//end listsAnonymousProperties()

	/**
	 * The errors of every condition, in order.
	 *
	 * @param mixed $conditions The rule's conditions.
	 *
	 * @return array<int, string> The errors.
	 */
	private function conditionsErrors(mixed $conditions): array {
		$errors = [];
		foreach ($conditions as $index => $condition) {
			array_push($errors, ...$this->conditionErrors(index: $index, condition: $condition));
		}

		return $errors;
	}//end conditionsErrors()

	/**
	 * The errors of one condition: unreadable, or naming no property or an
	 * unknown operator.
	 *
	 * @param int|string $index The condition's position.
	 * @param mixed $condition The condition.
	 *
	 * @return array<int, string> The errors.
	 */
	private function conditionErrors(int|string $index, mixed $condition): array {
		if (is_array($condition) === false) {
			return ['Condition ' . $index . ' cannot be read.'];
		}

		$errors = [];
		if (trim((string)($condition['property'] ?? '')) === '') {
			$errors[] = 'Condition ' . $index . ' names no property.';
		}

		$operator = (string)($condition['operator'] ?? '');
		if (in_array($operator, PublicationRuleService::OPERATORS, true) === false) {
			$errors[] = 'Condition ' . $index . ' uses an operator this app does not know: "' . $operator . '".';
		}

		return $errors;
	}//end conditionErrors()
}//end class
