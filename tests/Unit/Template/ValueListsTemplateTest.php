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

namespace Unit\Template;

use OCP\IL10N;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/TemplateFunctions.php';

/**
 * @spec openspec/changes/woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-every-list-entry-is-on-one-page-for-integrators-req-wvc-004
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
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []) => str_replace(
				array_map(static fn ($key) => '{' . $key . '}', array_keys($parameters)),
				array_values($parameters),
				$text
			)
		);
		$_ = [
			'groups' => $groups,
			'schemes' => ['documentsoorten', 'weigeringsgronden'],
			'selected' => $selected,
			'jsonUrl' => '/index.php/apps/opencatalogi/api/value-lists',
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
				['scheme' => 'documentsoorten', 'schemeUri' => $set, 'code' => 'c_a', 'label' => 'advies', 'uri' => 'https://identifier.overheid.nl/tooi/def/thes/kern/c_a', 'status' => 'active'],
				['scheme' => 'documentsoorten', 'schemeUri' => $set, 'code' => 'c_b', 'label' => 'brief <oud>', 'uri' => 'https://identifier.overheid.nl/tooi/def/thes/kern/c_b', 'status' => 'deprecated'],
			],
		]];
	}//end documentsoorten()

	/**
	 * Each entry shows its code, label, URI and status, with one copy button carrying the URI.
	 *
	 * @return void
	 */
	public function testEachEntryHasACopyButtonForItsUri(): void {
		$html = $this->render(groups: $this->documentsoorten(), selected: 'documentsoorten');

		$this->assertSame(2, substr_count($html, 'class="oc-value-lists__copy"'));
		$this->assertStringContainsString('data-uri="https://identifier.overheid.nl/tooi/def/thes/kern/c_a"', $html);
		$this->assertStringContainsString('<code>c_b</code>', $html);
		$this->assertStringContainsString('>Deprecated<', $html);
		$this->assertStringContainsString('>Active<', $html);
		$this->assertStringContainsString('Last refreshed 2026-11-29T03:00:00+00:00', $html);
		$this->assertStringContainsString('<option value="documentsoorten" selected>', $html);
		$this->assertStringContainsString('href="/index.php/apps/opencatalogi/api/value-lists"', $html);
	}//end testEachEntryHasACopyButtonForItsUri()

	/**
	 * A label from the register is printed escaped.
	 *
	 * @return void
	 */
	public function testALabelIsEscaped(): void {
		$html = $this->render(groups: $this->documentsoorten());

		$this->assertStringContainsString('brief &lt;oud&gt;', $html);
		$this->assertStringNotContainsString('<oud>', $html);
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

		$this->assertStringContainsString('This list cannot be read right now.', $html);
		$this->assertStringNotContainsString('<table', $html);
	}//end testAnUnavailableListSaysSo()
}//end class
