<?php

/**
 * Tests for the attachment reading job.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
 */

declare(strict_types=1);

namespace Unit\BackgroundJob;

use OCA\OpenCatalogi\BackgroundJob\AttachmentReadingJob;
use OCA\OpenCatalogi\Service\AttachmentReading\AttachmentReadingStore;
use OCA\OpenCatalogi\Service\AttachmentReading\RedactedOriginalGuard;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use ReflectionMethod;
use RuntimeException;

/**
 * Double of OpenRegister's TextExtractionService.
 */
class ReadingFakeExtractor {

	/** @var list<int> */
	public array $asked = [];

	public function __construct(public ?string $text = null) {
	}//end __construct()

	public function getExtractedText(int $fileId): ?string {
		$this->asked[] = $fileId;
		return $this->text;
	}//end getExtractedText()
}//end class

/**
 * Whether the job's read runs in OpenRegister's system scope, whichever shape
 * OpenRegister has: the SystemOperationContextInterface contract (an instance
 * since openregister 23323cda, a static call into it is a fatal error) or the
 * pre-contract static class.
 */
class ReadingScopeProbe {

	/** @var int The depth of the contract double's run(). */
	public static int $depth = 0;

	/**
	 * Whether a system operation is running; null without OpenRegister.
	 *
	 * @return bool|null
	 */
	public static function isActive(): ?bool {
		if (interface_exists(AttachmentReadingJob::SYSTEM_SCOPE_CONTRACT) === true) {
			return self::$depth > 0;
		}

		$scope = AttachmentReadingJob::SYSTEM_SCOPE;
		if (class_exists($scope) === true && is_callable([$scope, 'isActive']) === true) {
			return call_user_func([$scope, 'isActive']);
		}

		return null;
	}//end isActive()
}//end class

/**
 * Double of filinq's OcrExtractionFallback.
 */
class ReadingFakeFallback {

	/** @var list<array{0: int, 1: object, 2: bool}> */
	public array $calls = [];

	public ?\Throwable $throws = null;

	/** @var list<bool|null> Whether each call ran in OpenRegister's system scope; null without OpenRegister. */
	public array $inSystemScope = [];

	public function __construct(public array $answer = []) {
	}//end __construct()

	public function afterExtraction(int $fileId, object $textExtractor, bool $force): array {
		$this->calls[] = [$fileId, $textExtractor, $force];
		$active = ReadingScopeProbe::isActive();

		$this->inSystemScope[] = $active;
		if ($this->throws !== null) {
			throw $this->throws;
		}

		return $this->answer;
	}//end afterExtraction()
}//end class

/**
 * Tests for AttachmentReadingJob.
 *
 * @covers \OCA\OpenCatalogi\BackgroundJob\AttachmentReadingJob
 * @covers \OCA\OpenCatalogi\BackgroundJob\OcrAnswerState
 */
class AttachmentReadingJobTest extends TestCase {

	private ReadingFakeExtractor $extractor;

	private ?ReadingFakeFallback $fallback = null;

	private bool $filinqEnabled = true;

	private string $mimeType = 'application/pdf';

	/**
	 * The redaction guard the job is built with, or null for none.
	 *
	 * @var RedactedOriginalGuard|null
	 */
	private ?RedactedOriginalGuard $guard = null;

	/** @var list<array<string, mixed>> */
	private array $recorded = [];

	/**
	 * Container answers that replace the doubles, by id; a Throwable is thrown.
	 *
	 * @var array<string, mixed>
	 */
	private array $overrides = [];

	/**
	 * What the store throws on record(), or null to record.
	 *
	 * @var \Throwable|null
	 */
	private ?\Throwable $recordFails = null;

	/**
	 * The logger the job is built with, or null for a NullLogger.
	 *
	 * @var \Psr\Log\LoggerInterface|null
	 */
	private ?\Psr\Log\LoggerInterface $logger = null;

	protected function setUp(): void {
		$this->extractor = new ReadingFakeExtractor();

	}//end setUp()

	/**
	 * A double of OpenRegister's SystemOperationContextInterface that tracks its depth in ReadingScopeProbe.
	 *
	 * @return object
	 */
	private function scopeContract(): object {
		$contract = $this->createMock(AttachmentReadingJob::SYSTEM_SCOPE_CONTRACT);
		$contract->method('run')->willReturnCallback(
			static function (callable $operation): mixed {
				ReadingScopeProbe::$depth++;
				try {
					return $operation();
				} finally {
					ReadingScopeProbe::$depth--;
				}
			}
		);

		return $contract;
	}//end scopeContract()

	/**
	 * The job under test.
	 *
	 * @return AttachmentReadingJob
	 */
	private function job(): AttachmentReadingJob {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturnCallback(fn (string $app): bool => $app === 'filinq' && $this->filinqEnabled);

		$file = $this->createMock(File::class);
		$file->method('getMimeType')->willReturnCallback(fn (): string => $this->mimeType);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getFirstNodeById')->willReturn($file);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id) use ($apps, $root): mixed {
				if (array_key_exists($id, $this->overrides) === true) {
					return ($this->overrides[$id] instanceof \Throwable) ? throw $this->overrides[$id] : $this->overrides[$id];
				}

				if ($id === IAppManager::class) {
					return $apps;
				}

				if ($id === IRootFolder::class) {
					return $root;
				}

				if ($id === AttachmentReadingJob::TEXT_EXTRACTION_CLASS) {
					return $this->extractor;
				}

				if ($id === AttachmentReadingJob::OCR_FALLBACK_CLASS && $this->fallback !== null) {
					return $this->fallback;
				}

				if ($id === AttachmentReadingJob::SYSTEM_SCOPE_CONTRACT) {
					return $this->scopeContract();
				}

				throw new RuntimeException('not registered: ' . $id);
			}
		);
		$container->method('has')->willReturnCallback(
			static fn (string $id): bool => $id === AttachmentReadingJob::SYSTEM_SCOPE_CONTRACT
				&& interface_exists(AttachmentReadingJob::SYSTEM_SCOPE_CONTRACT) === true
		);

		$store = $this->createMock(AttachmentReadingStore::class);
		$store->method('record')->willReturnCallback(
			function (int $fileId, string $publicationId, string $state, string $reason): void {
				if ($this->recordFails !== null) {
					throw $this->recordFails;
				}

				$this->recorded[] = ['fileId' => $fileId, 'publication' => $publicationId, 'state' => $state, 'reason' => $reason];
			}
		);

		return new AttachmentReadingJob(
			$this->createMock(ITimeFactory::class),
			$container,
			$store,
			($this->logger ?? new NullLogger()),
			$this->guard
		);
	}//end job()

	/**
	 * Run the protected run() as the job list would.
	 *
	 * @param mixed $argument The job argument.
	 *
	 * @return void
	 */
	private function runJob(mixed $argument): void {
		$run = new ReflectionMethod(AttachmentReadingJob::class, 'run');
		$run->invoke($this->job(), $argument);
	}//end runJob()

	/**
	 * Whether filinq's class exists in this test run; the job looks it up by name.
	 *
	 * @return void
	 */
	private function defineFilinqClass(): void {
		if (class_exists(AttachmentReadingJob::OCR_FALLBACK_CLASS) === false) {
			eval('namespace OCA\Filinq\Service\Ocr; class OcrExtractionFallback {}');
		}
	}//end defineFilinqClass()

	/**
	 * A guard that answers for this file.
	 *
	 * @param bool|null $answer What isRedactedOriginal() answers.
	 *
	 * @return void
	 */
	private function guardAnswers(?bool $answer): void {
		$this->guard = $this->createMock(RedactedOriginalGuard::class);
		$this->guard->method('isRedactedOriginal')->willReturn($answer);
	}//end guardAnswers()

	public function testAStateThatCannotBeRecordedIsLoggedAndTheJobDoesNotThrow(): void {
		$this->extractor->text = 'Getypte tekst';
		$this->recordFails = new RuntimeException('database gone');
		$this->logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$this->logger->expects($this->once())->method('error')->with(
			'[AttachmentReadingJob] the reading state could not be recorded',
			['fileId' => 42, 'state' => 'typed', 'exception' => 'database gone']
		);

		$this->runJob(['fileId' => 42, 'publication' => 'pub-1']);

		$this->assertSame([], $this->recorded);
	}//end testAStateThatCannotBeRecordedIsLoggedAndTheJobDoesNotThrow()

	public function testWithoutTextExtractionTheReadFails(): void {
		$this->overrides[AttachmentReadingJob::TEXT_EXTRACTION_CLASS] = new RuntimeException('no openregister');
		$this->assertSame(['failed', 'Text extraction is not available'], $this->job()->read(42, false));

		$this->overrides[AttachmentReadingJob::TEXT_EXTRACTION_CLASS] = new \stdClass();
		$this->assertSame(['failed', 'Text extraction is not available'], $this->job()->read(42, false));
	}//end testWithoutTextExtractionTheReadFails()

	public function testUnreadableExtractedTextFailsAndIsLogged(): void {
		$this->overrides[AttachmentReadingJob::TEXT_EXTRACTION_CLASS] = new class {
			public function getExtractedText(int $fileId): ?string {
				throw new RuntimeException('index offline');
			}
		};
		$this->logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$this->logger->expects($this->once())->method('warning')
			->with('[AttachmentReadingJob] extracted text unreadable', ['fileId' => 42, 'exception' => 'index offline']);

		$this->assertSame(['failed', 'The extracted text could not be read'], $this->job()->read(42, false));
	}//end testUnreadableExtractedTextFailsAndIsLogged()

	public function testAFileThatCannotBeFoundFails(): void {
		$this->extractor->text = '';
		$this->overrides[IRootFolder::class] = new RuntimeException('no storage');
		$this->assertSame(['failed', 'The file cannot be found'], $this->job()->read(42, false));

		$root = $this->createMock(IRootFolder::class);
		$root->method('getFirstNodeById')->willReturn(null);
		$this->overrides[IRootFolder::class] = $root;
		$this->assertSame(['failed', 'The file cannot be found'], $this->job()->read(42, false));
	}//end testAFileThatCannotBeFoundFails()

	public function testAFallbackWithoutTheOcrMethodIsUnavailable(): void {
		$this->defineFilinqClass();
		$this->extractor->text = '';
		$this->overrides[AttachmentReadingJob::OCR_FALLBACK_CLASS] = new \stdClass();

		$this->assertSame(['unavailable', 'OCR is not installed'], $this->job()->read(42, false));
	}//end testAFallbackWithoutTheOcrMethodIsUnavailable()

	public function testTheOriginalOfARedactedDocumentIsNeverRead(): void {
		$this->defineFilinqClass();
		$this->extractor->text = '';
		$this->fallback = new ReadingFakeFallback(['ocr' => ['ran' => true, 'ingested' => true]]);
		$this->guardAnswers(answer: true);

		$this->runJob(['fileId' => 42, 'publication' => 'pub-1']);

		$this->assertSame(
			[['fileId' => 42, 'publication' => 'pub-1', 'state' => 'none', 'reason' => 'Original of a redacted document is not indexed']],
			$this->recorded
		);
		$this->assertSame([], $this->extractor->asked, 'the original is not even read for typed text');
		$this->assertSame([], $this->fallback->calls, 'the original is never sent to OCR');
	}//end testTheOriginalOfARedactedDocumentIsNeverRead()

	public function testAnUncheckableFileIsNotRead(): void {
		$this->defineFilinqClass();
		$this->guardAnswers(answer: null);

		$this->runJob(['fileId' => 42, 'publication' => 'pub-1']);

		$this->assertSame('failed', $this->recorded[0]['state']);
		$this->assertSame([], $this->extractor->asked);
	}//end testAnUncheckableFileIsNotRead()

	public function testAFileThatIsNoRedactedOriginalIsReadAsBefore(): void {
		$this->defineFilinqClass();
		$this->extractor->text = 'Besluit op het verzoek om informatie';
		$this->guardAnswers(answer: false);

		$this->runJob(['fileId' => 42, 'publication' => 'pub-1']);

		$this->assertSame('typed', $this->recorded[0]['state']);
	}//end testAFileThatIsNoRedactedOriginalIsReadAsBefore()

	public function testATypedPdfIsRecordedAsTypedWithoutOcr(): void {
		$this->defineFilinqClass();
		$this->extractor->text = 'Besluit op het verzoek om informatie';
		$this->fallback = new ReadingFakeFallback(['ocr' => ['ran' => true, 'ingested' => true]]);

		$this->runJob(['fileId' => 42, 'publication' => 'pub-1']);

		$this->assertSame([['fileId' => 42, 'publication' => 'pub-1', 'state' => 'typed', 'reason' => '']], $this->recorded);
		$this->assertSame([42], $this->extractor->asked);
		$this->assertSame([], $this->fallback->calls, 'a typed PDF is never sent to OCR');
	}//end testATypedPdfIsRecordedAsTypedWithoutOcr()

	public function testAScanWithoutTextIsSentToTheOcrFallback(): void {
		$this->defineFilinqClass();
		$this->fallback = new ReadingFakeFallback(
			['ocr' => ['ran' => true, 'ingested' => true, 'textLength' => 312], 'ocrDetectionPending' => false]
		);

		$this->runJob(['fileId' => 7, 'publication' => 'pub-2']);

		$this->assertCount(1, $this->fallback->calls);
		$this->assertSame(7, $this->fallback->calls[0][0]);
		$this->assertSame($this->extractor, $this->fallback->calls[0][1], 'the fallback gets OpenRegister\'s extractor to ingest into');
		$this->assertFalse($this->fallback->calls[0][2]);
		$this->assertSame([['fileId' => 7, 'publication' => 'pub-2', 'state' => 'ocr', 'reason' => '']], $this->recorded);
	}//end testAScanWithoutTextIsSentToTheOcrFallback()

	/**
	 * The job runs from cron without a user, so the fallback runs in
	 * OpenRegister's system scope: filinq's write of the OCR result was
	 * refused as Anonymous and every scan ended as failed.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
	 */
	public function testTheOcrFallbackRunsInOpenRegistersSystemScope(): void {
		$this->defineFilinqClass();
		if (interface_exists(AttachmentReadingJob::SYSTEM_SCOPE_CONTRACT) === false && class_exists(AttachmentReadingJob::SYSTEM_SCOPE) === false) {
			eval(
				'namespace OCA\\OpenRegister\\Service; class SystemOperationContext {'
				. ' private static int $depth = 0;'
				. ' public static function run(callable $operation) { self::$depth++; try { return $operation(); } finally { self::$depth--; } }'
				. ' public static function isActive(): bool { return self::$depth > 0; } }'
			);
		}

		$this->fallback = new ReadingFakeFallback(['ocr' => ['ran' => true, 'ingested' => true]]);

		$this->runJob(argument: ['fileId' => 7, 'publication' => 'pub-2']);

		$this->assertSame(expected: [true], actual: $this->fallback->inSystemScope);
		$this->assertFalse(condition: ReadingScopeProbe::isActive(), message: 'the scope ends with the call');
		$this->assertSame(expected: 'ocr', actual: $this->recorded[0]['state']);
	}//end testTheOcrFallbackRunsInOpenRegistersSystemScope()

	public function testReadAgainPassesForceToTheFallback(): void {
		$this->defineFilinqClass();
		$this->mimeType = 'image/tiff';
		$this->fallback = new ReadingFakeFallback(['ocr' => ['ran' => true, 'ingested' => true]]);

		$this->runJob(['fileId' => 8, 'publication' => 'pub-2', 'force' => true]);

		$this->assertTrue($this->fallback->calls[0][2]);
		$this->assertSame('ocr', $this->recorded[0]['state']);
	}//end testReadAgainPassesForceToTheFallback()

	public function testWithoutFilinqTheStateIsUnavailable(): void {
		$this->defineFilinqClass();
		$this->filinqEnabled = false;
		$this->fallback = new ReadingFakeFallback(['ocr' => ['ran' => true, 'ingested' => true]]);

		$this->runJob(['fileId' => 9, 'publication' => 'pub-3']);

		$this->assertSame([['fileId' => 9, 'publication' => 'pub-3', 'state' => 'unavailable', 'reason' => 'OCR is not installed']], $this->recorded);
		$this->assertSame([], $this->fallback->calls);
	}//end testWithoutFilinqTheStateIsUnavailable()

	public function testAFilinqWithoutTheFallbackServiceIsUnavailable(): void {
		$this->defineFilinqClass();
		$this->fallback = null;

		$this->runJob(['fileId' => 9, 'publication' => 'pub-3']);

		$this->assertSame('unavailable', $this->recorded[0]['state']);
		$this->assertSame('OCR is not installed', $this->recorded[0]['reason']);
	}//end testAFilinqWithoutTheFallbackServiceIsUnavailable()

	public function testAnOcrSkippedAnswerIsRecordedAsFailed(): void {
		$this->defineFilinqClass();
		$this->fallback = new ReadingFakeFallback(['ocr' => ['ran' => false, 'reason' => 'Tesseract is not installed'], 'ocrSkipped' => 'Tesseract is not installed']);

		$this->runJob(['fileId' => 11, 'publication' => 'pub-4']);

		$this->assertSame([['fileId' => 11, 'publication' => 'pub-4', 'state' => 'failed', 'reason' => 'Tesseract is not installed']], $this->recorded);
	}//end testAnOcrSkippedAnswerIsRecordedAsFailed()

	public function testAPendingDetectionIsWaiting(): void {
		$this->defineFilinqClass();
		$this->fallback = new ReadingFakeFallback(['ocr' => ['ran' => true, 'ingested' => false], 'ocrDetectionPending' => true]);

		$this->runJob(['fileId' => 12, 'publication' => 'pub-4']);

		$this->assertSame('waiting', $this->recorded[0]['state']);
	}//end testAPendingDetectionIsWaiting()

	public function testAnEmptyAnswerOrAnEmptyReadIsNone(): void {
		$job = $this->job();

		$this->assertSame(['none', 'No text found'], $job->fromOcrAnswer(answer: []));
		$this->assertSame(['none', 'No text found'], $job->fromOcrAnswer(answer: ['ocr' => ['ran' => true, 'ingested' => true, 'textLength' => 0]]));
		$this->assertSame(['failed', 'OCR did not complete'], $job->fromOcrAnswer(answer: ['ocr' => ['ran' => true, 'ingested' => false]]));
		$this->assertSame(['failed', 'OCR was skipped'], $job->fromOcrAnswer(answer: ['ocrSkipped' => '']));
	}//end testAnEmptyAnswerOrAnEmptyReadIsNone()

	public function testAFallbackThatThrowsIsFailedAndTheJobDoesNotThrow(): void {
		$this->defineFilinqClass();
		$this->fallback = new ReadingFakeFallback();
		$this->fallback->throws = new RuntimeException('tesseract crashed');

		$this->runJob(['fileId' => 13, 'publication' => 'pub-5']);

		$this->assertSame([['fileId' => 13, 'publication' => 'pub-5', 'state' => 'failed', 'reason' => 'OCR failed']], $this->recorded);
	}//end testAFallbackThatThrowsIsFailedAndTheJobDoesNotThrow()

	public function testAFileThatIsNeitherPdfNorImageIsNotSentToOcr(): void {
		$this->defineFilinqClass();
		$this->mimeType = 'application/zip';
		$this->fallback = new ReadingFakeFallback(['ocr' => ['ran' => true, 'ingested' => true]]);

		$this->runJob(['fileId' => 14, 'publication' => 'pub-6']);

		$this->assertSame([], $this->fallback->calls);
		$this->assertSame('none', $this->recorded[0]['state']);
	}//end testAFileThatIsNeitherPdfNorImageIsNotSentToOcr()

	public function testAnArgumentWithoutFileOrPublicationRecordsNothing(): void {
		$this->runJob(['fileId' => 0, 'publication' => 'pub-7']);
		$this->runJob(['fileId' => 5, 'publication' => '']);
		$this->runJob('not an array');

		$this->assertSame([], $this->recorded);
		$this->assertSame([], $this->extractor->asked);
	}//end testAnArgumentWithoutFileOrPublicationRecordsNothing()
}//end class
