<?php

/**
 * Unit tests for RedactedTextLayer.
 *
 * The doubles mirror the real signatures: filinq
 * `OCA\Filinq\Service\OcrService::addTextLayer(int $fileId): array{fileId, pages, pagesWithText}`
 * (filinq tests/unit/Service/Ocr/OcrServiceWordsTest.php), and OpenRegister
 * `RedactionIrreversibilityVerifier::verify(string $bytes, array $redactedValues, string $outputMode): array`
 * and `RedactionVerdictStore::record(int $fileId, array $verification): bool`.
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
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
 */

declare(strict_types=1);

namespace Unit\Service\Redaction;

use OCA\OpenCatalogi\Service\Publication\RedactedValues;
use OCA\OpenCatalogi\Service\Redaction\RedactedTextLayer;
use OCA\OpenCatalogi\Service\Redaction\ScanReader;
use OCA\OpenCatalogi\Service\Disclosure\RedactionRun;
use OCP\Files\File;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Double of filinq's OcrService text layer, OpenRegister's verifier and its verdict store.
 */
class LayerFakeServices {

	/**
	 * The file ids that got a text layer.
	 *
	 * @var array<int, int>
	 */
	public array $layered = [];

	/**
	 * What addTextLayer() throws, if anything.
	 *
	 * @var \Throwable|null
	 */
	public ?\Throwable $layerThrow = null;

	/**
	 * What verify() answers.
	 *
	 * @var mixed
	 */
	public mixed $verdict = [
		'verdict' => 'clean',
		'mayBePublished' => true,
		'outputMode' => 'pdf',
		'routesChecked' => ['text', 'ocr'],
		'findings' => [],
	];

	/**
	 * The verify() calls: bytes, values, mode.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	public array $verified = [];

	public ?\Throwable $verifyThrow = null;

	public ?\Throwable $recordThrow = null;

	/**
	 * What record() answers.
	 *
	 * @var boolean
	 */
	public bool $keeps = true;

	/**
	 * The verdicts kept, by file id.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $kept = [];

	/**
	 * Mirrors filinq OcrService::addTextLayer().
	 *
	 * @param int $fileId The PDF.
	 *
	 * @return array{fileId: int, pages: int, pagesWithText: int}
	 */
	public function addTextLayer(int $fileId): array {
		if ($this->layerThrow !== null) {
			throw $this->layerThrow;
		}

		$this->layered[] = $fileId;
		return ['fileId' => $fileId, 'pages' => 3, 'pagesWithText' => 3];
	}//end addTextLayer()

	/**
	 * Mirrors OpenRegister RedactionIrreversibilityVerifier::verify().
	 *
	 * @param string $bytes The file.
	 * @param array<int, string> $redactedValues The values.
	 * @param string $outputMode The mode.
	 *
	 * @return mixed
	 */
	public function verify(string $bytes, array $redactedValues, string $outputMode): mixed {
		if ($this->verifyThrow !== null) {
			throw $this->verifyThrow;
		}

		$this->verified[] = [$bytes, $redactedValues, $outputMode];
		return $this->verdict;
	}//end verify()

	/**
	 * Mirrors OpenRegister RedactionVerdictStore::record().
	 *
	 * @param int $fileId The file.
	 * @param array<string, mixed> $verification The verdict.
	 *
	 * @return bool
	 */
	public function record(int $fileId, array $verification): bool {
		if ($this->recordThrow !== null) {
			throw $this->recordThrow;
		}

		$this->kept[$fileId] = $verification;
		return $this->keeps;
	}//end record()
}//end class

/**
 * A ScanReader whose page texts are given per file id.
 */
class LayerPagedScanReader extends ScanReader {

	/**
	 * The text per page, by file id; a missing id has no parser.
	 *
	 * @var array<int, array<int, string>>
	 */
	public array $pagesByFile = [];

	/**
	 * The given pages.
	 *
	 * @param File $file The PDF.
	 *
	 * @return array<int, string>|null
	 */
	public function pdfPageTexts(File $file): ?array {
		return ($this->pagesByFile[(int)$file->getId()] ?? null);
	}//end pdfPageTexts()
}//end class

/**
 * Tests for RedactedTextLayer.
 *
 * @covers \OCA\OpenCatalogi\Service\Redaction\RedactedTextLayer
 * @uses \OCA\OpenCatalogi\Service\Publication\RedactedValues
 * @uses \OCA\OpenCatalogi\Service\Publication\RedactionVerdict
 * @uses \OCA\OpenCatalogi\Service\Redaction\ScanReader
 */
class RedactedTextLayerTest extends TestCase {

	/**
	 * filinq's layer and OpenRegister's verifier and store.
	 *
	 * @var LayerFakeServices
	 */
	private LayerFakeServices $services;

	/**
	 * The page texts.
	 *
	 * @var LayerPagedScanReader
	 */
	private LayerPagedScanReader $pages;

	/**
	 * Fresh doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->services = new LayerFakeServices();
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($this->services);
		$this->pages = new LayerPagedScanReader(
			container: $container,
			l10n: $this->l10n(),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);
	}//end setUp()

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
	 * The layer under test.
	 *
	 * @return RedactedTextLayer
	 */
	private function layer(): RedactedTextLayer {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id): object => match ($id) {
				ScanReader::OCR_SERVICE, RedactedTextLayer::VERIFIER, RedactedTextLayer::VERDICT_STORE => $this->services,
			}
		);

		return new RedactedTextLayer(
			container: $container,
			l10n: $this->l10n(),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			pages: $this->pages
		);
	}//end layer()

	/**
	 * A file double.
	 *
	 * @param int $id The id.
	 * @param string $content The bytes.
	 * @param string $mimeType The type.
	 *
	 * @return File
	 */
	private function file(int $id, string $content, string $mimeType = 'application/pdf'): File {
		$file = $this->createMock(originalClassName: File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getMimeType')->willReturn($mimeType);
		$file->method('getContent')->willReturn($content);
		$file->method('hash')->willReturnCallback(static fn (string $type): string => hash($type, $content));
		return $file;
	}//end file()

	/**
	 * A run of a verified redaction.
	 *
	 * @param File $original The original.
	 * @param File $redacted The redacted file.
	 * @param array<string, mixed> $ocr What OCR did.
	 *
	 * @return RedactionRun
	 */
	private function redactionRun(File $original, File $redacted, array $ocr): RedactionRun {
		$run = new RedactionRun();
		$run->original = $original;
		$run->redacted = $redacted;
		$run->ocr = $ocr;
		return $run;
	}//end redactionRun()

	/**
	 * The redacted values: one name, in a PDF.
	 *
	 * @return RedactedValues
	 */
	private function redaction(): RedactedValues {
		return new RedactedValues(
			redactionLog: [['value' => 'Jan de Vries', 'grounds' => ['5.1.2e']]],
			verification: ['outputMode' => 'pdf']
		);
	}//end redaction()

	/**
	 * What OCR did on a three-page scan.
	 *
	 * @return array<string, mixed>
	 */
	private static function scanOcr(): array {
		return ['ran' => true, 'confidence' => 90.0, 'words' => 40, 'pages' => [1, 2, 3]];
	}//end scanOcr()

	/**
	 * A redacted three-page scan gets its text layer, text on all three pages, and a second clean verdict.
	 *
	 * @return void
	 */
	public function testTheRedactedScanGetsATextLayerAndASecondCleanVerdict(): void {
		$this->pages->pagesByFile[12] = ['Geachte heer', 'Uw verzoek van [X]', 'Met vriendelijke groet'];

		$outcome = $this->layer()->finish(
			run: $this->redactionRun(
				original: $this->file(id: 11, content: 'scan'),
				redacted: $this->file(id: 12, content: 'burned with layer'),
				ocr: self::scanOcr()
			),
			redaction: $this->redaction()
		);

		$this->assertSame(expected: '', actual: $outcome['refusal']);
		$this->assertSame(expected: [12], actual: $this->services->layered);
		$this->assertSame(expected: [['burned with layer', ['Jan de Vries'], 'pdf']], actual: $this->services->verified);
		$this->assertSame(expected: 'clean', actual: $outcome['text']['layerVerdict']);
		$this->assertTrue(condition: $outcome['text']['layerRequired']);
		$this->assertTrue(condition: $outcome['text']['searchable']);
		$this->assertSame(expected: 3, actual: $outcome['text']['pages']);
		$this->assertSame(expected: [], actual: $outcome['text']['missingPages']);
		$this->assertSame(expected: hash('sha256', 'burned with layer'), actual: $outcome['hash']);
		$this->assertSame(expected: 'clean', actual: $this->services->kept[12]['verdict']);
	}//end testTheRedactedScanGetsATextLayerAndASecondCleanVerdict()

	/**
	 * A second verdict that is not clean refuses, and only its routes and counts are kept.
	 *
	 * @return void
	 */
	public function testALeakingSecondVerdictRefuses(): void {
		$this->services->verdict = [
			'verdict' => 'leaking',
			'mayBePublished' => false,
			'outputMode' => 'pdf',
			'routesChecked' => ['ocr'],
			'findings' => [['route' => 'ocr', 'count' => 1, 'description' => 'Jan de Vries']],
		];

		$outcome = $this->layer()->finish(
			run: $this->redactionRun(
				original: $this->file(id: 11, content: 'scan'),
				redacted: $this->file(id: 12, content: 'layer'),
				ocr: self::scanOcr()
			),
			redaction: $this->redaction()
		);

		$this->assertStringContainsString(needle: 'scan with its text layer', haystack: $outcome['refusal']);
		$this->assertSame(expected: 'leaking', actual: $outcome['text']['layerVerdict']);
		$this->assertStringNotContainsString(needle: 'Jan', haystack: json_encode($outcome['text']));
		$this->assertSame(expected: [], actual: $this->services->kept);
		$this->assertSame(expected: '', actual: $outcome['hash']);
	}//end testALeakingSecondVerdictRefuses()

	/**
	 * No verifier answer is unverifiable, which refuses.
	 *
	 * @return void
	 */
	public function testAMissingSecondVerdictRefuses(): void {
		$this->services->verdict = null;

		$outcome = $this->layer()->finish(
			run: $this->redactionRun(
				original: $this->file(id: 11, content: 'scan'),
				redacted: $this->file(id: 12, content: 'layer'),
				ocr: self::scanOcr()
			),
			redaction: $this->redaction()
		);

		$this->assertSame(expected: 'unverifiable', actual: $outcome['text']['layerVerdict']);
		$this->assertNotSame(expected: '', actual: $outcome['refusal']);
	}//end testAMissingSecondVerdictRefuses()

	/**
	 * A layer filinq cannot write refuses, and nothing is verified.
	 *
	 * @return void
	 */
	public function testALayerThatCannotBeWrittenRefuses(): void {
		$this->services->layerThrow = new \RuntimeException(message: 'Tesseract is not installed.');

		$outcome = $this->layer()->finish(
			run: $this->redactionRun(
				original: $this->file(id: 11, content: 'scan'),
				redacted: $this->file(id: 12, content: 'burned'),
				ocr: self::scanOcr()
			),
			redaction: $this->redaction()
		);

		$this->assertSame(expected: 'The searchable text layer could not be added to the redacted scan.', actual: $outcome['refusal']);
		$this->assertSame(expected: [], actual: $this->services->verified);
	}//end testALayerThatCannotBeWrittenRefuses()

	/**
	 * A redacted scan with text on one of three pages is refused, naming the pages.
	 *
	 * @return void
	 */
	public function testPagesWithoutTextAreNamed(): void {
		$this->pages->pagesByFile[12] = ['Geachte heer', '', ' '];

		$outcome = $this->layer()->finish(
			run: $this->redactionRun(
				original: $this->file(id: 11, content: 'scan'),
				redacted: $this->file(id: 12, content: 'layer'),
				ocr: self::scanOcr()
			),
			redaction: $this->redaction()
		);

		$this->assertSame(expected: 'No searchable text on pages 2, 3.', actual: $outcome['refusal']);
		$this->assertSame(expected: [2, 3], actual: $outcome['text']['missingPages']);
		$this->assertFalse(condition: $outcome['text']['searchable']);
	}//end testPagesWithoutTextAreNamed()

	/**
	 * A born-digital PDF needs no layer, and keeps text on every page that had it.
	 *
	 * @return void
	 */
	public function testABornDigitalPdfKeepsTextWhereItHadText(): void {
		$this->pages->pagesByFile[11] = ['Geachte heer Jan de Vries', '', 'Groet'];
		$this->pages->pagesByFile[12] = ['Geachte heer [X]', '', 'Groet'];

		$outcome = $this->layer()->finish(
			run: $this->redactionRun(
				original: $this->file(id: 11, content: 'origineel'),
				redacted: $this->file(id: 12, content: 'gelakt'),
				ocr: ScanReader::noOcr()
			),
			redaction: $this->redaction()
		);

		$this->assertSame(expected: '', actual: $outcome['refusal']);
		$this->assertSame(expected: [], actual: $this->services->layered);
		$this->assertFalse(condition: $outcome['text']['layerRequired']);
		$this->assertTrue(condition: $outcome['text']['searchable']);
		$this->assertSame(expected: hash('sha256', 'gelakt'), actual: $outcome['hash']);
	}//end testABornDigitalPdfKeepsTextWhereItHadText()

	/**
	 * A born-digital PDF whose page lost its text is refused.
	 *
	 * @return void
	 */
	public function testABornDigitalPdfThatLostItsTextIsRefused(): void {
		$this->pages->pagesByFile[11] = ['Geachte heer', 'Groet'];
		$this->pages->pagesByFile[12] = ['Geachte heer', ''];

		$outcome = $this->layer()->finish(
			run: $this->redactionRun(
				original: $this->file(id: 11, content: 'origineel'),
				redacted: $this->file(id: 12, content: 'gelakt'),
				ocr: ScanReader::noOcr()
			),
			redaction: $this->redaction()
		);

		$this->assertSame(expected: 'No searchable text on pages 2.', actual: $outcome['refusal']);
	}//end testABornDigitalPdfThatLostItsTextIsRefused()

	/**
	 * A redacted PDF without any text, from an original without any, is refused.
	 *
	 * @return void
	 */
	public function testAPdfWithoutAnyTextIsRefused(): void {
		$this->pages->pagesByFile[11] = [];
		$this->pages->pagesByFile[12] = [];

		$outcome = $this->layer()->finish(
			run: $this->redactionRun(
				original: $this->file(id: 11, content: 'origineel'),
				redacted: $this->file(id: 12, content: 'gelakt'),
				ocr: ScanReader::noOcr()
			),
			redaction: $this->redaction()
		);

		$this->assertSame(expected: 'The redacted file has no searchable text.', actual: $outcome['refusal']);
	}//end testAPdfWithoutAnyTextIsRefused()

	/**
	 * Text that cannot be read page by page refuses.
	 *
	 * @return void
	 */
	public function testTextThatCannotBeCheckedRefuses(): void {
		$outcome = $this->layer()->finish(
			run: $this->redactionRun(
				original: $this->file(id: 11, content: 'origineel'),
				redacted: $this->file(id: 12, content: 'gelakt'),
				ocr: ScanReader::noOcr()
			),
			redaction: $this->redaction()
		);

		$this->assertSame(expected: 'The text of the redacted file cannot be checked page by page.', actual: $outcome['refusal']);
		$this->assertFalse(condition: $outcome['text']['searchable']);
	}//end testTextThatCannotBeCheckedRefuses()

	/**
	 * An office file keeps its own text.
	 *
	 * @return void
	 */
	public function testAnOfficeFileKeepsItsOwnText(): void {
		$docx = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

		$outcome = $this->layer()->finish(
			run: $this->redactionRun(
				original: $this->file(id: 11, content: 'origineel', mimeType: $docx),
				redacted: $this->file(id: 12, content: 'gelakt', mimeType: $docx),
				ocr: ScanReader::noOcr()
			),
			redaction: $this->redaction()
		);

		$this->assertSame(expected: '', actual: $outcome['refusal']);
		$this->assertTrue(condition: $outcome['text']['searchable']);
	}//end testAnOfficeFileKeepsItsOwnText()

	/**
	 * A second verdict the store does not keep is logged; the layer still passes, and OpenRegister's publish decides.
	 *
	 * @return void
	 */
	public function testAVerdictThatIsNotKeptIsLogged(): void {
		$this->services->keeps = false;
		$this->pages->pagesByFile[12] = ['a', 'b', 'c'];

		$outcome = $this->layer()->finish(
			run: $this->redactionRun(
				original: $this->file(id: 11, content: 'scan'),
				redacted: $this->file(id: 12, content: 'layer'),
				ocr: self::scanOcr()
			),
			redaction: $this->redaction()
		);

		$this->assertSame(expected: '', actual: $outcome['refusal']);
		$this->assertArrayHasKey(key: 12, array: $this->services->kept);
	}//end testAVerdictThatIsNotKeptIsLogged()

	/**
	 * The filinq text-layer contract this side relies on: addTextLayer(int): array,
	 * called once with the redacted file's id; filinq pins the answer
	 * {fileId, pages, pagesWithText} in tests/unit/Service/Ocr/OcrServiceWordsTest.php.
	 *
	 * @return void
	 */
	public function testTheFilinqTextLayerContract(): void {
		$method = new \ReflectionMethod(objectOrMethod: LayerFakeServices::class, method: RedactedTextLayer::TEXT_LAYER_METHOD);
		$this->assertSame(expected: 'int', actual: (string)$method->getParameters()[0]->getType());
		$this->assertSame(expected: 'array', actual: (string)$method->getReturnType());
		$this->pages->pagesByFile[42] = ['a', 'b', 'c'];

		$this->layer()->finish(
			run: $this->redactionRun(
				original: $this->file(id: 41, content: 'scan'),
				redacted: $this->file(id: 42, content: 'layer'),
				ocr: self::scanOcr()
			),
			redaction: $this->redaction()
		);

		$this->assertSame(expected: [42], actual: $this->services->layered);
	}//end testTheFilinqTextLayerContract()

	/**
	 * A run without its redacted file is refused.
	 *
	 * @return void
	 */
	public function testARunWithoutTheRedactedFileIsRefused(): void {
		$run = $this->redactionRun(original: $this->file(id: 11, content: 'scan'), redacted: $this->file(id: 12, content: 'x'), ocr: self::scanOcr());
		$run->redacted = null;

		$outcome = $this->layer()->finish(run: $run, redaction: $this->redaction());

		$this->assertSame(expected: 'The redacted file cannot be verified.', actual: $outcome['refusal']);
	}//end testARunWithoutTheRedactedFileIsRefused()

	/**
	 * The missing pages are the expected ones without text.
	 *
	 * @return void
	 */
	public function testMissingPages(): void {
		$this->assertSame(expected: [2, 4], actual: RedactedTextLayer::missingPages(expected: [1, 2, 4], after: ['a', '', 'c']));
		$this->assertSame(expected: [], actual: RedactedTextLayer::missingPages(expected: [], after: []));
	}//end testMissingPages()

	/**
	 * A redaction without an output mode is verified again as a PDF: the layer is only written onto one.
	 *
	 * @return void
	 */
	public function testAnUnknownOutputModeIsVerifiedAsAPdf(): void {
		$this->pages->pagesByFile[12] = ['Geachte heer', 'Uw verzoek', 'Met vriendelijke groet'];

		$outcome = $this->layer()->finish(
			run: $this->redactionRun(
				original: $this->file(id: 11, content: 'scan'),
				redacted: $this->file(id: 12, content: 'layer'),
				ocr: self::scanOcr()
			),
			redaction: new RedactedValues(redactionLog: [['value' => 'Jan de Vries']], verification: [])
		);

		$this->assertSame(expected: [['layer', ['Jan de Vries'], 'pdf']], actual: $this->services->verified);
		$this->assertSame(expected: 'clean', actual: $outcome['text']['layerVerdict']);
	}//end testAnUnknownOutputModeIsVerifiedAsAPdf()

	/**
	 * A second verification that throws leaves the scan unverifiable and refused.
	 *
	 * @return void
	 */
	public function testASecondVerificationThatFailsRefuses(): void {
		$this->services->verifyThrow = new \RuntimeException(message: 'Jan de Vries not found');

		$outcome = $this->layer()->finish(
			run: $this->redactionRun(
				original: $this->file(id: 11, content: 'scan'),
				redacted: $this->file(id: 12, content: 'layer'),
				ocr: self::scanOcr()
			),
			redaction: $this->redaction()
		);

		$this->assertSame(expected: 'unverifiable', actual: $outcome['text']['layerVerdict']);
		$this->assertNotSame(expected: '', actual: $outcome['refusal']);
		$this->assertSame(expected: [], actual: $this->services->kept);
	}//end testASecondVerificationThatFailsRefuses()

	/**
	 * A clean verdict that cannot be kept is logged; the scan still passes here.
	 *
	 * @return void
	 */
	public function testAVerdictThatCannotBeKeptIsLoggedAndTheScanPasses(): void {
		$this->pages->pagesByFile[12] = ['Geachte heer', 'Uw verzoek', 'Met vriendelijke groet'];
		$this->services->recordThrow = new \RuntimeException(message: 'database gone');
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('[RedactedTextLayer] the second verdict of file 12 was not kept: RuntimeException');
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($this->services);
		$layer = new RedactedTextLayer(container: $container, l10n: $this->l10n(), logger: $logger, pages: $this->pages);

		$outcome = $layer->finish(
			run: $this->redactionRun(
				original: $this->file(id: 11, content: 'scan'),
				redacted: $this->file(id: 12, content: 'layer'),
				ocr: self::scanOcr()
			),
			redaction: $this->redaction()
		);

		$this->assertSame(expected: '', actual: $outcome['refusal']);
		$this->assertSame(expected: [], actual: $this->services->kept);
	}//end testAVerdictThatCannotBeKeptIsLoggedAndTheScanPasses()

	/**
	 * Final bytes that cannot be hashed give an empty hash.
	 *
	 * @return void
	 */
	public function testAnUnhashableFileHasAnEmptyHash(): void {
		$this->pages->pagesByFile[12] = ['Geachte heer', 'Uw verzoek', 'Met vriendelijke groet'];
		$redacted = $this->createMock(originalClassName: File::class);
		$redacted->method('getId')->willReturn(12);
		$redacted->method('getMimeType')->willReturn('application/pdf');
		$redacted->method('getContent')->willReturn('layer');
		$redacted->method('hash')->willThrowException(new \OCP\Files\NotFoundException('gone'));

		$outcome = $this->layer()->finish(
			run: $this->redactionRun(original: $this->file(id: 11, content: 'scan'), redacted: $redacted, ocr: self::scanOcr()),
			redaction: $this->redaction()
		);

		$this->assertSame(expected: '', actual: $outcome['hash']);
		$this->assertSame(expected: '', actual: $outcome['refusal']);
	}//end testAnUnhashableFileHasAnEmptyHash()
}//end class
