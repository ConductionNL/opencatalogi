<?php

/**
 * Finds schema.org nodes of given types in a page's JSON-LD blocks.
 *
 * Reads every `<script type="application/ld+json">` of a page, flattens
 * lists and `@graph`, and matches `@type` by its short name, so `Dataset`,
 * `schema:Dataset` and `https://schema.org/Dataset` are one type.
 *
 * @category Harvest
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
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-a-website-or-cms-is-a-standing-harvest-source-req-hpp-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use DOMXPath;

/**
 * The first JSON-LD node of a page whose type is one of the given types.
 *
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.5
 */
final class SchemaOrgNodes {

	/**
	 * The page's first JSON-LD node of one of the types, or null.
	 *
	 * @param DOMXPath           $xpath The page.
	 * @param array<int, string> $types The schema.org types, by short name.
	 *
	 * @return array<mixed>|null The node.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.5
	 */
	public function first(DOMXPath $xpath, array $types): ?array {
		foreach ($xpath->query('//script[@type="application/ld+json"]') as $script) {
			$node = $this->firstInScript(text: (string) $script->textContent, types: $types);
			if ($node !== null) {
				return $node;
			}
		}

		return null;
	}//end first()

	/**
	 * The first node of one of the types in a JSON-LD script's text, or null.
	 *
	 * @param string       $text  The script's text.
	 * @param list<string> $types The schema.org types, by short name.
	 *
	 * @return array<string, mixed>|null The node.
	 */
	private function firstInScript(string $text, array $types): ?array {
		$decoded = json_decode(trim($text), true);
		if (is_array($decoded) === false) {
			return null;
		}

		foreach ($this->nodesOf(block: $decoded) as $node) {
			if ($this->hasType(node: $node, types: $types) === true) {
				return $node;
			}
		}

		return null;
	}//end firstInScript()

	/**
	 * The nodes of one block: itself, its list entries and its `@graph`.
	 *
	 * @param array<mixed> $block The decoded block.
	 *
	 * @return array<int, array<mixed>> The nodes.
	 */
	private function nodesOf(array $block): array {
		if (array_is_list($block) === true) {
			return $this->listNodes(block: $block);
		}

		$nodes = [$block];
		if (is_array($block['@graph'] ?? null) === true) {
			$nodes = array_merge($nodes, $this->nodesOf(block: array_values($block['@graph'])));
		}

		return $nodes;
	}//end nodesOf()

	/**
	 * The nodes of every array entry of a JSON-LD list.
	 *
	 * @param array<int, mixed> $block The list.
	 *
	 * @return array<int, array<string, mixed>> The nodes.
	 */
	private function listNodes(array $block): array {
		$nodes = [];
		foreach ($block as $entry) {
			if (is_array($entry) === true) {
				$nodes = array_merge($nodes, $this->nodesOf(block: $entry));
			}
		}

		return $nodes;
	}//end listNodes()

	/**
	 * Whether a node's `@type` is one of the types.
	 *
	 * @param array<mixed>       $node  The node.
	 * @param array<int, string> $types The types, by short name.
	 *
	 * @return bool
	 */
	private function hasType(array $node, array $types): bool {
		foreach (self::declaredTypes(node: $node) as $type) {
			if (is_string($type) === true && in_array(self::shortName(type: $type), $types, true) === true) {
				return true;
			}
		}

		return false;
	}//end hasType()

	/**
	 * The types a node declares in `@type`, as a list; empty when it declares none.
	 *
	 * @param array<string, mixed> $node The node.
	 *
	 * @return array<mixed> The declared types.
	 */
	private static function declaredTypes(array $node): array {
		$declared = ($node['@type'] ?? []);
		if (is_string($declared) === true) {
			return [$declared];
		}

		if (is_array($declared) === false) {
			return [];
		}

		return $declared;
	}//end declaredTypes()

	/**
	 * A type's short name: `https://schema.org/Dataset` and `schema:Dataset` are `Dataset`.
	 *
	 * @param string $type The type.
	 *
	 * @return string The short name.
	 */
	private static function shortName(string $type): string {
		$parts = preg_split('#[/:\#]#', trim($type));
		return (string) end($parts);
	}//end shortName()
}//end class
