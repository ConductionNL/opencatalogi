<?php

/**
 * Tests for the per-feed DCAT-AP-NL check: switched off, with the feed's own shape, and what a refusal records.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

use EasyRdf\Graph;
use OCA\OpenCatalogi\Harvest\DatasetShapeCheck;
use OCA\OpenCatalogi\Harvest\HarvestRead;
use OCA\OpenRegister\Db\Source;
use OCA\OpenRegister\Service\Sync\HarvestHttpClient;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RecordedSourceHttp.php';

/**
 * @covers \OCA\OpenCatalogi\Harvest\DatasetShapeCheck
 * @uses \OCA\OpenCatalogi\Harvest\HarvestRead
 * @uses \OCA\OpenCatalogi\Harvest\HarvestItems
 * @uses \OCA\OpenCatalogi\Harvest\ShaclValidator
 * @uses \OCA\OpenCatalogi\Harvest\ShaclShapes
 * @uses \OCA\OpenCatalogi\Harvest\ShaclTermChecks
 */
class DatasetShapeCheckTest extends TestCase {

	private const DATASET = 'https://data.example.nl/d/1';

	private const SHAPE_URL = 'https://shapes.example.nl/gemeente.ttl';

	/**
	 * Skip where OpenRegister's harvest classes are not next to the app.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (class_exists(HarvestHttpClient::class) === false) {
			$this->markTestSkipped(message: 'OpenRegister\'s harvest classes are not next to the app.');
		}
	}//end setUp()

	/**
	 * A read of a feed with the given config, over recorded pages.
	 *
	 * @param array<string, mixed> $config The feed config.
	 * @param array<string, array{0: int, 1: array<string, string>, 2: string}> $pages The recorded pages.
	 *
	 * @return HarvestRead
	 */
	private function read(array $config, array $pages = []): HarvestRead {
		$source = new Source();
		$source->setConfig($config);

		return new HarvestRead(source: $source, since: null, http: (new RecordedSourceHttp(pages: $pages))->client(test: $this));
	}//end read()

	/**
	 * A dataset with only a type: it misses every mandatory DCAT-AP-NL property.
	 *
	 * @return array<string, mixed>
	 */
	private static function bareDataset(): array {
		$graph = new Graph();
		$graph->parse('<' . self::DATASET . '> a <http://www.w3.org/ns/dcat#Dataset> .', 'turtle');

		return $graph->toRdfPhp();
	}//end bareDataset()

	/**
	 * The feed config offers an extra shape address and a validate switch that is on by default.
	 *
	 * @return void
	 */
	public function testTheConfigOffersAShapeAndAValidateSwitch(): void {
		$properties = (new DatasetShapeCheck())->configProperties();

		$this->assertSame(['shapeUrl', 'validate'], array_keys($properties));
		$this->assertSame('uri', $properties['shapeUrl']['format']);
		$this->assertSame('boolean', $properties['validate']['type']);
		$this->assertTrue($properties['validate']['default']);
	}//end testTheConfigOffersAShapeAndAValidateSwitch()

	/**
	 * By default a dataset missing DCAT-AP-NL properties has violations, and refusing it records one skip per violation.
	 *
	 * @return void
	 */
	public function testByDefaultADatasetIsCheckedAndARefusalIsRecorded(): void {
		$read = $this->read(config: []);
		$check = (new DatasetShapeCheck())->forRead(read: $read);

		$violations = $check->violationsOf(index: self::bareDataset(), focus: self::DATASET);

		$this->assertNotEmpty($violations);
		$this->assertTrue($check->refuses(externalId: 'd1', violations: $violations));
		$errors = $read->collected->batch(complete: true)->errors;
		$this->assertCount(count($violations), $errors);
		$this->assertSame(['externalId' => 'd1', 'message' => $violations[0]], $errors[0]);
	}//end testByDefaultADatasetIsCheckedAndARefusalIsRecorded()

	/**
	 * Every spelling of off switches the check off: no violations, nothing refused.
	 *
	 * @return void
	 */
	public function testValidateOffChecksNothing(): void {
		foreach ([false, 'false', 0, '0'] as $off) {
			$check = (new DatasetShapeCheck())->forRead(read: $this->read(config: ['validate' => $off]));

			$this->assertSame([], $check->violationsOf(index: self::bareDataset(), focus: self::DATASET), var_export($off, true));
			$this->assertFalse($check->refuses(externalId: 'd1', violations: []));
		}
	}//end testValidateOffChecksNothing()

	/**
	 * A shape that cannot be read is recorded once, and DCAT-AP-NL is still checked.
	 *
	 * @return void
	 */
	public function testAnUnreadableShapeIsRecordedAndDcatApNlStillApplies(): void {
		$read = $this->read(config: ['shapeUrl' => self::SHAPE_URL]);
		$check = (new DatasetShapeCheck())->forRead(read: $read);

		$errors = $read->collected->batch(complete: true)->errors;
		$this->assertCount(1, $errors);
		$this->assertNull($errors[0]['externalId']);
		$this->assertStringStartsWith('The shape at ' . self::SHAPE_URL . ' could not be read, so only DCAT-AP-NL was checked: ', $errors[0]['message']);
		$this->assertNotEmpty($check->violationsOf(index: self::bareDataset(), focus: self::DATASET));
	}//end testAnUnreadableShapeIsRecordedAndDcatApNlStillApplies()

	/**
	 * The feed's own shape applies beside DCAT-AP-NL with its own message.
	 *
	 * @return void
	 */
	public function testTheFeedsShapeAppliesBesideDcatApNl(): void {
		$turtle = '@prefix sh: <http://www.w3.org/ns/shacl#> . @prefix dcat: <http://www.w3.org/ns/dcat#> . @prefix dct: <http://purl.org/dc/terms/> .'
			. ' <https://shapes.example.nl/S> a sh:NodeShape ; sh:targetClass dcat:Dataset ;'
			. ' sh:property [ sh:path dct:spatial ; sh:minCount 1 ; sh:message "Gemeente: geef het gebied op" ] .';
		$read = $this->read(config: ['shapeUrl' => self::SHAPE_URL], pages: [self::SHAPE_URL => [200, ['Content-Type' => 'text/turtle'], $turtle]]);

		$violations = (new DatasetShapeCheck())->forRead(read: $read)->violationsOf(index: self::bareDataset(), focus: self::DATASET);

		$this->assertSame([], $read->collected->batch(complete: true)->errors);
		$this->assertNotEmpty(array_filter($violations, static fn (string $v): bool => str_contains($v, 'Gemeente: geef het gebied op')));
		$this->assertGreaterThan(1, count($violations));
	}//end testTheFeedsShapeAppliesBesideDcatApNl()
}//end class
