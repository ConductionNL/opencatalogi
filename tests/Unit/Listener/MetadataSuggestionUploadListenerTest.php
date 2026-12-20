<?php

/**
 * An upload to a publication asks Hermiq once per file (woo-metadata-suggestions
 * REQ-WMS-005). Driven by OpenRegister's real FileAddedEvent through the real
 * queue, over a job list double that remembers what it holds.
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
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
 */

declare(strict_types=1);

namespace Unit\Listener;

use OCA\OpenCatalogi\BackgroundJob\MetadataSuggestionQueue;
use OCA\OpenCatalogi\BackgroundJob\SuggestMetadataOnUpload;
use OCA\OpenCatalogi\Contract\HermiqUploadSuggesterInterface;
use OCA\OpenCatalogi\Listener\MetadataSuggestionUploadListener;
use OCA\OpenCatalogi\Listener\PublisherStampListener;
use OCA\OpenRegister\Event\FileAddedEvent;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for MetadataSuggestionUploadListener.
 */
#[CoversClass(MetadataSuggestionUploadListener::class)]
#[UsesClass(MetadataSuggestionQueue::class)]
#[UsesClass(SuggestMetadataOnUpload::class)]
#[UsesClass(PublisherStampListener::class)]
final class MetadataSuggestionUploadListenerTest extends TestCase {

	/**
	 * The jobs the job list holds, as [class, argument].
	 *
	 * @var array<int, array{0: string, 1: mixed}>
	 */
	private array $jobs = [];

	/**
	 * Skip without OpenRegister's event class.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (class_exists(class: FileAddedEvent::class) === false) {
			$this->markTestSkipped(message: 'OpenRegister\'s FileAddedEvent is not on the autoload path.');
		}
	}//end setUp()

	/**
	 * The listener over the real queue, with publications in register 5 (suggestions schema 30, catalogues 31).
	 *
	 * @param bool        $hermiq Whether Hermiq can be asked.
	 * @param string|null $user   The signed-in editor, null for none.
	 *
	 * @return MetadataSuggestionUploadListener
	 */
	private function listener(bool $hermiq=true, ?string $user='editor'): MetadataSuggestionUploadListener {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default=''): string => [
				'publication_register' => '5',
				'metadata_suggestion_schema' => '30',
				'catalog_schema' => '31',
			][$key] ?? $default
		);

		$session = $this->createMock(IUserSession::class);
		$account = null;
		if ($user !== null) {
			$account = $this->createMock(IUser::class);
			$account->method('getUID')->willReturn($user);
		}

		$session->method('getUser')->willReturn($account);

		$client = $this->createMock(HermiqUploadSuggesterInterface::class);
		$client->method('isAvailable')->willReturn($hermiq);

		$jobList = $this->createMock(IJobList::class);
		$jobList->method('has')->willReturnCallback(
			fn (string $job, mixed $argument): bool => in_array([$job, $argument], $this->jobs, true)
		);
		$jobList->method('add')->willReturnCallback(
			function (string $job, mixed $argument=null): void {
				$this->jobs[] = [$job, $argument];
			}
		);

		return new MetadataSuggestionUploadListener(
			$config,
			$session,
			$client,
			new MetadataSuggestionQueue($jobList),
			$this->createMock(LoggerInterface::class)
		);
	}//end listener()

	/**
	 * OpenRegister's event for a file added to an object.
	 *
	 * @param string     $uuid     The object.
	 * @param int        $fileId   The file.
	 * @param int|string $schema   The schema id.
	 * @param int|string $register The register id.
	 *
	 * @return FileAddedEvent
	 */
	private static function added(string $uuid='pub-1', int $fileId=42, int|string $schema=7, int|string $register=5): FileAddedEvent {
		return new FileAddedEvent(objectUuid: $uuid, fileId: $fileId, data: ['fileName' => 'besluit.pdf', 'register' => $register, 'schema' => $schema]);
	}//end added()

	/**
	 * REQ-WMS-005: an upload queues the Hermiq path for its publication without
	 * the editor asking, and the same file reported again queues nothing more;
	 * another file on the same publication gets its own job.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 *
	 * @return void
	 */
	public function testAnUploadQueuesHermiqOncePerFile(): void {
		$listener = $this->listener();

		$listener->handle(self::added());
		$listener->handle(self::added());
		$listener->handle(self::added(fileId: 43));

		$this->assertSame(
			expected: [
				[SuggestMetadataOnUpload::class, ['register' => '5', 'schema' => '7', 'id' => 'pub-1', 'fileId' => 42, 'userId' => 'editor', 'attempt' => 0]],
				[SuggestMetadataOnUpload::class, ['register' => '5', 'schema' => '7', 'id' => 'pub-1', 'fileId' => 43, 'userId' => 'editor', 'attempt' => 0]],
			],
			actual: $this->jobs
		);
		$this->assertSame(expected: FileAddedEvent::class, actual: MetadataSuggestionUploadListener::FILE_ADDED_EVENT);
	}//end testAnUploadQueuesHermiqOncePerFile()

	/**
	 * Without Hermiq, or without a signed-in editor, an upload queues nothing.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 *
	 * @return void
	 */
	public function testWithoutHermiqOrAnEditorNothingIsQueued(): void {
		$this->listener(hermiq: false)->handle(self::added());
		$this->listener(user: null)->handle(self::added());

		$this->assertSame(expected: [], actual: $this->jobs);
	}//end testWithoutHermiqOrAnEditorNothingIsQueued()

	/**
	 * A file on a suggestion, a catalogue, another register, or an event without object or file, is left alone.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 *
	 * @return void
	 */
	public function testAFileOutsideAPublicationIsLeftAlone(): void {
		$listener = $this->listener();
		$listener->handle(self::added(schema: 30));
		$listener->handle(self::added(schema: 31));
		$listener->handle(self::added(register: 6));
		$listener->handle(self::added(schema: ''));
		$listener->handle(self::added(uuid: ''));
		$listener->handle(self::added(fileId: 0));
		$listener->handle(new Event());

		$this->assertSame(expected: [], actual: $this->jobs);
	}//end testAFileOutsideAPublicationIsLeftAlone()

	/**
	 * A queue that fails is logged; the upload goes on.
	 *
	 * @return void
	 */
	public function testAQueueThatFailsIsLoggedAndSwallowed(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default=''): string => ['publication_register' => '5'][$key] ?? $default
		);
		$account = $this->createMock(IUser::class);
		$account->method('getUID')->willReturn('editor');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($account);
		$client = $this->createMock(HermiqUploadSuggesterInterface::class);
		$client->method('isAvailable')->willReturn(true);
		$queue = $this->createMock(\OCA\OpenCatalogi\Contract\MetadataSuggestionQueueInterface::class);
		$queue->expects($this->once())->method('queueHermiqForFile')
			->with('5', '7', 'pub-1', 42, 'editor')
			->willThrowException(new \RuntimeException('job table locked'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'[MetadataSuggestionUploadListener] could not queue Hermiq suggestions: job table locked',
			$this->callback(static fn (array $context): bool => $context['exception'] instanceof \RuntimeException)
		);

		(new MetadataSuggestionUploadListener($config, $session, $client, $queue, $logger))->handle(self::added());
	}//end testAQueueThatFailsIsLoggedAndSwallowed()

	/**
	 * An event that only looks like OpenRegister's file-added event, carrying the same
	 * methods and a publication upload, queues nothing.
	 *
	 * @return void
	 */
	public function testAnEventThatOnlyLooksLikeAFileAddedEventQueuesNothing(): void {
		$this->listener()->handle(new class extends Event {
			/**
			 * @return array<string, string> A publication in register 5.
			 */
			public function getData(): array {
				return ['register' => '5', 'schema' => '7'];
			}

			/**
			 * @return string The object.
			 */
			public function getObjectUuid(): string {
				return 'pub-1';
			}

			/**
			 * @return int The file.
			 */
			public function getFileId(): int {
				return 42;
			}
		});

		$this->assertSame(expected: [], actual: $this->jobs);
	}//end testAnEventThatOnlyLooksLikeAFileAddedEventQueuesNothing()
}//end class
