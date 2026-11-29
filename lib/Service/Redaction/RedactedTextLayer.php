<?php

/**
 * OpenCatalogi Redacted Text Layer.
 *
 * A redacted file must stay searchable. After a verified redaction, a scan
 * gets an invisible OCR text layer from filinq on its burned pages, and
 * OpenRegister's verifier runs again on those final bytes, because the layer
 * changed them. Every redacted PDF, scanned or born-digital, then passes a
 * text check: text on every page that had text or OCR words before.
 *
 * Fail closed. A layer that cannot be added, a second verdict that is not
 * clean, a page that lost its text, or text that cannot be checked refuses
 * the redaction with the reason.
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
 * @spec openspec/changes/woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Redaction;

use OCA\OpenCatalogi\Service\Publication\RedactedValues;
use OCA\OpenCatalogi\Service\Publication\RedactionVerdict;
use OCP\Files\File;
use OCP\IL10N;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Adds the text layer to a redacted scan, verifies it again, and checks the text.
 *
 * @phpstan-type TextRecord array{
 *     searchable: bool,
 *     pages: int,
 *     missingPages: list<int>,
 *     layerRequired: bool,
 *     layerVerdict: string,
 *     layerVerification: array<string, mixed>
 * }
 * @phpstan-type LayerOutcome array{text: TextRecord, hash: string, refusal: string}
 *
 * @spec openspec/changes/woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
 */
class RedactedTextLayer {

	/**
	 * OpenRegister's irreversibility verifier (REQ-RRS-001):
	 * `verify(string $bytes, array $redactedValues, string $outputMode): array`.
	 */
	public const VERIFIER = 'OCA\\OpenRegister\\Service\\Anonymisation\\RedactionIrreversibilityVerifier';

	/**
	 * Where OpenRegister keeps a copy's verdict: `record(int $fileId, array $verification): bool`.
	 */
	public const VERDICT_STORE = 'OCA\\OpenRegister\\Service\\Anonymisation\\RedactionVerdictStore';

	/**
	 * filinq's method that writes an invisible OCR text layer onto a PDF in place:
	 * `addTextLayer(int $fileId): array{fileId: int, pages: int, pagesWithText: int}`.
	 */
	public const TEXT_LAYER_METHOD = 'addTextLayer';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves filinq's OCR and OpenRegister's verifier and verdict store.
	 * @param IL10N $l10n The officer-facing reasons.
	 * @param LoggerInterface $logger Failure diagnostics (never the document text).
	 * @param ScanReader $pages Reads the text per PDF page.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
		private readonly ScanReader $pages,
	) {

	}//end __construct()

	/**
	 * Finish a verified redaction: the text layer and second verdict for a
	 * scan, then the text check.
	 *
	 * @param File $original The original document.
	 * @param File $redacted The verified redacted file.
	 * @param array<string, mixed> $ocr What OCR did before detection (`ran`, `pages`).
	 * @param RedactedValues $redaction The redacted values, for the second verdict.
	 *
	 * @return LayerOutcome The text record, the hash of the final bytes, and the refusal ('' when none).
	 *
	 * @spec openspec/changes/woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
	 */
	public function finish(File $original, File $redacted, array $ocr, RedactedValues $redaction): array {
		$text = self::record(layerRequired: (($ocr['ran'] ?? false) === true));
		if ($text['layerRequired'] === true) {
			$refusal = $this->addLayer(redacted: $redacted, redaction: $redaction, text: $text);
			if ($refusal !== '') {
				return ['text' => $text, 'hash' => '', 'refusal' => $refusal];
			}
		}

		$refusal = $this->checkText(original: $original, redacted: $redacted, ocr: $ocr, text: $text);

		return ['text' => $text, 'hash' => $this->hashOf(file: $redacted), 'refusal' => $refusal];
	}//end finish()

	/**
	 * Have filinq write the layer onto the redacted scan, then verify the
	 * final bytes again and keep that verdict where OpenRegister's publish reads it.
	 *
	 * @param File $redacted The redacted scan.
	 * @param RedactedValues $redaction The redacted values.
	 * @param TextRecord $text The record, given its second verdict.
	 *
	 * @return string The refusal, or '' when the layer is in and verified clean.
	 */
	private function addLayer(File $redacted, RedactedValues $redaction, array &$text): string {
		$fileId = (int)$redacted->getId();
		try {
			$this->container->get(ScanReader::OCR_SERVICE)->{self::TEXT_LAYER_METHOD}($fileId);
		} catch (\Throwable $e) {
			$this->logger->warning('[RedactedTextLayer] no text layer on file ' . $fileId . ': ' . get_class($e));
			return $this->l10n->t('The searchable text layer could not be added to the redacted scan.');
		}

		$verdict = new RedactionVerdict(verification: $this->verifyAgain(file: $redacted, redaction: $redaction));
		$text['layerVerdict'] = $verdict->verdict();
		$text['layerVerification'] = $verdict->summary();
		if ($verdict->isClean() === false) {
			return $this->l10n->t('OpenRegister has not confirmed that the redacted values are gone from the scan with its text layer.');
		}

		$this->keep(fileId: $fileId, verification: $verdict->summary());

		return '';
	}//end addLayer()

	/**
	 * OpenRegister's verdict on the file's bytes as they are now. Without the
	 * verifier, or when it fails, the verdict is `unverifiable`.
	 *
	 * @param File $file The redacted file.
	 * @param RedactedValues $redaction The redacted values and the output mode.
	 *
	 * @return array<string, mixed>|null
	 */
	private function verifyAgain(File $file, RedactedValues $redaction): ?array {
		$mode = $redaction->outputMode();
		try {
			$bytes = (string)$file->getContent();
			$answer = $this->container->get(self::VERIFIER)->verify(
				bytes: $bytes,
				redactedValues: $redaction->values(),
				outputMode: ($mode === '' ? 'pdf' : $mode)
			);
		} catch (\Throwable $e) {
			// The class only: a message could quote a redacted value.
			$this->logger->warning('[RedactedTextLayer] the second verification failed: ' . get_class($e));
			return null;
		}

		return is_array($answer) === true ? $answer : null;
	}//end verifyAgain()

	/**
	 * Keep the second verdict on the file in OpenRegister. Best effort: one
	 * that cannot be kept is logged, and OpenRegister's publish then refuses.
	 *
	 * @param int $fileId The redacted file.
	 * @param array<string, mixed> $verification The clean verdict.
	 *
	 * @return void
	 */
	private function keep(int $fileId, array $verification): void {
		try {
			if ($this->container->get(self::VERDICT_STORE)->record(fileId: $fileId, verification: $verification) === true) {
				return;
			}
		} catch (\Throwable $e) {
			$this->logger->warning('[RedactedTextLayer] the second verdict of file ' . $fileId . ' was not kept: ' . get_class($e));
			return;
		}

		$this->logger->warning('[RedactedTextLayer] the second verdict of file ' . $fileId . ' was not kept');
	}//end keep()

	/**
	 * The text check: a redacted PDF has text on every page that had text,
	 * or OCR words, before. Another type keeps its own text.
	 *
	 * @param File $original The original document.
	 * @param File $redacted The redacted file, with its layer.
	 * @param array<string, mixed> $ocr What OCR did before detection.
	 * @param TextRecord $text The record, given the pages and the result.
	 *
	 * @return string The refusal, or '' when the text is searchable.
	 */
	private function checkText(File $original, File $redacted, array $ocr, array &$text): string {
		if (strtolower((string)$redacted->getMimeType()) !== 'application/pdf') {
			$text['searchable'] = true;
			return '';
		}

		$after = $this->pages->pdfPageTexts(file: $redacted);
		$expected = $this->expectedPages(original: $original, ocr: $ocr, layerRequired: $text['layerRequired']);
		if ($after === null || $expected === null) {
			return $this->l10n->t('The text of the redacted file cannot be checked page by page.');
		}

		$text['pages'] = count($after);
		$text['missingPages'] = self::missingPages(expected: $expected, after: $after);
		$text['searchable'] = ($text['missingPages'] === [] && $after !== []);
		if ($text['searchable'] === true) {
			return '';
		}

		if ($text['missingPages'] === []) {
			return $this->l10n->t('The redacted file has no searchable text.');
		}

		return $this->l10n->t('No searchable text on pages %s.', [implode(', ', $text['missingPages'])]);
	}//end checkText()

	/**
	 * The one-based pages that must carry text: those OCR found words on for
	 * a scan, those with text in the original otherwise; null when the
	 * original's pages cannot be read.
	 *
	 * @param File $original The original document.
	 * @param array<string, mixed> $ocr What OCR did before detection.
	 * @param bool $layerRequired Whether the document was a scan.
	 *
	 * @return list<int>|null
	 */
	private function expectedPages(File $original, array $ocr, bool $layerRequired): ?array {
		if ($layerRequired === true) {
			return array_values(array_map('intval', (array)($ocr['pages'] ?? [])));
		}

		$before = $this->pages->pdfPageTexts(file: $original);
		if ($before === null) {
			return null;
		}

		$expected = [];
		foreach (array_values($before) as $index => $pageText) {
			if (trim($pageText) !== '') {
				$expected[] = ($index + 1);
			}
		}

		return $expected;
	}//end expectedPages()

	/**
	 * The expected pages that have no text in the redacted file.
	 *
	 * @param list<int> $expected The one-based pages that must carry text.
	 * @param array<int, string> $after The redacted file's text per page.
	 *
	 * @return list<int>
	 *
	 * @spec openspec/changes/woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
	 */
	public static function missingPages(array $expected, array $after): array {
		$after = array_values($after);
		$missing = [];
		foreach ($expected as $page) {
			if (trim((string)($after[($page - 1)] ?? '')) === '') {
				$missing[] = $page;
			}
		}

		return $missing;
	}//end missingPages()

	/**
	 * The SHA-256 of the file's final bytes, or '' when they cannot be read.
	 *
	 * @param File $file The redacted file.
	 *
	 * @return string
	 */
	private function hashOf(File $file): string {
		try {
			return (string)$file->hash('sha256');
		} catch (\Throwable) {
			return '';
		}
	}//end hashOf()

	/**
	 * A text record before the checks ran: not searchable, no second verdict.
	 *
	 * @param bool $layerRequired Whether the document was a scan, which needs a layer and a second verdict.
	 *
	 * @return TextRecord
	 *
	 * @spec openspec/changes/woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
	 */
	public static function record(bool $layerRequired): array {
		return [
			'searchable' => false,
			'pages' => 0,
			'missingPages' => [],
			'layerRequired' => $layerRequired,
			'layerVerdict' => '',
			'layerVerification' => [],
		];
	}//end record()
}//end class
