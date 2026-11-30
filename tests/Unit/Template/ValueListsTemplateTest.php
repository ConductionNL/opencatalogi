<?php

/**
 * The public value-lists page as templates/value-lists.php renders it.
 *
 * @category Test
 * @package  Unit\Template
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @version GIT: <git_id>
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

// phpcs:disable Squiz.NamingConventions.ValidVariableName.NotCamelCaps -- the template reads Nextcloud's `$_` parameter array.

namespace Unit\Template;

use OCP\IL10N;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/TemplateFunctions.php';

/**
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-every-list-entry-is-on-one-page-for-integrators-req-wvc-004
 */
class ValueListsTemplateTest extends TestCase {

	private const TEMPLATE = __DIR__ . '/../../../templates/value-lists.php';

	/**
	 * Render the template with the given groups.
	 *
	 * @param array<int, array<string, mixed>> $groups   The groups, as ValueListsService::grouped() answers.
	 * @param string                           $selected The chosen scheme.
	 *
	 * @return string The HTML.
	 */
	private function render(array $groups, string $selected = ''): string {
		$l = $this->createMock(originalClassName: IL10N::class);
		$l->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []) => str_replace(
				search: array_map(callback: static fn ($key) => '{' . $key . '}', array: array_keys(array: $parameters)),
				replace: array_values(array: $parameters),
				subject: $text
			)
		);
		$_ = [
			'groups' => $groups,
			'schemes' => ['documentsoorten', 'weigeringsgronden'],
			'selected' => $selected,
		];

		ob_start();
		include self::TEMPLATE;

		return (string)ob_get_clean();
	}//end render()

	/**
	 * One documentsoorten group with two entries.
	 *
	 * @return array<int, array<string, mixed>> The groups.
	 */
	private function documentsoorten(): array {
		$set = 'https://identifier.overheid.nl/tooi/set/ccw_plooi_documentsoorten';
		return [[
			'scheme' => 'documentsoorten',
			'schemeUri' => $set,
			'lastRefreshAt' => '2026-11-29T03:00:00+00:00',
			'unavailable' => false,
			'entries' => [
				$this->entry(set: $set, code: 'c_a', label: 'advies', status: 'active'),
				$this->entry(set: $set, code: 'c_b', label: 'brief <oud>', status: 'deprecated'),
			],
		]];
	}//end documentsoorten()

	/**
	 * One documentsoorten entry.
	 *
	 * @param string $set    The scheme URI.
	 * @param string $code   The code.
	 * @param string $label  The label.
	 * @param string $status active or deprecated.
	 *
	 * @return array<string, string> The entry.
	 */
	private function entry(string $set, string $code, string $label, string $status): array {
		return [
			'scheme' => 'documentsoorten',
			'schemeUri' => $set,
			'code' => $code,
			'label' => $label,
			'uri' => 'https://identifier.overheid.nl/tooi/def/thes/kern/' . $code,
			'status' => $status,
		];
	}//end entry()

	/**
	 * Each entry shows its code, label, URI and status, with one copy button carrying the URI.
	 *
	 * @return void
	 */
	public function testEachEntryHasACopyButtonForItsUri(): void {
		$html = $this->render(groups: $this->documentsoorten(), selected: 'documentsoorten');

		$this->assertSame(expected: 2, actual: substr_count(haystack: $html, needle: 'class="oc-value-lists__copy"'));
		$this->assertStringContainsString(needle: 'data-uri="https://identifier.overheid.nl/tooi/def/thes/kern/c_a"', haystack: $html);
		$this->assertStringContainsString(needle: '<code>c_b</code>', haystack: $html);
		$this->assertStringContainsString(needle: '>Deprecated<', haystack: $html);
		$this->assertStringContainsString(needle: '>Active<', haystack: $html);
		$this->assertStringContainsString(needle: 'Last refreshed 2026-11-29T03:00:00+00:00', haystack: $html);
		$this->assertStringContainsString(needle: '<option value="documentsoorten" selected>', haystack: $html);
		$this->assertStringContainsString(needle: 'href="api/value-lists?scheme=documentsoorten"', haystack: $html);
	}//end testEachEntryHasACopyButtonForItsUri()

	/**
	 * A label from the register is printed escaped.
	 *
	 * @return void
	 */
	public function testALabelIsEscaped(): void {
		$html = $this->render(groups: $this->documentsoorten());

		$this->assertStringContainsString(needle: 'brief &lt;oud&gt;', haystack: $html);
		$this->assertStringNotContainsString(needle: '<oud>', haystack: $html);
	}//end testALabelIsEscaped()

	/**
	 * A list that cannot be read says so and shows no table.
	 *
	 * @return void
	 */
	public function testAnUnavailableListSaysSo(): void {
		$html = $this->render(groups: [[
			'scheme' => 'weigeringsgronden',
			'schemeUri' => '',
			'lastRefreshAt' => null,
			'unavailable' => true,
			'entries' => [],
		]]);

		$this->assertStringContainsString(needle: 'This list cannot be read right now.', haystack: $html);
		$this->assertStringNotContainsString(needle: '<table', haystack: $html);
	}//end testAnUnavailableListSaysSo()
}//end class
