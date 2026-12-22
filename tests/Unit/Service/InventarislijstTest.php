<?php

/**
 * Unit tests for Inventarislijst::buildInventarislijst(): one row per assessment.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\Inventarislijst;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for Inventarislijst.
 */
#[CoversClass(Inventarislijst::class)]
final class InventarislijstTest extends TestCase {

	public function testGroundsThatAreNoListAreLeftEmpty(): void {
		$asked = [];
		$list = new Inventarislijst(
			batch: static function (string $id) use (&$asked): array {
				$asked[] = $id;
				return ['id' => $id];
			},
			assessments: static fn (array $batch): array => [
				['fileName' => 'a.pdf', 'assessment' => 'custom', 'weigeringsgronden' => 'not-a-list', 'assessedAt' => '2026-11-02T10:00:00Z'],
				['documentReference' => 'ref-2', 'weigeringsgronden' => ['5.1.1c', '5.1.2e']],
			]
		);

		$rows = $list->buildInventarislijst(batchId: 'batch-1');

		$this->assertSame(['batch-1'], $asked);
		$this->assertSame(
			['volgnummer' => '1', 'document' => 'a.pdf', 'datum' => '2026-11-02', 'beoordeling' => 'custom', 'weigeringsgronden' => ''],
			$rows[0]
		);
		$this->assertSame('2', $rows[1]['volgnummer']);
		$this->assertSame('ref-2', $rows[1]['document']);
		$this->assertSame('Te beoordelen', $rows[1]['beoordeling']);
		$this->assertSame('5.1.1c; 5.1.2e', $rows[1]['weigeringsgronden']);
	}

	public function testThePdfHeaderNamesTheBestuursorgaanAndTheWooRequest(): void {
		$list = new Inventarislijst(
			batch: static fn (string $id): array => ['id' => $id, 'caseReference' => 'WOO-2026-0042'],
			assessments: static fn (array $batch): array => [],
			bestuursorgaan: static fn (): string => 'Gemeente Zuiddrecht'
		);

		$html = $list->renderInventarislijstHtml(batchId: 'batch-1', rows: [['volgnummer' => '1']]);

		$this->assertStringContainsString('Bestuursorgaan: Gemeente Zuiddrecht', $html);
		$this->assertStringContainsString('WOO-verzoek: WOO-2026-0042', $html);
		$this->assertStringContainsString('<title>Inventarislijst WOO-2026-0042</title>', $html);
		$this->assertStringContainsString(', 1 documenten</p></footer>', $html);
		$this->assertStringNotContainsString('—', $html);
	}

	public function testAHeaderFactThatCannotBeReadIsLeftOut(): void {
		$list = new Inventarislijst(
			batch: static function (string $id): array {
				throw new \RuntimeException('gone');
			},
			assessments: static fn (array $batch): array => [],
			bestuursorgaan: static function (): string {
				throw new \RuntimeException('no theming');
			}
		);

		$html = $list->renderInventarislijstHtml(batchId: 'batch-1', rows: []);

		$this->assertStringNotContainsString('Bestuursorgaan:', $html);
		$this->assertStringNotContainsString('WOO-verzoek:', $html);
		$this->assertStringContainsString('<title>Inventarislijst batch-1</title>', $html);
	}

	public function testStoringHandsTheGeneratedRowsToTheStore(): void {
		$handed = [];
		$list = new Inventarislijst(
			batch: static fn (string $id): array => ['id' => $id],
			assessments: static fn (array $batch): array => [['fileName' => 'a.pdf', 'assessment' => 'openbaar']],
			store: static function (string $batchId, array $payload) use (&$handed): array {
				$handed = [$batchId, $payload];
				return ['version' => 2] + $payload;
			}
		);

		$stored = $list->storeInventarislijst(batchId: 'batch-1');

		$this->assertSame('batch-1', $handed[0]);
		$this->assertSame(1, $handed[1]['documentCount']);
		$this->assertSame('a.pdf', $handed[1]['rows'][0]['document']);
		$this->assertSame(2, $stored['version']);
	}

	public function testStoringWithoutAStoreIsRefused(): void {
		$list = new Inventarislijst(
			batch: static fn (string $id): array => ['id' => $id],
			assessments: static fn (array $batch): array => []
		);

		$this->expectException(\RuntimeException::class);
		$list->storeInventarislijst(batchId: 'batch-1');
	}

	/**
	 * The PDF carries the standard layout: organ and request in the header, the five columns, and a dated, counted footer; it declares PDF/A.
	 *
	 * @return void
	 */
	public function testThePdfFollowsTheStandardFormat(): void {
		$list = new Inventarislijst(
			batch: static fn (string $id): array => ['id' => $id, 'caseReference' => 'WOO-2026-0077'],
			assessments: static fn (array $batch): array => [],
			bestuursorgaan: static fn (): string => 'Gemeente Zuiddrecht'
		);
		$rows = [
			['volgnummer' => '1', 'document' => 'raadsbesluit.pdf', 'datum' => '2026-11-02', 'beoordeling' => 'Openbaar', 'weigeringsgronden' => ''],
			['volgnummer' => '2', 'document' => 'memo.pdf', 'datum' => '2026-11-03', 'beoordeling' => 'Niet openbaar', 'weigeringsgronden' => '5.1.2e; 5.2.1'],
		];

		$html = $list->renderInventarislijstHtml(batchId: 'batch-7', rows: $rows);
		$today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');

		$this->assertMatchesRegularExpression('#<h1>.*</h1><p class="bestuursorgaan">Bestuursorgaan: Gemeente Zuiddrecht</p><p class="woo-request">WOO-verzoek: WOO-2026-0077</p>#', $html);
		$this->assertStringContainsString('<thead><tr><th>Nr.</th><th>Document</th><th>Datum</th><th>Beoordeling</th><th>Weigeringsgrond(en)</th></tr></thead>', $html);
		$this->assertStringContainsString('<tr><td>2</td><td>memo.pdf</td><td>2026-11-03</td><td>Niet openbaar</td><td>5.1.2e; 5.2.1</td></tr>', $html);
		$this->assertStringContainsString('<footer><p>Gegenereerd op ' . $today . ', 2 documenten</p></footer>', $html);

		$pdf = $list->renderInventarislijstPdf(batchId: 'batch-7', rows: $rows);
		$this->assertStringStartsWith('%PDF-', $pdf);
		$this->assertStringContainsString('pdfaid:part', $pdf);
	}
}//end class
