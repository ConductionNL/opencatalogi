<?php

/**
 * Unit tests for attaching documents to a publication as its published files.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\PublicationFileAttacher;
use OCA\OpenCatalogi\Service\Publication\PublisherFileStamp;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Tests for {@see PublicationFileAttacher}.
 *
 * @covers \OCA\OpenCatalogi\Service\Publication\PublicationFileAttacher
 * @uses \OCA\OpenCatalogi\Service\Publication\FrozenRecord
 * @uses \OCA\OpenCatalogi\Service\Publication\EmbeddedTitle
 * @uses \OCA\OpenCatalogi\Service\Publication\PublisherFileStamp
 */
class PublicationFileAttacherTest extends TestCase {

	/**
	 * The file names OpenRegister was asked to add, in order.
	 *
	 * @var array<int, string>
	 */
	private array $added = [];

	/**
	 * What each copy was attached to: `entity`, or the id passed.
	 *
	 * @var list<mixed>
	 */
	private array $targets = [];

	/**
	 * An attacher over a file service that fails on the named file.
	 *
	 * @param string $failOn    The file name whose add throws; empty for none.
	 * @param bool   $installed Whether OpenRegister is installed.
	 *
	 * @return PublicationFileAttacher
	 */
	private function attacher(string $failOn = '', bool $installed = true): PublicationFileAttacher {
		$files = new class($failOn, $this->added, $this->targets) {
			/**
			 * @param string             $failOn The failing name.
			 * @param array<int, string> $added   Collects the names added.
			 * @param list<mixed>        $targets Collects what each copy was attached to.
			 */
			public function __construct(private string $failOn, private array &$added, private array &$targets) {
			}

			/**
			 * @param mixed  $objectEntity The publication.
			 * @param string $fileName     The name.
			 * @param mixed  $content      The stream.
			 * @param bool   $share        Whether to share.
			 * @param string $_register    The register.
			 * @param string $_schema      The schema.
			 * @return object
			 */
			public function addFile(mixed $objectEntity, string $fileName, mixed $content, bool $share, string $_register, string $_schema): object {
				if ($fileName === $this->failOn) {
					throw new RuntimeException(message: 'storage full');
				}

				$this->added[] = $fileName;
				$target = $objectEntity;
				if (is_object(value: $objectEntity) === true) {
					$target = 'entity';
				}

				$this->targets[] = $target;
				return new class(count(value: $this->added)) {
					/** @param int $id The id. */
					public function __construct(private int $id) {
					}

					/** @return int */
					public function getId(): int {
						return $this->id;
					}
				};
			}

			/**
			 * @param mixed $object The publication.
			 * @param mixed $file   The file id.
			 * @return void
			 */
			public function publishFile(mixed $object, mixed $file): void {
			}
		};
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			callback: static function (string $id) use ($files): mixed {
				if ($id === 'OCA\OpenRegister\Service\FileService') {
					return $files;
				}

				throw new RuntimeException(message: 'not registered: ' . $id);
			}
		);
		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(
			callback: static fn (string $text, array $parameters = []): string => vsprintf(format: $text, values: $parameters)
		);
		$apps = $this->createMock(originalClassName: IAppManager::class);
		$apps->method('isInstalled')->willReturn(value: $installed);

		return new PublicationFileAttacher(container: $container, l10n: $l10n, appManager: $apps);
	}//end attacher()

	/**
	 * A document file with a name.
	 *
	 * @param string $name The name.
	 *
	 * @return File
	 */
	private function file(string $name): File {
		$file = $this->createMock(originalClassName: File::class);
		$file->method('getName')->willReturn(value: $name);
		$file->method('fopen')->willReturn(value: fopen(filename: 'php://memory', mode: 'r'));

		return $file;
	}//end file()

	/**
	 * Files an earlier attempt attached are skipped; the rest are attached in order and added to the progress.
	 *
	 * @return void
	 */
	public function testAttachAllContinuesWhereAnEarlierAttemptStopped(): void {
		$progress = $this->attacher()->attachAll(
			publication: ['id' => 'pub-1', 'entity' => ['title' => 'Besluit']],
			documents: [
				['file' => $this->file(name: 'a.pdf')],
				['file' => $this->file(name: 'b.pdf'), 'redaction' => 'not redacted values'],
				['file' => $this->file(name: 'c.pdf')],
			],
			progress: ['attached' => ['a.pdf'], 'embeddedTitles' => []],
			onFailure: static function (): void {
				throw new \LogicException(message: 'no failure expected');
			}
		);

		$this->assertSame(expected: ['b.pdf', 'c.pdf'], actual: $this->added);
		$this->assertSame(expected: ['a.pdf', 'b.pdf', 'c.pdf'], actual: $progress['attached']);
		$this->assertSame(expected: [], actual: $progress['embeddedTitles'], message: 'no title writer, no titles');
	}//end testAttachAllContinuesWhereAnEarlierAttemptStopped()

	/**
	 * A failing attachment hands the progress so far to the caller and names the file it stopped at.
	 *
	 * @return void
	 */
	public function testAFailingAttachmentKeepsTheProgressAndNamesTheFile(): void {
		$kept = null;
		try {
			$this->attacher(failOn: 'b.pdf')->attachAll(
				publication: ['id' => 'pub-1', 'entity' => ['title' => 'Besluit']],
				documents: [['file' => $this->file(name: 'a.pdf')], ['file' => $this->file(name: 'b.pdf')]],
				progress: ['attached' => [], 'embeddedTitles' => []],
				onFailure: static function (array $progress) use (&$kept): void {
					$kept = $progress;
				}
			);
			$this->fail(message: 'the run should stop');
		} catch (RuntimeException $e) {
			$this->assertSame(expected: 'Publishing stopped at b.pdf. Publish again to continue.', actual: $e->getMessage());
			$this->assertSame(expected: 'storage full', actual: $e->getPrevious()?->getMessage());
		}

		$this->assertSame(expected: ['attached' => ['a.pdf'], 'embeddedTitles' => []], actual: $kept);
	}//end testAFailingAttachmentKeepsTheProgressAndNamesTheFile()

	/**
	 * Without OpenRegister, or on a frozen publication, nothing is attached.
	 *
	 * @return void
	 */
	public function testAnAttachmentIsRefusedWithoutOpenRegisterOrOnAFrozenPublication(): void {
		try {
			$this->attacher(installed: false)->attach(publication: ['id' => 'pub-1', 'entity' => []], file: $this->file(name: 'a.pdf'));
			$this->fail(message: 'refused without OpenRegister');
		} catch (RuntimeException $e) {
			$this->assertSame(expected: 'OpenRegister is not installed', actual: $e->getMessage());
		}

		$frozen = ['id' => 'pub-1', 'entity' => ['@self' => ['frozen' => ['by' => 'admin', 'at' => '2026-11-01']]]];
		try {
			$this->attacher()->attach(publication: $frozen, file: $this->file(name: 'a.pdf'));
			$this->fail(message: 'refused on a frozen publication');
		} catch (RuntimeException $e) {
			$this->assertStringStartsWith(prefix: 'Cannot write to this object: it was frozen by admin', string: $e->getMessage());
		}

		$this->assertSame(expected: [], actual: $this->added);
	}//end testAnAttachmentIsRefusedWithoutOpenRegisterOrOnAFrozenPublication()

	/**
	 * A copy goes to the publication's entity, or to its id when there is no entity object, and the
	 * document's stream is closed afterwards; without a title writer nothing is written into it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	public function testACopyGoesToTheEntityOrTheIdAndTheStreamIsClosed(): void {
		$stream = fopen(filename: 'php://memory', mode: 'r');
		$file = $this->createMock(originalClassName: File::class);
		$file->method('getName')->willReturn(value: 'a.pdf');
		$file->method('fopen')->willReturn(value: $stream);

		$attacher = $this->attacher();
		$embedded = $attacher->attach(publication: ['id' => 'pub-1', 'entity' => []], file: $file);
		$attacher->attach(publication: ['id' => 'pub-2', 'entity' => new \stdClass()], file: $this->file(name: 'b.pdf'));

		$this->assertSame(expected: ['pub-1', 'entity'], actual: $this->targets);
		$this->assertFalse(condition: is_resource(value: $stream), message: 'the document stream is closed');
		$this->assertNull(actual: $embedded, message: 'no title writer, nothing written');
	}//end testACopyGoesToTheEntityOrTheIdAndTheStreamIsClosed()

	/**
	 * With a publisher stamp, a reading queue and a title writer resolvable, the copy gets the labels,
	 * the RSIN is recorded on the publication, the copy is queued for reading and the written title is
	 * kept in the progress under the file's name.
	 *
	 * @return void
	 */
	public function testAStampedTitledCopyIsRecordedQueuedAndKeptInTheProgress(): void {
		$copy = $this->createMock(originalClassName: File::class);
		$copy->method('getId')->willReturn(value: 42);
		$files = new class($copy) {
			/** @var list<array{0: mixed, 1: mixed}> */
			public array $published = [];

			/** @param File $copy The copy addFile answers. */
			public function __construct(private File $copy) {
			}

			/**
			 * @param mixed  $objectEntity The publication.
			 * @param string $fileName     The name.
			 * @param mixed  $content      The stream.
			 * @param bool   $share        Whether to share.
			 * @param string $_register    The register.
			 * @param string $_schema      The schema.
			 * @return File
			 */
			public function addFile(mixed $objectEntity, string $fileName, mixed $content, bool $share, string $_register, string $_schema): File {
				return $this->copy;
			}

			/**
			 * @param mixed $object The publication.
			 * @param mixed $file   The file id.
			 * @return void
			 */
			public function publishFile(mixed $object, mixed $file): void {
				$this->published[] = [$object, $file];
			}
		};
		$objects = new \stdClass();
		$labels = ['rsin:123456782'];

		$stamp = $this->createMock(originalClassName: \OCA\OpenCatalogi\Service\Publication\PublisherFileStamp::class);
		$stamp->expects($this->once())->method('stamp')->with($files, 'pub-1', 42)->willReturn(value: $labels);
		$stamp->expects($this->once())->method('record')
			->with($objects, 'pub-1', $labels, $this->anything())
			->willReturn(value: '123456782');

		$queue = $this->createMock(originalClassName: \OCA\OpenCatalogi\Contract\AttachmentReadingQueueInterface::class);
		$queue->expects($this->once())->method('queue')->with(42, 'pub-1')->willReturn(value: true);

		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			callback: static fn (string $id): mixed => match ($id) {
				'OCA\OpenRegister\Service\FileService' => $files,
				'OCA\OpenRegister\Service\ObjectService' => $objects,
				\OCA\OpenCatalogi\Service\Publication\PublisherFileStamp::class => $stamp,
				\OCA\OpenCatalogi\Contract\AttachmentReadingQueueInterface::class => $queue,
			}
		);

		$titles = $this->createMock(originalClassName: \OCA\OpenCatalogi\Service\Publication\EmbeddedTitleWriter::class);
		$titles->expects($this->once())->method('write')
			->with(
				$copy,
				$this->callback(static fn (\OCA\OpenCatalogi\Service\Publication\EmbeddedTitle $facts): bool => $facts->title === 'Besluit' && $facts->rsin === '123456782'),
				null
			)
			->willReturn(value: ['title' => 'Besluit']);

		$apps = $this->createMock(originalClassName: IAppManager::class);
		$apps->method('isInstalled')->willReturn(value: true);
		$attacher = new PublicationFileAttacher(
			container: $container,
			l10n: $this->createMock(originalClassName: IL10N::class),
			appManager: $apps,
			titles: $titles
		);

		$progress = $attacher->attachAll(
			publication: ['id' => 'pub-1', 'entity' => [], 'title' => 'Besluit'],
			documents: [['file' => $this->file(name: 'a.pdf')]],
			progress: ['attached' => [], 'embeddedTitles' => []],
			onFailure: static function (): void {
				throw new \LogicException(message: 'no failure expected');
			}
		);

		$this->assertSame(expected: ['a.pdf'], actual: $progress['attached']);
		$this->assertSame(expected: ['a.pdf' => ['title' => 'Besluit']], actual: $progress['embeddedTitles']);
		$this->assertSame(expected: [['pub-1', 42]], actual: $files->published);
	}//end testAStampedTitledCopyIsRecordedQueuedAndKeptInTheProgress()

	/**
	 * A container entry that is neither a publisher stamp nor a reading queue is ignored: the copy is published unstamped.
	 *
	 * @return void
	 */
	public function testForeignStampAndQueueEntriesAreIgnored(): void {
		$copy = $this->createMock(originalClassName: File::class);
		$copy->method('getId')->willReturn(value: 7);
		$files = new class($copy) {
			/** @var list<mixed> */
			public array $published = [];

			/** @param File $copy The copy. */
			public function __construct(private File $copy) {
			}

			/**
			 * @param mixed  $objectEntity The publication.
			 * @param string $fileName     The name.
			 * @param mixed  $content      The stream.
			 * @param bool   $share        Whether to share.
			 * @param string $_register    The register.
			 * @param string $_schema      The schema.
			 * @return File
			 */
			public function addFile(mixed $objectEntity, string $fileName, mixed $content, bool $share, string $_register, string $_schema): File {
				return $this->copy;
			}

			/**
			 * @param mixed $object The publication.
			 * @param mixed $file   The file id.
			 * @return void
			 */
			public function publishFile(mixed $object, mixed $file): void {
				$this->published[] = $file;
			}
		};
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			callback: static fn (string $id): mixed => match ($id) {
				'OCA\OpenRegister\Service\FileService' => $files,
				default => new \stdClass(),
			}
		);
		$apps = $this->createMock(originalClassName: IAppManager::class);
		$apps->method('isInstalled')->willReturn(value: true);

		$embedded = (new PublicationFileAttacher(container: $container, l10n: $this->createMock(originalClassName: IL10N::class), appManager: $apps))
			->attach(publication: ['id' => 'pub-1', 'entity' => []], file: $this->file(name: 'a.pdf'));

		$this->assertNull(actual: $embedded);
		$this->assertSame(expected: [7], actual: $files->published);
	}//end testForeignStampAndQueueEntriesAreIgnored()

	/**
	 * The labels the stamp put on the copy are recorded on the publication.
	 *
	 * @return void
	 */
	public function testTheStampedLabelsAreRecordedOnThePublication(): void {
		$stamp = $this->stampAnswering(labels: ['rsin' => '001234567', 'publisher' => 'Gemeente Voorbeeld']);
		$stamp->expects(self::once())->method('record')
			->with(
				self::anything(),
				self::identicalTo('pub-1'),
				self::identicalTo(['rsin' => '001234567', 'publisher' => 'Gemeente Voorbeeld']),
				self::anything()
			)
			->willReturn(null);

		$this->attacherWithStamp(stamp: $stamp)->attach(publication: ['id' => 'pub-1', 'entity' => null, 'title' => 'Besluit'], file: $this->sourceFile());
	}//end testTheStampedLabelsAreRecordedOnThePublication()

	/**
	 * A stamp that labelled nothing records nothing.
	 *
	 * @return void
	 */
	public function testAStampWithoutLabelsRecordsNothing(): void {
		$stamp = $this->stampAnswering(labels: null);
		$stamp->expects(self::never())->method('record');

		$this->attacherWithStamp(stamp: $stamp)->attach(publication: ['id' => 'pub-1', 'entity' => null, 'title' => 'Besluit'], file: $this->sourceFile());
	}//end testAStampWithoutLabelsRecordsNothing()

	/**
	 * A stamp double answering the labels.
	 *
	 * @param array<string, string>|null $labels The labels stamp() answers.
	 *
	 * @return PublisherFileStamp&MockObject
	 */
	private function stampAnswering(?array $labels): PublisherFileStamp {
		$stamp = $this->createMock(PublisherFileStamp::class);
		$stamp->method('stamp')->willReturn($labels);

		return $stamp;
	}//end stampAnswering()

	/**
	 * The attacher over a container with a file service, an object service and the stamp.
	 *
	 * @param PublisherFileStamp $stamp The stamp.
	 *
	 * @return PublicationFileAttacher
	 */
	private function attacherWithStamp(PublisherFileStamp $stamp): PublicationFileAttacher {
		$created = $this->createMock(File::class);
		$created->method('getId')->willReturn(42);
		$files = new class($created) {
			/**
			 * @param File $created The copy addFile answers.
			 */
			public function __construct(private readonly File $created) {
			}

			/**
			 * @return File
			 */
			public function addFile(mixed ...$args): File {
				return $this->created;
			}

			/**
			 * @return void
			 */
			public function publishFile(mixed ...$args): void {
			}
		};
		$services = [
			'OCA\OpenRegister\Service\FileService' => $files,
			'OCA\OpenRegister\Service\ObjectService' => new \stdClass(),
			PublisherFileStamp::class => $stamp,
		];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($services): object {
				if (isset($services[$id]) === false) {
					throw new RuntimeException('no ' . $id);
				}

				return $services[$id];
			}
		);

		return new PublicationFileAttacher(container: $container, l10n: $this->createMock(IL10N::class));
	}//end attacherWithStamp()

	/**
	 * The source file.
	 *
	 * @return File&MockObject
	 */
	private function sourceFile(): File {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('besluit.pdf');
		$file->method('fopen')->willReturn(fopen('php://memory', 'r'));

		return $file;
	}//end sourceFile()
}//end class
