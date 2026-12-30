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
	 * The rows section lists the retention fields of the old report, in the old order.
	 *
	 * @return void
	 */
	public function testTheRowsListTheRetentionFieldsInTheOldOrder(): void {
		$sections = $this->template()['sections'];

		$this->assertCount(1, $sections);
		$this->assertSame('rows', $sections[0]['type']);
		$this->assertSame(
			['id', 'title', 'publicationDate', 'retentionCategory', 'retentionTermMonths', 'retentionExpiresAt', 'status'],
			$sections[0]['columns']
		);
	}//end testTheRowsListTheRetentionFieldsInTheOldOrder()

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
