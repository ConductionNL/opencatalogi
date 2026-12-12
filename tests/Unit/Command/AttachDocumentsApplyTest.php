<?php

/**
 * Characterization tests for the --apply path of the attach-documents-to-publications command.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Command
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Command;

use OCA\OpenCatalogi\Command\AttachDocumentsToPublicationsCommand;
use OCA\OpenCatalogi\Service\AttachmentMigrationService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\File\FileTransfer;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use OCA\OpenCatalogi\Tests\Support\LegacyObjectArgs;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;

/**
 * Pins what the command writes and reports when it moves files.
 */
class AttachDocumentsApplyTest extends TestCase {
	private const PUB = '11111111-2222-4333-8444-555555555555';

	/** @var array<int, string> Calls the fakes saw, in order. */
	private array $calls = [];

	/**
	 * Build a command over fakes; each failure flag makes one collaborator throw.
	 *
	 * @param array<int, mixed> $documents The document rows.
	 * @param array<int, int> $fileIds The ids of the files each document owns.
	 * @param array<string, bool> $fail Which collaborator throws: find, getFiles, moveFile, deleteObject.
	 *
	 * @return CommandTester The tester.
	 */
	private function commandOver(array $documents, array $fileIds, array $fail = []): CommandTester {
		$calls = &$this->calls;

		$entity = static function (string $uuid): ObjectEntity {
			$object = new ObjectEntity();
			$object->setUuid($uuid);
			return $object;
		};

		$objectService = new class($documents, $fail, $entity, $calls) {
			public function __construct(
				private array $documents,
				private array $fail,
				private $entity,
				private array &$calls,
			) {
			}

			public function searchObjectsBySlug(string $register, string $schema, array $filters = [], bool $rbac = true, bool $multitenancy = true): array {
				if ($schema !== 'document' && ($this->fail['searchPublication'] ?? false) === true) {
					throw new RuntimeException('search broke');
				}

				return ($schema === 'document' ? $this->documents : []);
			}

			public function find(int|string $id, ...$rest): object {
				$rest = LegacyObjectArgs::flatten(args: $rest);
				if (($this->fail['find'] ?? false) === true && $id === AttachDocumentsApplyTest::publication()) {
					throw new RuntimeException('find broke');
				}

				return ($this->entity)((string)$id);
			}

			public function deleteObject(ObjectDeletion $deletion, bool $_rbac = true, bool $_multitenancy = true, bool $_retentionSweep = false, ...$rest): bool {
				$uuid = $deletion->uuid;
				$this->calls[] = 'delete ' . $uuid . ' ' . json_encode(array_filter(['_rbac' => $_rbac, '_multitenancy' => $_multitenancy], static fn (bool $flag): bool => $flag === false) + $rest);
				if (($this->fail['deleteObject'] ?? false) === true) {
					throw new RuntimeException('delete broke');
				}

				return true;
			}
		};

		$fileService = new class($fileIds, $fail, $calls) {
			public function __construct(
				private array $fileIds,
				private array $fail,
				private array &$calls,
			) {
			}

			public function getFiles(object $object): array {
				if (($this->fail['getFiles'] ?? false) === true) {
					throw new RuntimeException('list broke');
				}

				return array_map(
					static fn (int $id): object => new class($id) {
						public function __construct(
							private int $id,
						) {
						}

						public function getId(): int {
							return $this->id;
						}
					},
					$this->fileIds
				);
			}

			public function moveAttachedFile(FileTransfer $transfer): object {
				$fileId = $transfer->fileId;
				$this->calls[] = 'move ' . $fileId . ' from ' . $transfer->source->getUuid() . ' to ' . $transfer->target->getUuid();
				if (($this->fail['moveFile'] ?? false) === true && $fileId === 8) {
					throw new RuntimeException('move broke');
				}

				return new class($fileId + 100) {
					public function __construct(
						private int $id,
					) {
					}

					public function getId(): int {
						return $this->id;
					}
				};
			}
		};

		$fileMapper = new class($calls) {
			public function __construct(
				private array &$calls,
			) {
			}

			public function setDescriptionForFile(int $fileId, string $description): void {
				$this->calls[] = 'description ' . $fileId . ' ' . $description;
			}

			public function setLabelsForFile(int $fileId, array $labels): void {
				$this->calls[] = 'labels ' . $fileId . ' ' . implode(',', $labels);
			}

			public function setPublicationWindowForFile(int $fileId, \OCA\OpenRegister\Files\Db\PublicationWindow $window): void {
				$published = $window->published;
				$depublished = $window->depublished;
				$this->calls[] = 'window ' . $fileId . ' ' . $published?->format('Y-m-d') . ' ' . $depublished?->format('Y-m-d');
			}
		};

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($objectService, $fileService, $fileMapper) {
				if (str_contains($id, 'ObjectService') === true) {
					return $objectService;
				}

				if (str_contains($id, 'FileService') === true) {
					return $fileService;
				}

				return $fileMapper;
			}
		);

		$migration = new AttachmentMigrationService(container: $container, logger: $this->createMock(LoggerInterface::class));

		return new CommandTester(new AttachDocumentsToPublicationsCommand(migration: $migration));
	}//end commandOver()

	/**
	 * The publication uuid every document links to.
	 *
	 * @return string
	 */
	public static function publication(): string {
		return self::PUB;
	}//end publication()

	/**
	 * A document row with metadata to carry onto its files.
	 *
	 * @return array<string, mixed>
	 */
	private function document(): array {
		return [
			'@self' => ['uuid' => 'doc-1'],
			'title' => 'A Document',
			'description' => 'About it',
			'publication' => self::PUB,
			'publicationDate' => '2024-01-01T00:00:00+00:00',
		];

	}//end document()

	public function testApplyMovesEveryFileWritesTheMetadataAndRemovesTheDocument(): void {
		$tester = $this->commandOver(documents: [$this->document()], fileIds: [7, 8]);

		$this->assertSame(Command::SUCCESS, $tester->execute(['--apply' => true]));
		$this->assertSame($this->expectedDisplay(tail: "  MIGRATED 2 file(s); document removed.\nDone. Migrated=1 documents, files moved=2, skipped=0, failed=0\n"), $tester->getDisplay());
		$this->assertSame(
			[
				'move 7 from doc-1 to ' . self::PUB,
				'description 107 About it',
				'labels 107 A Document',
				'window 107 2024-01-01 ',
				'move 8 from doc-1 to ' . self::PUB,
				'description 108 About it',
				'labels 108 A Document',
				'window 108 2024-01-01 ',
				'delete doc-1 {"_rbac":false,"_multitenancy":false}',
			],
			$this->calls
		);
	}

	public function testKeepDocumentsMovesTheFilesAndLeavesTheDocument(): void {
		$tester = $this->commandOver(documents: [$this->document()], fileIds: [7]);

		$this->assertSame(Command::SUCCESS, $tester->execute(['--apply' => true, '--keep-documents' => true]));
		$this->assertStringContainsString("  MOVED 1 file(s); document kept.\nDone. Migrated=1 documents, files moved=1, skipped=0, failed=0\n", $tester->getDisplay());
		$this->assertNotContains('delete doc-1 {"_rbac":false,"_multitenancy":false}', $this->calls);
	}

	public function testAFailedMoveStopsTheDocumentAndCountsAsFailed(): void {
		$tester = $this->commandOver(documents: [$this->document()], fileIds: [7, 8, 9], fail: ['moveFile' => true]);

		$this->assertSame(Command::FAILURE, $tester->execute(['--apply' => true]));
		$this->assertStringContainsString("  FAILED to move file 8: move broke\nDone. Migrated=0 documents, files moved=0, skipped=0, failed=1\n", $tester->getDisplay());
		$this->assertSame(['move 7 from doc-1 to ' . self::PUB, 'description 107 About it', 'labels 107 A Document', 'window 107 2024-01-01 ', 'move 8 from doc-1 to ' . self::PUB], $this->calls);
	}

	public function testAFailedRemovalKeepsTheMovedCountAndNamesTheManualStep(): void {
		$tester = $this->commandOver(documents: [$this->document()], fileIds: [7], fail: ['deleteObject' => true]);

		$this->assertSame(Command::FAILURE, $tester->execute(['--apply' => true]));
		$this->assertStringContainsString(
			"  Files moved but the document could not be removed: delete broke\n"
			. "  doc-1 now has no files and a re-run will skip it as metadata-only. Remove it by hand: occ openregister:objects:delete doc-1\n"
			. "Done. Migrated=0 documents, files moved=1, skipped=0, failed=1\n",
			$tester->getDisplay()
		);
	}

	public function testUnlistableFilesCountAsFailed(): void {
		$tester = $this->commandOver(documents: [$this->document()], fileIds: [7], fail: ['getFiles' => true]);

		$this->assertSame(Command::FAILURE, $tester->execute(['--apply' => true]));
		$this->assertStringContainsString("FAILED doc-1: could not list its files: list broke\nDone. Migrated=0 documents, files moved=0, skipped=0, failed=1\n", $tester->getDisplay());
		$this->assertSame([], $this->calls);
	}

	public function testAPublicationLookupThatThrowsIsReportedAsMissing(): void {
		$tester = $this->commandOver(documents: [$this->document()], fileIds: [7], fail: ['find' => true]);

		$this->assertSame(Command::SUCCESS, $tester->execute(['--apply' => true]));
		$this->assertStringContainsString('SKIP doc-1 (A Document): its publication (' . self::PUB . ') could not be found.', $tester->getDisplay());
	}

	public function testADocumentWithoutMetadataMovesItsFileAndWritesNoMetadata(): void {
		$bare = ['@self' => ['uuid' => 'doc-1'], 'publication' => self::PUB, 'summary' => '  '];
		$tester = $this->commandOver(documents: [$bare], fileIds: [7]);

		$this->assertSame(Command::SUCCESS, $tester->execute(['--apply' => true]));
		$this->assertSame(['move 7 from doc-1 to ' . self::PUB, 'delete doc-1 {"_rbac":false,"_multitenancy":false}'], $this->calls);
		$this->assertStringNotContainsString('window', $tester->getDisplay());
	}

	public function testADepublicationDateAloneWritesAWindowWithAnOpenStart(): void {
		$document = $this->document();
		unset($document['publicationDate']);
		$document['depublicationDate'] = '2025-06-30T00:00:00+00:00';
		$tester = $this->commandOver(documents: [$document], fileIds: [7]);

		$this->assertSame(Command::SUCCESS, $tester->execute(['--apply' => true]));
		$this->assertContains('window 107  2025-06-30', $this->calls);
		$this->assertStringContainsString(', window unset to 2025-06-30', $tester->getDisplay());
	}

	public function testTheSummaryAndDescriptionBothBecomeTheFileDescription(): void {
		$document = $this->document();
		$document['summary'] = 'In short';
		$document['depublicationDate'] = '2025-06-30T00:00:00+00:00';
		$tester = $this->commandOver(documents: [$document], fileIds: [7]);

		$this->assertSame(Command::SUCCESS, $tester->execute(['--apply' => true]));
		$this->assertSame(
			[
				'move 7 from doc-1 to ' . self::PUB,
				"description 107 In short\n\nAbout it",
				'labels 107 A Document',
				'window 107 2024-01-01 2025-06-30',
				'delete doc-1 {"_rbac":false,"_multitenancy":false}',
			],
			$this->calls
		);
	}

	public function testTheDryRunReportsWhatItWouldMove(): void {
		$tester = $this->commandOver(documents: [$this->document()], fileIds: [7]);

		$this->assertSame(Command::SUCCESS, $tester->execute([]));
		$this->assertStringContainsString("  WOULD MOVE\nDone. Migrated=0 documents, files moved=0, skipped=0, failed=0 (dry run, nothing written)\n", $tester->getDisplay());
		$this->assertSame([], $this->calls);
	}

	/**
	 * The display of an --apply run over the one document, ending with the given lines.
	 *
	 * @param string $tail The lines after the per-document header.
	 *
	 * @return string
	 */
	private function expectedDisplay(string $tail): string {
		return 'doc-1 (A Document) -> publication ' . self::PUB . ", 2 file(s), window 2024-01-01T00:00:00+00:00 to open\n" . $tail;
	}//end expectedDisplay()
	/**
	 * Mixed runs over several documents: the per-document lines, the tally and the exit code.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: array<string, bool>}>
	 */
	public static function mixedRuns(): array {
		return [
			'apply' => [['--apply' => true], []],
			'apply, keep documents' => [['--apply' => true, '--keep-documents' => true], []],
			'dry run' => [[], []],
			'apply, a move fails' => [['--apply' => true], ['moveFile' => true]],
			'apply, removal fails' => [['--apply' => true], ['deleteObject' => true]],
			'apply, files cannot be listed' => [['--apply' => true], ['getFiles' => true]],
			'dry run, publication lookup fails' => [[], ['find' => true]],
		];

	}//end mixedRuns()

	/**
	 * A run over a document without uuid, one without publication and two that migrate matches the recording.
	 *
	 * @param array<string, bool> $options The command options.
	 * @param array<string, bool> $fail Which collaborator throws.
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('mixedRuns')]
	public function testAMixedRunMatchesTheRecording(array $options, array $fail): void {
		$second = $this->document();
		$second['@self']['uuid'] = 'doc-2';
		$documents = [['title' => 'No uuid'], $this->document(), ['@self' => ['uuid' => 'doc-3'], 'title' => 'Orphan'], $second];
		$tester = $this->commandOver(documents: $documents, fileIds: [7, 8], fail: $fail);
		$actual = ['exit' => $tester->execute($options), 'display' => explode("\n", $tester->getDisplay()), 'calls' => $this->calls];

		$fixture = __DIR__ . '/fixtures/attach-documents-mixed-run-golden.json';
		$recorded = [];
		if (file_exists($fixture) === true) {
			$recorded = json_decode((string)file_get_contents($fixture), true);
		}

		if (getenv('GOLDEN_RECORD') === '1') {
			$recorded[$this->dataName()] = $actual;
			file_put_contents($fixture, json_encode($recorded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
		}

		$this->assertSame($recorded[$this->dataName()], $actual);

	}//end testAMixedRunMatchesTheRecording()

	public function testAPublicationSearchThatThrowsCountsAsFailed(): void {
		$bySlug = ['@self' => ['uuid' => 'doc-1'], 'title' => 'A Document', 'publication' => 'raadsbesluit-2024'];
		$tester = $this->commandOver(documents: [$bySlug], fileIds: [7], fail: ['searchPublication' => true]);

		$this->assertSame(Command::FAILURE, $tester->execute(['--apply' => true]));
		$this->assertStringContainsString("FAILED doc-1: search broke\nDone. Migrated=0 documents, files moved=0, skipped=0, failed=1\n", $tester->getDisplay());
		$this->assertSame([], $this->calls);
	}
}//end class
