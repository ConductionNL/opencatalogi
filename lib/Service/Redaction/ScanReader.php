<?php

/**
 * OpenCatalogi Scan Reader.
 *
 * Before OpenRegister detects what to redact in a document,
 * a document without a text layer (a scanned letter, a fax, a photo of a memo)
 * is read by filinq's OCR, and its words with their positions are handed to
 * OpenRegister as the file's text, so detection sees the scan's words and
 * knows where they are on the page. OpenCatalogi runs no OCR itself: filinq
 * owns it (ADR-022), OpenRegister owns detection and burning.
 *
 * Fail closed. A scan that cannot be read with word positions is blocked with
 * the reason; it is never redacted blind.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Redaction
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @version GIT: <git_id>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Redaction;

use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\IL10N;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads a scanned document through filinq's OCR before it is redacted.
 *
 * @phpstan-type OcrRecord array{ran: bool, confidence: float, words: int, pages: list<int>}
 * @phpstan-type ScanRead array{state: string, reason: string, ocr: OcrRecord}
 *
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
 */
class ScanReader {

	/**
	 * The document has a text layer; detection reads it as it is.
	 */
	public const TEXT = 'text';

	/**
	 * The document is a scan, OCR read it and its words reached OpenRegister.
	 */
	public const READ = 'read';

	/**
	 * The document is a scan that cannot be read with word positions.
	 */
	public const BLOCKED = 'blocked';

	/**
	 * The app that owns OCR (ADR-022), as its appinfo/info.xml names it.
	 */
	public const OCR_APP = 'filinq';

	/**
	 * filinq's OCR service, named as a string so OpenCatalogi does not depend on filinq.
	 * Its `processFile(int $fileId): array{text, confidence, ocrProcessed, words?}` is the contract read here.
	 */
	public const OCR_SERVICE = 'OCA\\Filinq\\Service\\OcrService';

	/**
	 * OpenRegister's text extraction service, which indexes the OCR text and runs detection.
	 */
	public const TEXT_EXTRACTION = 'OCA\\OpenRegister\\Files\\Service\\TextExtractionService';

	/**
	 * OpenRegister's request to index text a caller extracted, with the OCR word positions.
	 */
	public const PROVIDED_TEXT = 'OCA\\OpenRegister\\Files\\Service\\ProvidedTextRequest';

	/**
	 * The PDF parser OpenRegister ships, used to see whether every page carries text.
	 */
	public const PDF_PARSER = 'Smalot\\PdfParser\\Parser';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves filinq's OCR, OpenRegister's extraction and the app manager.
	 * @param IL10N $l10n The officer-facing reasons.
	 * @param LoggerInterface $logger Failure diagnostics (never the document text).
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Read a document before detection: leave a document with a text layer as
	 * it is, and have filinq OCR a scan and OpenRegister index its words.
	 *
	 * @param File $file The original document.
	 *
	 * @return ScanRead The state (TEXT, READ or BLOCKED), the reason when blocked, and what OCR did.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
	 */
	public function read(File $file): array {
		if ($this->hasTextLayer(file: $file) === true) {
			return self::outcome(state: self::TEXT, reason: '', ocr: self::noOcr());
		}

		$ocr = $this->ocrService();
		if ($ocr === null) {
			return $this->blocked(reason: $this->l10n->t('This document is a scan and no OCR is available, so it cannot be redacted.'));
		}

		return $this->readWith(ocr: $ocr, fileId: (int)$file->getId());
	}//end read()

	/**
	 * Whether a document carries its own text: a PDF with text on every page,
	 * or any type that is neither a PDF nor an image (an office or text file).
	 * An image never has one.
	 *
	 * @param File $file The document.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
	 */
	public function hasTextLayer(File $file): bool {
		$mimeType = strtolower((string)$file->getMimeType());
		if (str_starts_with($mimeType, 'image/') === true) {
			return false;
		}

		if ($mimeType !== 'application/pdf') {
			return true;
		}

		$pages = $this->pdfPageTexts(file: $file);
		if ($pages === null) {
			return $this->hasExtractedText(fileId: (int)$file->getId());
		}

		return self::everyPageHasText(pages: $pages);
	}//end hasTextLayer()

	/**
	 * Whether a PDF's pages all carry text. A PDF without pages has none.
	 *
	 * @param array<int, string> $pages The text per page.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
	 */
	public static function everyPageHasText(array $pages): bool {
		if ($pages === []) {
			return false;
		}

		foreach ($pages as $text) {
			if (trim($text) === '') {
				return false;
			}
		}

		return true;
	}//end everyPageHasText()

	/**
	 * The text of each page of a PDF, through the parser OpenRegister ships;
	 * null when the parser is not loaded. A PDF the parser cannot read counts
	 * as having no text, so it is sent to OCR rather than redacted blind.
	 *
	 * @param File $file The PDF.
	 *
	 * @return array<int, string>|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
	 */
	public function pdfPageTexts(File $file): ?array {
		$parserClass = self::PDF_PARSER;
		if (class_exists($parserClass) === false) {
			return null;
		}

		try {
			return $this->parsedPages(parserClass: $parserClass, content: (string)$file->getContent());
		} catch (Throwable $e) {
			$this->logger->warning('[ScanReader] PDF pages unreadable for file ' . $file->getId() . ': ' . get_class($e));
			return [];
		}
	}//end pdfPageTexts()

	/**
	 * The text of each page of a PDF, read with the parser class.
	 *
	 * @param string $parserClass The PDF parser class.
	 * @param string $content     The PDF bytes.
	 *
	 * @return array<int, string>
	 */
	private function parsedPages(string $parserClass, string $content): array {
		$texts = [];
		foreach ((new $parserClass())->parseContent($content)->getPages() as $page) {
			$texts[] = (string)$page->getText();
		}

		return $texts;
	}//end parsedPages()

	/**
	 * Whether OpenRegister extracted text from the file, when the PDF parser
	 * is not available to look per page.
	 *
	 * @param int $fileId The file.
	 *
	 * @return bool
	 */
	private function hasExtractedText(int $fileId): bool {
		try {
			$text = $this->container->get(self::TEXT_EXTRACTION)->getExtractedText($fileId);
		} catch (Throwable $e) {
			$this->logger->warning('[ScanReader] extracted text unreadable for file ' . $fileId . ': ' . get_class($e));
			return false;
		}

		return is_string($text) === true && trim($text) !== '';
	}//end hasExtractedText()

	/**
	 * Whether the app manager says filinq is not installed. Without an app
	 * manager the OCR service lookup decides.
	 *
	 * @return bool
	 */
	private function filinqMissing(): bool {
		try {
			$apps = $this->container->get(IAppManager::class);
		} catch (Throwable) {
			return false;
		}

		return ($apps instanceof IAppManager) === true && $apps->isInstalled(self::OCR_APP) === false;
	}//end filinqMissing()

	/**
	 * filinq's OCR service, or null when filinq is not installed or does not provide it.
	 *
	 * @return object|null
	 */
	private function ocrService(): ?object {
		if ($this->filinqMissing() === true) {
			return null;
		}

		return $this->providedOcrService();
	}//end ocrService()

	/**
	 * The OCR service the container provides, or null when it cannot be had or cannot process a file.
	 *
	 * @return object|null
	 */
	private function providedOcrService(): ?object {
		try {
			$service = $this->container->get(self::OCR_SERVICE);
		} catch (Throwable $e) {
			$this->logger->info('[ScanReader] filinq OCR unavailable: ' . get_class($e));
			return null;
		}

		if (is_object($service) === false || method_exists($service, 'processFile') === false) {
			return null;
		}

		return $service;
	}//end providedOcrService()

	/**
	 * OCR the scan with filinq and index its words in OpenRegister.
	 *
	 * @param object $ocr filinq's OcrService.
	 * @param int $fileId The scan.
	 *
	 * @return ScanRead
	 */
	private function readWith(object $ocr, int $fileId): array {
		try {
			$answer = $ocr->processFile($fileId);
		} catch (Throwable $e) {
			$this->logger->warning('[ScanReader] OCR failed for file ' . $fileId . ': ' . get_class($e));
			return $this->blocked(reason: $this->l10n->t('OCR of this scan failed, so it cannot be redacted.'));
		}

		if (is_array($answer) === false || ($answer['ocrProcessed'] ?? false) !== true) {
			return $this->blocked(reason: $this->l10n->t('OCR found no text in this scan, so it cannot be redacted.'));
		}

		return $this->readAnswer(answer: $answer, fileId: $fileId);
	}//end readWith()

	/**
	 * Index the words OCR found in a scan, blocked when it returned no word positions.
	 *
	 * @param array<string, mixed> $answer filinq's answer, with its words.
	 * @param int                  $fileId The scan.
	 *
	 * @return ScanRead
	 */
	private function readAnswer(array $answer, int $fileId): array {
		$words = ($answer['words'] ?? null);
		$record = [
			'ran' => true,
			'confidence' => (float)($answer['confidence'] ?? 0.0),
			'words' => 0,
			'pages' => [],
		];
		if (is_array($words) === false || $words === []) {
			return $this->blocked(reason: $this->l10n->t('OCR returned no word positions for this scan, so it cannot be redacted.'), ocr: $record);
		}

		$record['words'] = count($words);
		$record['pages'] = self::wordPages(words: $words);

		return $this->index(reading: ['fileId' => $fileId, 'text' => (string)($answer['text'] ?? ''), 'words' => array_values($words)], ocr: $record);
	}//end readAnswer()

	/**
	 * The pages OCR found words on, one-based and in order: the pages a
	 * redacted scan must still carry text on.
	 *
	 * @param array<mixed> $words The OCR words, each with its `page`.
	 *
	 * @return list<int>
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
	 */
	public static function wordPages(array $words): array {
		$pages = [];
		foreach ($words as $word) {
			$page = 0;
			if (is_array($word) === true) {
				$page = (int)($word['page'] ?? 0);
			}

			if ($page > 0) {
				$pages[$page] = $page;
			}
		}

		ksort($pages);

		return array_values($pages);
	}//end wordPages()

	/**
	 * Hand the OCR text and word positions to OpenRegister, which indexes them
	 * as the file's text and runs detection on them.
	 *
	 * @param array{fileId: int, text: string, words: array<int, mixed>} $reading The scan, its OCR text, and the OCR
	 *                                                                         words with their page and box.
	 * @param OcrRecord                                                  $ocr     What OCR did.
	 *
	 * @return ScanRead
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function index(array $reading, array $ocr): array {
		$requestClass = self::PROVIDED_TEXT;
		if (class_exists($requestClass) === false) {
			return $this->cannotTakeWords(ocr: $ocr);
		}

		try {
			$this->container->get(self::TEXT_EXTRACTION)->extractFromProvidedText(
				new $requestClass(fileId: $reading['fileId'], text: $reading['text'], entityTypes: null, method: 'ocr', words: $reading['words'])
			);
		} catch (Throwable $e) {
			$this->logger->warning('[ScanReader] OpenRegister could not index the OCR text of file ' . $reading['fileId'] . ': ' . get_class($e));
			return $this->cannotTakeWords(ocr: $ocr);
		}

		return self::outcome(state: self::READ, reason: '', ocr: $ocr);
	}//end index()

	/**
	 * The blocked read for a scan OpenRegister cannot take the OCR words of.
	 *
	 * @param OcrRecord $ocr What OCR did.
	 *
	 * @return ScanRead
	 */
	private function cannotTakeWords(array $ocr): array {
		return $this->blocked(reason: $this->l10n->t('OpenRegister cannot take the words of this scan, so it cannot be redacted.'), ocr: $ocr);
	}//end cannotTakeWords()

	/**
	 * A blocked read with its reason.
	 *
	 * @param string $reason Why the scan cannot be redacted.
	 * @param OcrRecord|null $ocr What OCR did, when it ran.
	 *
	 * @return ScanRead
	 */
	private function blocked(string $reason, ?array $ocr = null): array {
		return self::outcome(state: self::BLOCKED, reason: $reason, ocr: ($ocr ?? self::noOcr()));
	}//end blocked()

	/**
	 * The record of an OCR that did not run.
	 *
	 * @return OcrRecord
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
	 */
	public static function noOcr(): array {
		return ['ran' => false, 'confidence' => 0.0, 'words' => 0, 'pages' => []];
	}//end noOcr()

	/**
	 * A read's outcome.
	 *
	 * @param string $state TEXT, READ or BLOCKED.
	 * @param string $reason Why, when blocked.
	 * @param OcrRecord $ocr What OCR did.
	 *
	 * @return ScanRead
	 */
	private static function outcome(string $state, string $reason, array $ocr): array {
		return ['state' => $state, 'reason' => $reason, 'ocr' => $ocr];
	}//end outcome()
}//end class
