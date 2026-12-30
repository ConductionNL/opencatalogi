<?php

/**
 * The retention report template: where it reads, which columns it lists and which formats it renders.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/changes/retention-report-template/specs/publication-retention-lifecycle/spec.md
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters -- PHPUnit assertion and mock helpers take positional arguments.

namespace OCA\OpenCatalogi\Tests\Unit\Settings;

use OCA\OpenCatalogi\Service\SettingsService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The shipped template, read as OpenRegister imports it.
 */
class RetentionReportTemplateTest extends TestCase {

	/**
	 * The retention seed object of the merged register configuration.
	 *
	 * @return array<string, mixed>
	 */
	private function template(): array {
		$root = dirname(__DIR__, 3) . '/lib/Settings';
		$base = json_decode((string)file_get_contents($root . '/publication_register.json'), true, flags: JSON_THROW_ON_ERROR);

		$merge  = new ReflectionMethod(SettingsService::class, 'mergeRegisterFragments');
		$merged = $merge->invoke(null, $base, $root . '/register.d');
		foreach (($merged['components']['objects'] ?? []) as $object) {
			if (($object['@self']['slug'] ?? null) === 'retention') {
				return $object;
			}
		}

		$this->fail('No retention report template is shipped.');
	}//end template()

	/**
	 * The template reads the publications and filters them by the catalog parameter.
	 *
	 * @return void
	 */
	public function testItReadsThePublicationsOfOneCatalog(): void {
		$template = $this->template();

		$this->assertSame('opencatalogi', $template['app']);
		$this->assertSame('publication', $template['dataSource']['schema']);
		$this->assertSame('publicationDate', $template['dateField']);
		$this->assertSame(['$param' => 'catalog'], $template['dataSource']['filters']['catalog']);
		$this->assertFalse($template['parameters'][0]['required']);
	}//end testItReadsThePublicationsOfOneCatalog()

	/**
	 * The rows section lists the retention fields and the last decision, in the old order.
	 *
	 * @return void
	 */
	public function testTheRowsListTheRetentionFieldsInTheOldOrder(): void {
		$sections = $this->template()['sections'];

		$this->assertCount(1, $sections);
		$this->assertSame('rows', $sections[0]['type']);
		$this->assertSame(
			[
				'id', 'title', 'publicationDate', 'retentionCategory', 'retentionTermMonths', 'retentionExpiresAt', 'status',
				'actionTaken', 'decisionBy', 'decisionAt', 'decisionNote',
			],
			array_map(static fn (mixed $column): string => (string)($column['title'] ?? $column), $sections[0]['columns'])
		);
		$this->assertSame(
			['field' => 'retentionDecisionLog', 'last' => 'decision', 'title' => 'actionTaken', 'otherwise' => 'pending'],
			$sections[0]['columns'][7]
		);
	}//end testTheRowsListTheRetentionFieldsInTheOldOrder()

	/**
	 * Publications with a decision log of two entries, an empty one, none, and partial fields.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: array<int, string>}>
	 */
	public static function publications(): array {
		return [
			'two decisions' => [[
				'id' => 'p1', 'title' => 'Besluit A', 'publicationDate' => '2024-02-01', 'retentionCategory' => 'besluit',
				'retentionTermMonths' => 24, 'retentionExpiresAt' => '2026-02-01', 'status' => 'published',
				'retentionDecisionLog' => [
					['decision' => 'extend', 'by' => 'anna', 'at' => '2026-02-02', 'note' => 'Lopend dossier'],
					['decision' => 'depublish', 'by' => 'bram', 'at' => '2026-08-02', 'note' => 'Termijn verstreken'],
				],
			], ['p1', 'Besluit A', '2024-02-01', 'besluit', '24', '2026-02-01', 'published', 'depublish', 'bram', '2026-08-02', 'Termijn verstreken']],
			'empty log' => [[
				'id' => 'p2', 'title' => 'Besluit B', 'publicationDate' => '2025-01-01', 'retentionCategory' => 'advies',
				'retentionTermMonths' => 60, 'retentionExpiresAt' => '2030-01-01', 'status' => 'published', 'retentionDecisionLog' => [],
			], ['p2', 'Besluit B', '2025-01-01', 'advies', '60', '2030-01-01', 'published', 'pending', '', '', '']],
			'no log and missing fields' => [
				['id' => 'p3', 'title' => 'Besluit C', 'publicationDate' => '2025-06-30'],
				['p3', 'Besluit C', '2025-06-30', '', '', '', '', 'pending', '', '', ''],
			],
			'decision without note' => [[
				'id' => 'p4', 'title' => 'Besluit D', 'publicationDate' => '2025-03-03', 'retentionDecisionLog' => [['decision' => 'keep', 'by' => 'carl']],
			], ['p4', 'Besluit D', '2025-03-03', '', '', '', '', 'keep', 'carl', '', '']],
		];
	}//end publications()

	/**
	 * Parity: the template's columns show what the old RetentionReport row showed for the same publication.
	 *
	 * The expected rows are the output of the removed `RetentionReport::row()` for
	 * these publications, captured before it was removed (opencatalogi#3935).
	 *
	 * The engine's cells are read as the `rows` section reads them: a field name is the
	 * publication's field, a `last` column the field of the log's final entry or its
	 * `otherwise`. The old row is text, so both sides are compared as text, an empty
	 * cell as ''.
	 *
	 * @param array<string, mixed> $publication The publication.
	 * @param array<int, string>   $old         The old report's row.
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('publications')]
	public function testTheTemplateShowsWhatTheOldReportShowed(array $publication, array $old): void {
		$cells = [];
		foreach ($this->template()['sections'][0]['columns'] as $column) {
			$cells[] = (string)(self::engineCell($column, $publication) ?? '');
		}

		$this->assertSame($old, $cells);
	}//end testTheTemplateShowsWhatTheOldReportShowed()

	/**
	 * One cell as the engine's rows section shows it.
	 *
	 * @param mixed                $column      The configured column.
	 * @param array<string, mixed> $publication The publication.
	 *
	 * @return mixed
	 */
	private static function engineCell(mixed $column, array $publication): mixed {
		if (is_string($column) === true) {
			return ($publication[$column] ?? null);
		}

		$list = ($publication[$column['field']] ?? null);
		if (isset($column['last']) === false) {
			return $list;
		}

		if (is_array($list) === false || $list === [] || is_array(end($list)) === false) {
			return ($column['otherwise'] ?? null);
		}

		return (end($list)[$column['last']] ?? null);
	}//end engineCell()

	/**
	 * Only administrators may render it, as the old admin-only export, and it lists as many publications as the old one read.
	 *
	 * @return void
	 */
	public function testOnlyAdministratorsRenderItUpToTheOldRowCount(): void {
		$template = $this->template();

		$this->assertSame(['groups' => ['admin']], $template['audience']);
		$this->assertSame(10000, $template['sections'][0]['limit']);
	}//end testOnlyAdministratorsRenderItUpToTheOldRowCount()

	/**
	 * Every format the engine writes is offered.
	 *
	 * @return void
	 */
	public function testEveryEngineFormatIsOffered(): void {
		$formats = $this->template()['formats'];
		sort($formats);

		$this->assertSame(['csv', 'html', 'ods', 'pdf', 'xlsx'], $formats);
	}//end testEveryEngineFormatIsOffered()
}//end class
