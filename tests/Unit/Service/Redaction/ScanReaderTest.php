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
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
 */

declare(strict_types=1);

namespace Unit\Service\Redaction;

use OCA\OpenCatalogi\Service\Redaction\ScanReader;
use OCA\OpenRegister\Files\Service\ProvidedTextRequest;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

if (class_exists(class: ProvidedTextRequest::class) === false) {
	include_once __DIR__ . '/Stubs/ProvidedTextRequest.php';
}

/**
 * Double of filinq's OcrService, with its real method signature.
 */
class ScanFakeOcrService {

	/**
	 * What processFile() answers.
	 *
	 * @var array<string, mixed>
	 */
	public array $answer = [];

	/**
	 * What processFile() throws, if anything.
	 *
	 * @var \Throwable|null
	 */
	public ?\Throwable $throw = null;

	/**
	 * The file ids asked for.
	 *
	 * @var array<int, int>
	 */
	public array $asked = [];

	/**
	 * Mirrors filinq OcrService::processFile().
	 *
	 * @param int $fileId The Nextcloud file id.
	 *
	 * @return array<string, mixed>
	 */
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

	/**
	 * The requests extractFromProvidedText() received.
	 *
	 * @var array<int, ProvidedTextRequest>
	 */
	public array $provided = [];

	/**
	 * What getExtractedText() answers.
	 *
	 * @var string|null
	 */
	public ?string $extracted = null;

	/**
	 * What extractFromProvidedText() throws, if anything.
	 *
	 * @var \Throwable|null
	 */
	public ?\Throwable $throw = null;

	/**
	 * Mirrors OpenRegister TextExtractionService::extractFromProvidedText().
	 *
	 * @param ProvidedTextRequest $request The text and words.
	 *
	 * @return void
	 */
	public function extractFromProvidedText(ProvidedTextRequest $request): void {
		if ($this->throw !== null) {
			throw $this->throw;
		}

		$this->provided[] = $request;
	}//end extractFromProvidedText()

	/**
	 * Mirrors OpenRegister TextExtractionService::getExtractedText().
	 *
	 * @param int $fileId The file.
	 *
	 * @return string|null
	 */
	public function getExtractedText(int $fileId): ?string {
		unset($fileId);
		return $this->extracted;
	}//end getExtractedText()
}//end class

/**
 * A ScanReader whose PDF pages are given, as OpenRegister's parser would read them.
 */
class PagedScanReader extends ScanReader {

	/**
	 * The text per page, or null when no parser is loaded.
	 *
	 * @var array<int, string>|null
	 */
	public ?array $pages = null;

	/**
	 * The given pages.
	 *
	 * @param File $file The PDF.
	 *
	 * @return array<int, string>|null
	 */
	public function pdfPageTexts(File $file): ?array {
		unset($file);
		return $this->pages;
	}//end pdfPageTexts()
}//end class

/**
 * Tests for ScanReader.
 *
 * @covers \OCA\OpenCatalogi\Service\Redaction\ScanReader
 */
class ScanReaderTest extends TestCase {

	/**
	 * Three OCR words with their page and box, as filinq returns them.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private const WORDS = [
		['text' => 'Jan', 'page' => 1, 'box' => ['x' => 0.1, 'y' => 0.2, 'w' => 0.05, 'h' => 0.02]],
		['text' => 'de', 'page' => 1, 'box' => ['x' => 0.16, 'y' => 0.2, 'w' => 0.03, 'h' => 0.02]],
		['text' => 'Vries', 'page' => 1, 'box' => ['x' => 0.2, 'y' => 0.2, 'w' => 0.07, 'h' => 0.02]],
	];

	/**
	 * filinq's OCR.
	 *
	 * @var ScanFakeOcrService
	 */
	private ScanFakeOcrService $ocr;

	/**
	 * OpenRegister's text extraction.
	 *
	 * @var ScanFakeTextExtraction
	 */
	private ScanFakeTextExtraction $extraction;

	/**
	 * Whether filinq is installed.
	 *
	 * @var boolean
	 */
	private bool $filinqInstalled = true;

	/**
	 * Whether filinq registered its OCR service.
	 *
	 * @var boolean
	 */
	private bool $filinqRegistered = true;

	/**
	 * Container answers that replace the doubles, by id; a Throwable is thrown.
	 *
	 * @var array<string, object>
	 */
	private array $overrides = [];

	/**
	 * A scan OCR reads with word positions.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->ocr = new ScanFakeOcrService();
		$this->ocr->answer = ['text' => 'Geachte Jan de Vries', 'confidence' => 91.5, 'ocrProcessed' => true, 'words' => self::WORDS];
		$this->extraction = new ScanFakeTextExtraction();
	}//end setUp()

	/**
	 * The container serving filinq's OCR and OpenRegister's extraction.
	 *
	 * @return ContainerInterface
	 */
	private function container(): ContainerInterface {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id): object {
				if (array_key_exists($id, $this->overrides) === true) {
					return ($this->overrides[$id] instanceof \Throwable) ? throw $this->overrides[$id] : $this->overrides[$id];
				}

				if ($id === ScanReader::OCR_SERVICE && $this->filinqRegistered === false) {
					throw new \RuntimeException(message: 'not registered');
				}

				return match ($id) {
					ScanReader::OCR_SERVICE => $this->ocr,
					ScanReader::TEXT_EXTRACTION => $this->extraction,
					IAppManager::class => $this->appManager(),
				};
			}
		);
		return $container;
	}//end container()

	/**
	 * The app manager the container serves, answering whether filinq is installed.
	 *
	 * @return IAppManager
	 */
	private function appManager(): IAppManager {
		$apps = $this->createMock(originalClassName: IAppManager::class);
		$apps->method('isInstalled')->willReturnCallback(
			fn (string $app): bool => $app !== ScanReader::OCR_APP || $this->filinqInstalled
		);
		return $apps;
	}//end appManager()

	/**
	 * An IL10N that fills in the parameters.
	 *
	 * @return IL10N
	 */
	private function l10n(): IL10N {
		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, mixed $parameters = []): string => vsprintf($text, (array)$parameters)
		);
		return $l10n;
	}//end l10n()

	/**
	 * The reader under test, with the PDF pages as given.
	 *
	 * @param array<int, string>|null $pages The text per page, or null when no parser is loaded.
	 *
	 * @return PagedScanReader
	 */
	private function reader(?array $pages = null): PagedScanReader {
		$reader = new PagedScanReader(
			container: $this->container(),
			l10n: $this->l10n(),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);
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
		$file = $this->createMock(originalClassName: File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getMimeType')->willReturn($mimeType);
		$file->method('getContent')->willReturn('%PDF-1.4');
		return $file;
	}//end file()

	/**
	 * A scan is read by filinq and its words, with their positions, go to OpenRegister's detection.
	 *
	 * @return void
	 */
	public function testAScanIsReadAndItsWordsReachDetection(): void {
		$result = $this->reader(pages: [''])->read(file: $this->file(mimeType: 'application/pdf'));

		$this->assertSame(expected: ScanReader::READ, actual: $result['state']);
		$this->assertSame(expected: ['ran' => true, 'confidence' => 91.5, 'words' => 3, 'pages' => [1]], actual: $result['ocr']);
		$this->assertSame(expected: [31], actual: $this->ocr->asked);
		$this->assertCount(expectedCount: 1, haystack: $this->extraction->provided);
		$request = $this->extraction->provided[0];
		$this->assertSame(expected: 31, actual: $request->fileId);
		$this->assertSame(expected: 'Geachte Jan de Vries', actual: $request->text);
		$this->assertSame(expected: 'ocr', actual: $request->method);
		$this->assertNull(actual: $request->entityTypes);
		$this->assertSame(expected: self::WORDS, actual: $request->words);
	}//end testAScanIsReadAndItsWordsReachDetection()

	/**
	 * An image is always a scan.
	 *
	 * @return void
	 */
	public function testAnImageIsAlwaysAScan(): void {
		$result = $this->reader()->read(file: $this->file(mimeType: 'image/png'));

		$this->assertSame(expected: ScanReader::READ, actual: $result['state']);
		$this->assertSame(expected: [31], actual: $this->ocr->asked);
	}//end testAnImageIsAlwaysAScan()

	/**
	 * Without filinq a scan is blocked with the reason.
	 *
	 * @return void
	 */
	public function testWithoutFilinqAScanIsBlocked(): void {
		$this->filinqInstalled = false;

		$result = $this->reader(pages: [''])->read(file: $this->file(mimeType: 'application/pdf'));

		$this->assertSame(expected: ScanReader::BLOCKED, actual: $result['state']);
		$this->assertStringContainsString(needle: 'This document is a scan and no OCR is available', haystack: $result['reason']);
		$this->assertSame(expected: ScanReader::noOcr(), actual: $result['ocr']);
		$this->assertSame(expected: [], actual: $this->ocr->asked);
		$this->assertSame(expected: [], actual: $this->extraction->provided);
	}//end testWithoutFilinqAScanIsBlocked()

	/**
	 * A filinq that does not provide its OCR service blocks a scan.
	 *
	 * @return void
	 */
	public function testAFilinqWithoutItsOcrServiceBlocksAScan(): void {
		$this->filinqRegistered = false;

		$result = $this->reader()->read(file: $this->file(mimeType: 'image/jpeg'));

		$this->assertSame(expected: ScanReader::BLOCKED, actual: $result['state']);
		$this->assertStringContainsString(needle: 'no OCR is available', haystack: $result['reason']);
	}//end testAFilinqWithoutItsOcrServiceBlocksAScan()

	/**
	 * OCR without word positions blocks: nothing is redacted blind.
	 *
	 * @return void
	 */
	public function testOcrWithoutWordPositionsIsBlocked(): void {
		unset($this->ocr->answer['words']);

		$result = $this->reader(pages: [''])->read(file: $this->file(mimeType: 'application/pdf'));

		$this->assertSame(expected: ScanReader::BLOCKED, actual: $result['state']);
		$this->assertStringContainsString(needle: 'no word positions', haystack: $result['reason']);
		$this->assertSame(expected: ['ran' => true, 'confidence' => 91.5, 'words' => 0, 'pages' => []], actual: $result['ocr']);
		$this->assertSame(expected: [], actual: $this->extraction->provided);
	}//end testOcrWithoutWordPositionsIsBlocked()

	/**
	 * OCR that found no text blocks.
	 *
	 * @return void
	 */
	public function testOcrThatFoundNothingIsBlocked(): void {
		$this->ocr->answer = ['text' => '', 'confidence' => 0.0, 'ocrProcessed' => false];

		$result = $this->reader()->read(file: $this->file(mimeType: 'image/tiff'));

		$this->assertSame(expected: ScanReader::BLOCKED, actual: $result['state']);
		$this->assertStringContainsString(needle: 'found no text', haystack: $result['reason']);
		$this->assertFalse(condition: $result['ocr']['ran']);
	}//end testOcrThatFoundNothingIsBlocked()

	/**
	 * Failing OCR blocks, and its message (which may quote the scan) stays out of the reason.
	 *
	 * @return void
	 */
	public function testFailingOcrIsBlocked(): void {
		$this->ocr->throw = new \RuntimeException(message: 'tesseract crashed on Jan de Vries');

		$result = $this->reader()->read(file: $this->file(mimeType: 'image/png'));

		$this->assertSame(expected: ScanReader::BLOCKED, actual: $result['state']);
		$this->assertStringContainsString(needle: 'OCR of this scan failed', haystack: $result['reason']);
		$this->assertStringNotContainsString(needle: 'Jan', haystack: $result['reason']);
	}//end testFailingOcrIsBlocked()

	/**
	 * OpenRegister refusing the words blocks the scan.
	 *
	 * @return void
	 */
	public function testOpenRegisterRefusingTheWordsBlocksTheScan(): void {
		$this->extraction->throw = new \RuntimeException(message: 'not found');

		$result = $this->reader()->read(file: $this->file(mimeType: 'image/png'));

		$this->assertSame(expected: ScanReader::BLOCKED, actual: $result['state']);
		$this->assertStringContainsString(needle: 'OpenRegister cannot take the words', haystack: $result['reason']);
		$this->assertTrue(condition: $result['ocr']['ran']);
		$this->assertSame(expected: 3, actual: $result['ocr']['words']);
	}//end testOpenRegisterRefusingTheWordsBlocksTheScan()

	/**
	 * A born-digital PDF, with text on every page, skips OCR.
	 *
	 * @return void
	 */
	public function testABornDigitalPdfSkipsOcr(): void {
		$result = $this->reader(pages: ['Geachte heer', 'Met vriendelijke groet'])->read(file: $this->file(mimeType: 'application/pdf'));

		$this->assertSame(expected: ScanReader::TEXT, actual: $result['state']);
		$this->assertSame(expected: '', actual: $result['reason']);
		$this->assertSame(expected: ScanReader::noOcr(), actual: $result['ocr']);
		$this->assertSame(expected: [], actual: $this->ocr->asked);
		$this->assertSame(expected: [], actual: $this->extraction->provided);
	}//end testABornDigitalPdfSkipsOcr()

	/**
	 * A PDF with one page without text is read by OCR.
	 *
	 * @return void
	 */
	public function testAPdfWithOneScannedPageIsReadByOcr(): void {
		$result = $this->reader(pages: ['Geachte heer', "  \n "])->read(file: $this->file(mimeType: 'application/pdf'));

		$this->assertSame(expected: ScanReader::READ, actual: $result['state']);
		$this->assertSame(expected: [31], actual: $this->ocr->asked);
	}//end testAPdfWithOneScannedPageIsReadByOcr()

	/**
	 * A PDF the parser cannot read is treated as a scan.
	 *
	 * @return void
	 */
	public function testAnUnreadablePdfIsTreatedAsAScan(): void {
		$result = $this->reader(pages: [])->read(file: $this->file(mimeType: 'application/pdf'));

		$this->assertSame(expected: ScanReader::READ, actual: $result['state']);
	}//end testAnUnreadablePdfIsTreatedAsAScan()

	/**
	 * Without the parser, a PDF OpenRegister extracted text from skips OCR.
	 *
	 * @return void
	 */
	public function testWithoutTheParserAPdfWithExtractedTextSkipsOcr(): void {
		$this->extraction->extracted = 'Geachte heer';

		$result = $this->reader(pages: null)->read(file: $this->file(mimeType: 'application/pdf'));

		$this->assertSame(expected: ScanReader::TEXT, actual: $result['state']);
		$this->assertSame(expected: [], actual: $this->ocr->asked);
	}//end testWithoutTheParserAPdfWithExtractedTextSkipsOcr()

	/**
	 * Without the parser, a PDF without extracted text is read by OCR.
	 *
	 * @return void
	 */
	public function testWithoutTheParserAPdfWithoutExtractedTextIsReadByOcr(): void {
		$this->extraction->extracted = " \n";

		$result = $this->reader(pages: null)->read(file: $this->file(mimeType: 'application/pdf'));

		$this->assertSame(expected: ScanReader::READ, actual: $result['state']);
	}//end testWithoutTheParserAPdfWithoutExtractedTextIsReadByOcr()

	/**
	 * An office file carries its own text.
	 *
	 * @return void
	 */
	public function testAnOfficeFileHasItsOwnText(): void {
		$result = $this->reader()->read(file: $this->file(mimeType: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'));

		$this->assertSame(expected: ScanReader::TEXT, actual: $result['state']);
		$this->assertSame(expected: [], actual: $this->ocr->asked);
	}//end testAnOfficeFileHasItsOwnText()

	/**
	 * The unsubclassed reader finds no text layer in a PDF that has no readable pages.
	 *
	 * @return void
	 */
	public function testTheRealParserPathReadsAnUnparseablePdfAsAScan(): void {
		$reader = new ScanReader(
			container: $this->container(),
			l10n: $this->l10n(),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);

		// Without OpenRegister's parser loaded this reads the extracted text; with it, '%PDF-1.4' has no pages.
		$this->assertFalse(condition: $reader->hasTextLayer(file: $this->file(mimeType: 'application/pdf')));
	}//end testTheRealParserPathReadsAnUnparseablePdfAsAScan()

	/**
	 * The filinq OCR contract this side relies on: processFile(int): array, and
	 * the keys ocrProcessed, text, confidence, and per word text, page and box
	 * {x, y, w, h}. filinq pins the same shape in
	 * tests/unit/Service/Ocr/OcrServiceWordsTest.php.
	 *
	 * @return void
	 */
	public function testTheFilinqOcrContract(): void {
		$method = new \ReflectionMethod(objectOrMethod: ScanFakeOcrService::class, method: 'processFile');
		$this->assertSame(expected: 'int', actual: (string)$method->getParameters()[0]->getType());
		$this->assertSame(expected: 'array', actual: (string)$method->getReturnType());
		$this->assertSame(expected: 'OCA\\Filinq\\Service\\OcrService', actual: ScanReader::OCR_SERVICE);

		$result = $this->reader()->read(file: $this->file(mimeType: 'image/png', id: 77));

		$this->assertSame(expected: [77], actual: $this->ocr->asked);
		$word = $this->extraction->provided[0]->words[0];
		$this->assertSame(expected: ['text', 'page', 'box'], actual: array_keys($word));
		$this->assertSame(expected: ['x', 'y', 'w', 'h'], actual: array_keys($word['box']));
		$this->assertSame(expected: 91.5, actual: $result['ocr']['confidence']);
	}//end testTheFilinqOcrContract()

	/**
	 * Without the parser, extracted text that cannot be read counts as none, and is logged.
	 *
	 * @return void
	 */
	public function testUnreadableExtractedTextCountsAsNoTextLayer(): void {
		$this->overrides[ScanReader::TEXT_EXTRACTION] = new \RuntimeException(message: 'index offline');
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('[ScanReader] extracted text unreadable for file 31: RuntimeException');
		$reader = new PagedScanReader(container: $this->container(), l10n: $this->l10n(), logger: $logger);

		$this->assertFalse(condition: $reader->hasTextLayer(file: $this->file(mimeType: 'application/pdf')));
	}//end testUnreadableExtractedTextCountsAsNoTextLayer()

	/**
	 * Without an app manager the OCR service lookup decides, and a scan is still read.
	 *
	 * @return void
	 */
	public function testWithoutAnAppManagerTheOcrServiceStillReadsAScan(): void {
		$this->overrides[IAppManager::class] = new \RuntimeException(message: 'no app manager');

		$result = $this->reader()->read(file: $this->file(mimeType: 'image/png', id: 12));

		$this->assertSame(expected: ScanReader::READ, actual: $result['state']);
		$this->assertSame(expected: [12], actual: $this->ocr->asked);
	}//end testWithoutAnAppManagerTheOcrServiceStillReadsAScan()

	/**
	 * A registered OCR service without processFile() is no OCR at all.
	 *
	 * @return void
	 */
	public function testAnOcrServiceWithoutProcessFileBlocksAScan(): void {
		$this->overrides[ScanReader::OCR_SERVICE] = new \stdClass();

		$result = $this->reader()->read(file: $this->file(mimeType: 'image/png'));

		$this->assertSame(expected: ScanReader::BLOCKED, actual: $result['state']);
		$this->assertSame(expected: 'This document is a scan and no OCR is available, so it cannot be redacted.', actual: $result['reason']);
	}//end testAnOcrServiceWithoutProcessFileBlocksAScan()

	/**
	 * With OpenRegister's parser loaded the text of each page is read; a parser
	 * failure reads as no pages and is logged. Runs in its own process because it
	 * defines the parser class.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function testTheLoadedParserReadsEveryPagesText(): void {
		eval(
			'namespace Smalot\\PdfParser; class Parser {
				public function parseContent(string $content): object {
					if ($content === "broken") { throw new \\RuntimeException("bad xref"); }
					$page = static fn (string $text): object => new class($text) {
						public function __construct(private string $text) {}
						public function getText(): string { return $this->text; }
					};
					return new class([$page("Pagina een"), $page("")]) {
						public function __construct(private array $pages) {}
						public function getPages(): array { return $this->pages; }
					};
				}
			}'
		);
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('[ScanReader] PDF pages unreadable for file 9: RuntimeException');
		$reader = new ScanReader(container: $this->container(), l10n: $this->l10n(), logger: $logger);

		$this->assertSame(expected: ['Pagina een', ''], actual: $reader->pdfPageTexts(file: $this->file(mimeType: 'application/pdf')));
		$this->assertFalse(condition: $reader->hasTextLayer(file: $this->file(mimeType: 'application/pdf')));

		$broken = $this->createMock(originalClassName: File::class);
		$broken->method('getId')->willReturn(9);
		$broken->method('getContent')->willReturn('broken');
		$this->assertSame(expected: [], actual: $reader->pdfPageTexts(file: $broken));
	}//end testTheLoadedParserReadsEveryPagesText()

	/**
	 * Every page must carry text; a PDF without pages has none.
	 *
	 * @return void
	 */
	public function testEveryPageHasText(): void {
		$this->assertTrue(condition: ScanReader::everyPageHasText(pages: ['a', 'b']));
		$this->assertFalse(condition: ScanReader::everyPageHasText(pages: ['a', '']));
		$this->assertFalse(condition: ScanReader::everyPageHasText(pages: []));
	}//end testEveryPageHasText()
}//end class
