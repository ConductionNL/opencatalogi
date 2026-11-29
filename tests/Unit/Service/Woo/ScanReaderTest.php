<?php

/**
 * Unit tests for ScanReader.
 *
 * The doubles mirror the real signatures: filinq
 * `OCA\Filinq\Service\OcrService::processFile(int $fileId): array{text, confidence, ocrProcessed, words?}`
 * (filinq tests/unit/Service/Ocr/OcrServiceWordsTest.php and OcrServiceProcessFileTest.php),
 * and OpenRegister `TextExtractionService::extractFromProvidedText(ProvidedTextRequest $request): void`
 * and `getExtractedText(int $fileId): ?string`.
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
 * @spec openspec/changes/woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Files\Service;

if (class_exists(ProvidedTextRequest::class) === false) {
	/**
	 * OpenRegister's ProvidedTextRequest, with its real constructor (openregister lib/Files/Service/ProvidedTextRequest.php).
	 */
	final class ProvidedTextRequest {
		public function __construct(
			public readonly int $fileId,
			public readonly string $text,
			public readonly ?array $entityTypes = null,
			public readonly string $method = 'ocr',
			public readonly ?array $words = null,
		) {
		}//end __construct()
	}//end class
}

namespace Unit\Service\Woo;

use OCA\OpenCatalogi\Service\Woo\ScanReader;
use OCA\OpenRegister\Files\Service\ProvidedTextRequest;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Double of filinq's OcrService, with its real method signature.
 */
class ScanFakeOcrService {

	/** @var array<string, mixed> */
	public array $answer = [];

	public ?\Throwable $throw = null;

	/** @var array<int, int> */
	public array $asked = [];

	public function processFile(int $fileId): array {
		$this->asked[] = $fileId;
		if ($this->throw !== null) {
			throw $this->throw;
		}

		return $this->answer;
	}//end processFile()
}//end class

/**
 * Double of OpenRegister's TextExtractionService, the two methods ScanReader calls.
 */
class ScanFakeTextExtraction {

	/** @var array<int, ProvidedTextRequest> */
	public array $provided = [];

	public ?string $extracted = null;

	public ?\Throwable $throw = null;

	public function extractFromProvidedText(ProvidedTextRequest $request): void {
		if ($this->throw !== null) {
			throw $this->throw;
		}

		$this->provided[] = $request;
	}//end extractFromProvidedText()

	public function getExtractedText(int $fileId): ?string {
		return $this->extracted;
	}//end getExtractedText()
}//end class

/**
 * A ScanReader whose PDF pages are given, as OpenRegister's parser would read them.
 */
class PagedScanReader extends ScanReader {

	/** @var array<int, string>|null */
	public ?array $pages = null;

	protected function pdfPageTexts(File $file): ?array {
		return $this->pages;
	}//end pdfPageTexts()
}//end class

/**
 * Tests for ScanReader.
 *
 * @covers \OCA\OpenCatalogi\Service\Woo\ScanReader
 */
class ScanReaderTest extends TestCase {

	private ScanFakeOcrService $ocr;

	private ScanFakeTextExtraction $extraction;

	private bool $filinqInstalled = true;

	private bool $filinqRegistered = true;

	/** @var array<int, array<string, mixed>> */
	private const WORDS = [
		['text' => 'Jan', 'page' => 1, 'box' => ['x' => 0.1, 'y' => 0.2, 'w' => 0.05, 'h' => 0.02]],
		['text' => 'de', 'page' => 1, 'box' => ['x' => 0.16, 'y' => 0.2, 'w' => 0.03, 'h' => 0.02]],
		['text' => 'Vries', 'page' => 1, 'box' => ['x' => 0.2, 'y' => 0.2, 'w' => 0.07, 'h' => 0.02]],
	];

	protected function setUp(): void {
		$this->ocr = new ScanFakeOcrService();
		$this->ocr->answer = ['text' => 'Geachte Jan de Vries', 'confidence' => 91.5, 'ocrProcessed' => true, 'words' => self::WORDS];
		$this->extraction = new ScanFakeTextExtraction();
	}//end setUp()

	/**
	 * The reader under test, with the PDF pages as given.
	 *
	 * @param array<int, string>|null $pages The text per page, or null when no parser is loaded.
	 *
	 * @return PagedScanReader
	 */
	private function reader(?array $pages = null): PagedScanReader {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id): object {
				if ($id === ScanReader::OCR_SERVICE && $this->filinqRegistered === false) {
					throw new \RuntimeException('not registered');
				}

				return match ($id) {
					ScanReader::OCR_SERVICE => $this->ocr,
					ScanReader::TEXT_EXTRACTION => $this->extraction,
				};
			}
		);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, mixed $parameters = []): string => vsprintf($text, (array)$parameters));
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isInstalled')->willReturnCallback(fn (string $app): bool => $app === ScanReader::OCR_APP ? $this->filinqInstalled : true);

		$reader = new PagedScanReader($container, $l10n, $this->createMock(LoggerInterface::class), $apps);
		$reader->pages = $pages;
		return $reader;
	}//end reader()

	/**
	 * A file double.
	 *
	 * @param string $mimeType The type.
	 * @param int $id The id.
	 *
	 * @return File
	 */
	private function file(string $mimeType, int $id = 31): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getMimeType')->willReturn($mimeType);
		$file->method('getContent')->willReturn('%PDF-1.4');
		return $file;
	}//end file()

	public function testAScanIsReadAndItsWordsReachDetection(): void {
		$result = $this->reader(pages: [''])->read($this->file('application/pdf'));

		$this->assertSame(ScanReader::READ, $result['state']);
		$this->assertSame(['ran' => true, 'confidence' => 91.5, 'words' => 3], $result['ocr']);
		$this->assertSame([31], $this->ocr->asked);
		$this->assertCount(1, $this->extraction->provided);
		$request = $this->extraction->provided[0];
		$this->assertSame(31, $request->fileId);
		$this->assertSame('Geachte Jan de Vries', $request->text);
		$this->assertSame('ocr', $request->method);
		$this->assertNull($request->entityTypes);
		$this->assertSame(self::WORDS, $request->words);
	}//end testAScanIsReadAndItsWordsReachDetection()

	public function testAnImageIsAlwaysAScan(): void {
		$result = $this->reader()->read($this->file('image/png'));

		$this->assertSame(ScanReader::READ, $result['state']);
		$this->assertSame([31], $this->ocr->asked);
	}//end testAnImageIsAlwaysAScan()

	public function testWithoutFilinqAScanIsBlocked(): void {
		$this->filinqInstalled = false;

		$result = $this->reader(pages: [''])->read($this->file('application/pdf'));

		$this->assertSame(ScanReader::BLOCKED, $result['state']);
		$this->assertStringContainsString('This document is a scan and no OCR is available', $result['reason']);
		$this->assertSame(ScanReader::noOcr(), $result['ocr']);
		$this->assertSame([], $this->ocr->asked);
		$this->assertSame([], $this->extraction->provided);
	}//end testWithoutFilinqAScanIsBlocked()

	public function testAFilinqWithoutItsOcrServiceBlocksAScan(): void {
		$this->filinqRegistered = false;

		$result = $this->reader()->read($this->file('image/jpeg'));

		$this->assertSame(ScanReader::BLOCKED, $result['state']);
		$this->assertStringContainsString('no OCR is available', $result['reason']);
	}//end testAFilinqWithoutItsOcrServiceBlocksAScan()

	public function testOcrWithoutWordPositionsIsBlocked(): void {
		unset($this->ocr->answer['words']);

		$result = $this->reader(pages: [''])->read($this->file('application/pdf'));

		$this->assertSame(ScanReader::BLOCKED, $result['state']);
		$this->assertStringContainsString('no word positions', $result['reason']);
		$this->assertSame(['ran' => true, 'confidence' => 91.5, 'words' => 0], $result['ocr']);
		$this->assertSame([], $this->extraction->provided);
	}//end testOcrWithoutWordPositionsIsBlocked()

	public function testOcrThatFoundNothingIsBlocked(): void {
		$this->ocr->answer = ['text' => '', 'confidence' => 0.0, 'ocrProcessed' => false];

		$result = $this->reader()->read($this->file('image/tiff'));

		$this->assertSame(ScanReader::BLOCKED, $result['state']);
		$this->assertStringContainsString('found no text', $result['reason']);
		$this->assertFalse($result['ocr']['ran']);
	}//end testOcrThatFoundNothingIsBlocked()

	public function testFailingOcrIsBlocked(): void {
		$this->ocr->throw = new \RuntimeException('tesseract crashed on Jan de Vries');

		$result = $this->reader()->read($this->file('image/png'));

		$this->assertSame(ScanReader::BLOCKED, $result['state']);
		$this->assertStringContainsString('OCR of this scan failed', $result['reason']);
		$this->assertStringNotContainsString('Jan', $result['reason']);
	}//end testFailingOcrIsBlocked()

	public function testOpenRegisterRefusingTheWordsBlocksTheScan(): void {
		$this->extraction->throw = new \RuntimeException('not found');

		$result = $this->reader()->read($this->file('image/png'));

		$this->assertSame(ScanReader::BLOCKED, $result['state']);
		$this->assertStringContainsString('OpenRegister cannot take the words', $result['reason']);
		$this->assertTrue($result['ocr']['ran']);
		$this->assertSame(3, $result['ocr']['words']);
	}//end testOpenRegisterRefusingTheWordsBlocksTheScan()

	public function testABornDigitalPdfSkipsOcr(): void {
		$result = $this->reader(pages: ['Geachte heer', 'Met vriendelijke groet'])->read($this->file('application/pdf'));

		$this->assertSame(ScanReader::TEXT, $result['state']);
		$this->assertSame('', $result['reason']);
		$this->assertSame(ScanReader::noOcr(), $result['ocr']);
		$this->assertSame([], $this->ocr->asked);
		$this->assertSame([], $this->extraction->provided);
	}//end testABornDigitalPdfSkipsOcr()

	public function testAPdfWithOneScannedPageIsReadByOcr(): void {
		$result = $this->reader(pages: ['Geachte heer', "  \n "])->read($this->file('application/pdf'));

		$this->assertSame(ScanReader::READ, $result['state']);
		$this->assertSame([31], $this->ocr->asked);
	}//end testAPdfWithOneScannedPageIsReadByOcr()

	public function testAnUnreadablePdfIsTreatedAsAScan(): void {
		$result = $this->reader(pages: [])->read($this->file('application/pdf'));

		$this->assertSame(ScanReader::READ, $result['state']);
	}//end testAnUnreadablePdfIsTreatedAsAScan()

	public function testWithoutTheParserAPdfWithExtractedTextSkipsOcr(): void {
		$this->extraction->extracted = 'Geachte heer';

		$result = $this->reader(pages: null)->read($this->file('application/pdf'));

		$this->assertSame(ScanReader::TEXT, $result['state']);
		$this->assertSame([], $this->ocr->asked);
	}//end testWithoutTheParserAPdfWithExtractedTextSkipsOcr()

	public function testWithoutTheParserAPdfWithoutExtractedTextIsReadByOcr(): void {
		$this->extraction->extracted = " \n";

		$result = $this->reader(pages: null)->read($this->file('application/pdf'));

		$this->assertSame(ScanReader::READ, $result['state']);
	}//end testWithoutTheParserAPdfWithoutExtractedTextIsReadByOcr()

	public function testAnOfficeFileHasItsOwnText(): void {
		$result = $this->reader()->read($this->file('application/vnd.openxmlformats-officedocument.wordprocessingml.document'));

		$this->assertSame(ScanReader::TEXT, $result['state']);
		$this->assertSame([], $this->ocr->asked);
	}//end testAnOfficeFileHasItsOwnText()

	public function testTheRealParserPathReadsAnUnparseablePdfAsAScan(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id): object => match ($id) {
				ScanReader::OCR_SERVICE => $this->ocr,
				ScanReader::TEXT_EXTRACTION => $this->extraction,
			}
		);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$reader = new ScanReader($container, $l10n, $this->createMock(LoggerInterface::class));

		// Without OpenRegister's parser loaded this reads the extracted text; with it, '%PDF-1.4' has no pages.
		$this->assertFalse($reader->hasTextLayer($this->file('application/pdf')));
	}//end testTheRealParserPathReadsAnUnparseablePdfAsAScan()

	public function testTheFilinqOcrContract(): void {
		$method = new \ReflectionMethod(ScanFakeOcrService::class, 'processFile');
		$this->assertSame('int', (string)$method->getParameters()[0]->getType());
		$this->assertSame('array', (string)$method->getReturnType());

		// The keys this side reads: ocrProcessed, text, confidence, and per word text, page and box {x, y, w, h}.
		$result = $this->reader()->read($this->file('image/png', 77));

		$this->assertSame([77], $this->ocr->asked);
		$this->assertSame(ScanReader::OCR_SERVICE, 'OCA\\Filinq\\Service\\OcrService');
		$word = $this->extraction->provided[0]->words[0];
		$this->assertSame(['text', 'page', 'box'], array_keys($word));
		$this->assertSame(['x', 'y', 'w', 'h'], array_keys($word['box']));
		$this->assertSame(91.5, $result['ocr']['confidence']);
	}//end testTheFilinqOcrContract()

	public function testEveryPageHasText(): void {
		$this->assertTrue(ScanReader::everyPageHasText(['a', 'b']));
		$this->assertFalse(ScanReader::everyPageHasText(['a', '']));
		$this->assertFalse(ScanReader::everyPageHasText([]));
	}//end testEveryPageHasText()
}//end class
