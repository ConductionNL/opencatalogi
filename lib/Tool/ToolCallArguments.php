<?php

/**
 * OpenCatalogi tool call arguments.
 *
 * The arguments an LLM tool call is made with: named arguments as given,
 * positional ones cast to the types of the method they call.
 *
 * @category Tool
 * @package  OCA\OpenCatalogi\Tool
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
 * @spec openspec/specs/cms-tool/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tool;

use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Casts the arguments of a tool call to the called method's parameter types.
 *
 * @spec openspec/specs/cms-tool/spec.md
 */
final class ToolCallArguments {

	/**
	 * The arguments to call a method with: named arguments as given, positional ones cast to the method's types.
	 *
	 * The LLM sends the text 'null' for an absent value; it becomes the parameter's default.
	 *
	 * @param object $target The object the method is called on.
	 * @param string $method The method to call.
	 * @param array $arguments The arguments of the magic call.
	 *
	 * @return array The arguments to spread into the call.
	 *
	 * @spec openspec/specs/cms-tool/spec.md
	 */
	public function forCall(object $target, string $method, array $arguments): array {
		if (array_keys($arguments) !== range(0, (count($arguments) - 1))) {
			return $arguments;
		}

		$typedArguments = [];
		foreach ((new ReflectionMethod($target, $method))->getParameters() as $index => $param) {
			$typedArguments[] = $this->resolveParameterValue(param: $param, value: ($arguments[$index] ?? null));
		}

		return $typedArguments;
	}//end forCall()

	/**
	 * Resolve a parameter value, handling null and type casting.
	 *
	 * @param ReflectionParameter $param The reflection parameter.
	 * @param mixed $value The current value.
	 *
	 * @return mixed The resolved value.
	 *
	 * @spec openspec/specs/cms-tool/spec.md
	 */
	private function resolveParameterValue(ReflectionParameter $param, mixed $value): mixed {
		if ($value === 'null' || $value === null) {
			// Use default value if available, otherwise null.
			if ($param->isDefaultValueAvailable() === true) {
				return $param->getDefaultValue();
			}

			return null;
		}

		if ($param->hasType() === true) {
			return $this->castParameterValue(param: $param, value: $value);
		}

		return $value;
	}//end resolveParameterValue()

	/**
	 * Cast a parameter value based on its reflection type.
	 *
	 * @param ReflectionParameter $param The reflection parameter.
	 * @param mixed $value The current value.
	 *
	 * @return mixed The cast value.
	 *
	 * @spec openspec/specs/cms-tool/spec.md
	 */
	private function castParameterValue(ReflectionParameter $param, mixed $value): mixed {
		$type = $param->getType();
		if ($type === null || ($type instanceof ReflectionNamedType) === false) {
			return $value;
		}

		return match ($type->getName()) {
			'int' => (int)$value,
			'float' => (float)$value,
			'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
			'string' => (string)$value,
			'array' => $this->castToArray(value: $value),
			default => $value,
		};

	}//end castParameterValue()

	/**
	 * Cast a value to array, returning empty array if not already an array.
	 *
	 * @param mixed $value The value to cast.
	 *
	 * @return array The resulting array.
	 *
	 * @spec openspec/specs/cms-tool/spec.md
	 */
	private function castToArray(mixed $value): array {
		if (is_array($value) === true) {
			return $value;
		}

		return [];
	}//end castToArray()
}//end class
