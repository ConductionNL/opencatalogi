<?php

/**
 * Tests for CouncilSourceTemplates: reading the template file and finding a source's system.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/changes/council-documents-from-notubiz-and-ibabs/specs/council-documents-harvest/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use OCA\OpenCatalogi\Service\CouncilSourceTemplates;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * @covers \OCA\OpenCatalogi\Service\CouncilSourceTemplates
 */
class CouncilSourceTemplatesTest extends TestCase {

	/**
	 * A scratch app root.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Make the scratch root.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir() . '/council-templates-' . bin2hex(random_bytes(4));
		mkdir($this->root);
	}//end setUp()

	/**
	 * Remove the scratch root.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		@unlink($this->root . '/sources.json');
		@rmdir($this->root);
		parent::tearDown();
	}//end tearDown()

	/**
	 * The shipped file lists Notubiz and iBabs, each with its source.
	 *
	 * @return void
	 */
	public function testTheShippedFileListsBothSystems(): void {
		$templates = new CouncilSourceTemplates(appRoot: __DIR__ . '/../../..', file: '/lib/Settings/council-documents-sources.json');

		$all = $templates->all();

		$this->assertSame(['notubiz', 'ibabs'], array_keys($all));
		$this->assertSame('notubiz', $templates->kindOf(sourceSlug: (string)$all['notubiz']['source']));
		$this->assertSame('ibabs', $templates->kindOf(sourceSlug: (string)$all['ibabs']['source']));
	}//end testTheShippedFileListsBothSystems()

	/**
	 * The templates match integriq's schemas: a synchronization's `conditions` is a
	 * list of JsonLogic filters, a rule's `conditions` one JsonLogic object. With an
	 * object for the synchronization, integriq refused the set-up (HTTP 500, found
	 * live on a sandbox instance with integriq development).
	 *
	 * @return void
	 */
	public function testTheTemplatesMatchIntegriqsConditionShapes(): void {
		$templates = new CouncilSourceTemplates(appRoot: __DIR__ . '/../../..', file: '/lib/Settings/council-documents-sources.json');

		foreach ($templates->all() as $kind => $template) {
			$this->assertTrue(
				condition: array_is_list($template['synchronization']['conditions']),
				message: $kind.': a synchronization takes a list of conditions'
			);
			$this->assertFalse(
				condition: array_is_list($template['rule']['conditions']),
				message: $kind.': a rule takes one JsonLogic object'
			);
		}
	}//end testTheTemplatesMatchIntegriqsConditionShapes()

	/**
	 * The Notubiz synchronization reads the public events endpoint, which needs
	 * no token, for a rolling window of 30 days back and 30 days ahead. The
	 * /documents endpoint answers only with a token.
	 *
	 * @return void
	 */
	public function testTheNotubizTemplateReadsThePublicEventsEndpoint(): void {
		$templates = new CouncilSourceTemplates(appRoot: __DIR__ . '/../../..', file: '/lib/Settings/council-documents-sources.json');
		$config    = $templates->all()['notubiz']['synchronization']['sourceConfig'];

		$this->assertSame('/events', $config['endpoint']);
		$this->assertSame('events', $config['resultsPosition']);
		$this->assertSame(
			[
				'organisation_id' => '{{ source.configuration.organisation_id }}',
				'date_from' => "{{ date('-30 days')|date('Y-m-d H:i:s') }}",
				'date_to' => "{{ date('+30 days')|date('Y-m-d H:i:s') }}",
				'format' => 'json',
				'version' => '1.21.1',
			],
			$config['query']
		);
		$this->assertSame('document.url', $templates->all()['notubiz']['rule']['configuration']['fetch_file']['filePath']);
	}//end testTheNotubizTemplateReadsThePublicEventsEndpoint()

	/**
	 * The date window renders to Notubiz's `Y-m-d H:i:s` format under Twig's
	 * `date` function and filter, the two integriq's call sandbox allows.
	 *
	 * @return void
	 */
	public function testTheNotubizDateWindowRendersInNotubizsFormat(): void {
		$templates = new CouncilSourceTemplates(appRoot: __DIR__ . '/../../..', file: '/lib/Settings/council-documents-sources.json');
		$query     = $templates->all()['notubiz']['synchronization']['sourceConfig']['query'];
		$twig      = new Environment(new ArrayLoader([]), ['autoescape' => false]);
		$context   = ['source' => ['configuration' => ['organisation_id' => '262']]];

		$this->assertSame('262', $twig->createTemplate($query['organisation_id'])->render($context));
		$from = $twig->createTemplate($query['date_from'])->render($context);
		$to   = $twig->createTemplate($query['date_to'])->render($context);
		$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $from);
		$this->assertEqualsWithDelta(60 * 86400, strtotime($to) - strtotime($from), 3700, 'sixty days, give or take a daylight saving change');
		$this->assertEqualsWithDelta(time() - (30 * 86400), strtotime($from), 3700);
	}//end testTheNotubizDateWindowRendersInNotubizsFormat()

	/**
	 * An unknown source is refused with its slug in the message.
	 *
	 * @return void
	 */
	public function testAnUnknownSourceIsRefused(): void {
		file_put_contents($this->root . '/sources.json', json_encode(['kinds' => ['notubiz' => ['source' => 'notubiz-src']]]));
		$templates = new CouncilSourceTemplates(appRoot: $this->root, file: '/sources.json');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Choose a Notubiz or iBabs source: "other" is not one.');
		$templates->kindOf(sourceSlug: 'other');
	}//end testAnUnknownSourceIsRefused()

	/**
	 * A missing file is refused, naming the file, without a PHP warning.
	 *
	 * @return void
	 */
	public function testAMissingFileIsRefused(): void {
		$templates = new CouncilSourceTemplates(appRoot: $this->root, file: '/absent.json');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The council source file /absent.json is missing or not valid.');
		$templates->all();
	}//end testAMissingFileIsRefused()

	/**
	 * A file without a `kinds` object is refused.
	 *
	 * @return void
	 */
	public function testAFileWithoutKindsIsRefused(): void {
		file_put_contents($this->root . '/sources.json', '{"kinds": "none"}');
		$templates = new CouncilSourceTemplates(appRoot: $this->root, file: '/sources.json');

		$this->expectException(RuntimeException::class);
		$templates->all();
	}//end testAFileWithoutKindsIsRefused()
}//end class
