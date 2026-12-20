<?php

/**
 * Unit tests for the FillEmptyValueLists repair step.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Repair;

use OCA\OpenCatalogi\Contract\VocabularyRegisterInterface;
use OCA\OpenCatalogi\Repair\FillEmptyValueLists;
use OCA\OpenCatalogi\Service\Vocabulary\ValueListRefresh;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * @covers \OCA\OpenCatalogi\Repair\FillEmptyValueLists
 *
 * @spec openspec/specs/woo-compliance/spec.md#requirement-each-scheme-is-refreshed-from-its-national-source-daily-req-wvc-002
 */
final class FillEmptyValueListsTest extends TestCase {

	/**
	 * Two sources: the categories and the handling types.
	 *
	 * @var array<int, array{key: string, scheme: string, url: string}>
	 */
	private const SOURCES = [
		['key' => 'informatiecategorieen', 'scheme' => 'https://example.test/categories', 'url' => 'https://example.test/categories.json'],
		['key' => 'soortHandeling', 'scheme' => 'https://example.test/handling', 'url' => 'https://example.test/handling.json'],
	];

	/**
	 * The info and warning lines the step wrote.
	 *
	 * @var array{info: array<int, string>, warning: array<int, string>}
	 */
	private array $lines = ['info' => [], 'warning' => []];

	/**
	 * An output that records its lines.
	 *
	 * @return IOutput The output.
	 */
	private function recordingOutput(): IOutput {
		$output = $this->createMock(IOutput::class);
		$output->method('info')->willReturnCallback(function (string $message): void {
			$this->lines['info'][] = $message;
		});
		$output->method('warning')->willReturnCallback(function (string $message): void {
			$this->lines['warning'][] = $message;
		});

		return $output;
	}//end recordingOutput()

	/**
	 * A register whose schemes hold the given active concepts.
	 *
	 * @param array<string, array<int, string>> $held Active concept uris per scheme.
	 *
	 * @return VocabularyRegisterInterface The register.
	 */
	private function register(array $held): VocabularyRegisterInterface {
		$register = $this->createMock(VocabularyRegisterInterface::class);
		$register->method('activeConceptUris')->willReturnCallback(static fn (string $schemeUri): array => ($held[$schemeUri] ?? []));

		return $register;
	}//end register()

	/**
	 * The refresh, with the two sources.
	 *
	 * @return ValueListRefresh&\PHPUnit\Framework\MockObject\MockObject The refresh.
	 */
	private function refresh(): ValueListRefresh {
		$refresh = $this->createMock(ValueListRefresh::class);
		$refresh->method('sources')->willReturn(self::SOURCES);

		return $refresh;
	}//end refresh()

	/**
	 * A new instance: the register holds no handling types, so the install runs the refresh once.
	 *
	 * @return void
	 */
	public function testAnEmptySchemeIsFilledAtInstall(): void {
		$refresh = $this->refresh();
		$refresh->expects($this->once())->method('refreshAll')->willReturn([
			'informatiecategorieen' => ['lastRefreshAt' => 'now', 'created' => 0, 'updated' => 17, 'deprecated' => 0, 'error' => null],
			'soortHandeling' => ['lastRefreshAt' => 'now', 'created' => 9, 'updated' => 0, 'deprecated' => 0, 'error' => null],
		]);

		$step = new FillEmptyValueLists($refresh, $this->register(['https://example.test/categories' => ['c1']]), $this->createMock(LoggerInterface::class));
		$step->run($this->recordingOutput());

		$this->assertSame(
			expected: [
				'Filling the value lists the vocabulary register does not hold yet: soortHandeling.',
				'The value list informatiecategorieen: 0 created, 17 updated.',
				'The value list soortHandeling: 9 created, 0 updated.',
			],
			actual: $this->lines['info']
		);
		$this->assertSame(expected: [], actual: $this->lines['warning']);
	}

	/**
	 * Every scheme filled: nothing is downloaded, so an upgrade costs no request.
	 *
	 * @return void
	 */
	public function testFilledListsAreNotDownloadedAgain(): void {
		$refresh = $this->refresh();
		$refresh->expects($this->never())->method('refreshAll');

		$register = $this->register(['https://example.test/categories' => ['c1'], 'https://example.test/handling' => ['h1']]);
		(new FillEmptyValueLists($refresh, $register, $this->createMock(LoggerInterface::class)))->run($this->recordingOutput());

		$this->assertSame(expected: ['Every value list is in the vocabulary register.'], actual: $this->lines['info']);
	}

	/**
	 * A failed download is a warning, not a failed install.
	 *
	 * @return void
	 */
	public function testAFailedDownloadIsReportedNotRaised(): void {
		$refresh = $this->refresh();
		$refresh->method('refreshAll')->willReturn([
			'informatiecategorieen' => ['lastRefreshAt' => 'now', 'created' => 0, 'updated' => 0, 'deprecated' => 0, 'error' => 'host unreachable'],
		]);

		(new FillEmptyValueLists($refresh, $this->register([]), $this->createMock(LoggerInterface::class)))->run($this->recordingOutput());

		$this->assertSame(expected: ['The value list informatiecategorieen was not filled: host unreachable'], actual: $this->lines['warning']);
	}

	/**
	 * A register that cannot be read: logged and reported, nothing downloaded.
	 *
	 * @return void
	 */
	public function testAnUnreadableRegisterIsReportedNotRaised(): void {
		$refresh = $this->refresh();
		$refresh->expects($this->never())->method('refreshAll');

		$register = $this->createMock(VocabularyRegisterInterface::class);
		$register->method('activeConceptUris')->willThrowException(new RuntimeException('OpenRegister is not installed'));

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		(new FillEmptyValueLists($refresh, $register, $logger))->run($this->recordingOutput());

		$this->assertSame(
			expected: ['The value lists were not filled, the vocabulary register cannot be read: OpenRegister is not installed'],
			actual: $this->lines['warning']
		);
		// An unread register is not an empty one: the step must not claim every list is present.
		$this->assertSame(expected: [], actual: $this->lines['info']);
	}

	/**
	 * A fresh install runs only `<install>`, an upgrade only `<post-migration>`: the step is in both, after InitializeSettings.
	 *
	 * @return void
	 */
	public function testTheStepRunsAtInstallAndAfterAnUpgrade(): void {
		$info = simplexml_load_string(data: (string)file_get_contents(filename: dirname(__DIR__, 3) . '/appinfo/info.xml'));
		foreach (['install', 'post-migration'] as $phase) {
			$steps = array_map('strval', iterator_to_array($info->{'repair-steps'}->{$phase}->step, false));
			$mine = array_search(FillEmptyValueLists::class, $steps, true);
			$this->assertIsInt($mine, $phase);
			$this->assertGreaterThan(array_search('OCA\\OpenCatalogi\\Repair\\InitializeSettings', $steps, true), $mine, $phase);
		}
	}

	public function testTheStepNamesWhatItFills(): void {
		$step = new FillEmptyValueLists($this->refresh(), $this->register([]), $this->createMock(LoggerInterface::class));

		$this->assertSame('Fill the OpenCatalogi value lists the vocabulary register does not hold yet', $step->getName());
	}
}//end class
