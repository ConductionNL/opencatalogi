<?php

/**
 * Unit tests for the withdrawal labels PublicationFiles keeps on a file.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-carries-its-withdrawal-on-the-file-req-att-103
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\PublicationFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * A file's withdrawal labels are written next to its own labels, and nothing is written when nothing changes.
 */
#[CoversClass(PublicationFiles::class)]
final class PublicationFilesLabelsTest extends TestCase {

	/**
	 * The label lists written through the file service, one entry per write.
	 *
	 * @var array<int, array<int, string>|null>
	 */
	private array $written = [];

	/**
	 * Skip without OpenRegister's metadata change class.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (class_exists('OCA\OpenRegister\Service\File\FileMetadataChange') === false) {
			$this->markTestSkipped(message: 'OpenRegister\'s FileMetadataChange is not on the autoload path.');
		}
	}//end setUp()

	/**
	 * The files over a container whose file service records label writes and whose file 7 carries these labels.
	 *
	 * @param array<int, string> $labels    The labels file 7 has.
	 * @param bool               $canChange Whether the file service can change metadata at all.
	 *
	 * @return PublicationFiles
	 */
	private function files(array $labels, bool $canChange=true): PublicationFiles {
		$service = $canChange === false ? new class () {
		} : new class ($this) {
			/**
			 * @param PublicationFilesLabelsTest $test The test that records the writes.
			 */
			public function __construct(private readonly PublicationFilesLabelsTest $test) {
			}

			/**
			 * @param object $change The metadata change.
			 *
			 * @return void
			 */
			public function changeFileMetadata(object $change): void {
				$this->test->record(labels: $change->labels);
			}
		};
		$mapper = new class ($labels) {
			/**
			 * @param array<int, string> $labels The labels of file 7.
			 */
			public function __construct(private readonly array $labels) {
			}

			/**
			 * @param array<int, int> $ids The file ids.
			 *
			 * @return array<int, object> The metadata rows by file id.
			 */
			public function findByFileIds(array $ids): array {
				$labels = $this->labels;
				return [7 => new class ($labels) {
					/**
					 * @param array<int, string> $labels The labels.
					 */
					public function __construct(private readonly array $labels) {
					}

					/**
					 * @return array<int, string>
					 */
					public function getLabels(): array {
						return $this->labels;
					}
				}];
			}
		};

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): object => $id === 'OCA\OpenRegister\Service\FileService' ? $service : $mapper
		);

		return new PublicationFiles(container: $container);
	}//end files()

	/**
	 * Record one label write.
	 *
	 * @param array<int, string>|null $labels The labels written.
	 *
	 * @return void
	 */
	public function record(?array $labels): void {
		$this->written[] = $labels;
	}//end record()

	/**
	 * A put-back drops the withdrawal labels and keeps the file's other labels.
	 *
	 * @return void
	 */
	public function testClearingKeepsTheOtherLabels(): void {
		$result = $this->files(['withdrawn-reason:wrong', 'withdrawn-by:ed', 'Besluit'])->clearFileWithdrawal(fileId: 7);

		$this->assertNull($result);
		$this->assertSame([['Besluit']], $this->written);
	}//end testClearingKeepsTheOtherLabels()

	/**
	 * A put-back of a file that carries no withdrawal writes nothing.
	 *
	 * @return void
	 */
	public function testClearingAFileWithoutAWithdrawalWritesNothing(): void {
		$result = $this->files(['Besluit'])->clearFileWithdrawal(fileId: 7);

		$this->assertNull($result);
		$this->assertSame([], $this->written);
	}//end testClearingAFileWithoutAWithdrawalWritesNothing()

	/**
	 * An OpenRegister whose file service cannot change metadata is left as it was.
	 *
	 * @return void
	 */
	public function testAFileServiceWithoutMetadataChangesWritesNothing(): void {
		$result = $this->files(['withdrawn-reason:wrong', 'Besluit'], canChange: false)->clearFileWithdrawal(fileId: 7);

		$this->assertNull($result);
		$this->assertSame([], $this->written);
	}//end testAFileServiceWithoutMetadataChangesWritesNothing()

	/**
	 * A withdrawal replaces the earlier pair and keeps the file's other labels.
	 *
	 * @return void
	 */
	public function testARecordedWithdrawalReplacesTheEarlierPair(): void {
		$result = $this->files(['withdrawn-reason:old', 'withdrawn-by:x', 'Besluit'])->recordFileWithdrawal(fileId: 7, reason: 'wrong', editor: 'ed');

		$this->assertNull($result);
		$this->assertSame([['Besluit', 'withdrawn-reason:wrong', 'withdrawn-by:ed']], $this->written);
	}//end testARecordedWithdrawalReplacesTheEarlierPair()
}//end class
