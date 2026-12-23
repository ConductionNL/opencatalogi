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
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Redaction;

use OCA\OpenCatalogi\Service\Publication\RedactedValues;
use OCA\OpenCatalogi\Service\Publication\RedactionVerdict;
use OCA\OpenCatalogi\Service\Disclosure\RedactionRun;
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
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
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
	 * @param RedactionRun $run The run: the original, the verified redacted file, and what OCR did.
	 * @param RedactedValues $redaction The redacted values, for the second verdict.
	 *
	 * @return LayerOutcome The text record, the hash of the final bytes, and the refusal ('' when none).
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
	 */
	public function finish(RedactionRun $run, RedactedValues $redaction): array {
		$text = self::record(layerRequired: (($run->ocr['ran'] ?? false) === true));
		$redacted = $run->redacted;
		if ($redacted === null) {
			return self::refused(text: $text, reason: $this->l10n->t('The redacted file cannot be verified.'));
		}

		$layerRefusal = $this->layerRefusal(layer: ['redacted' => $redacted, 'redaction' => $redaction], text: $text);
		if ($layerRefusal !== '') {
			return self::refused(text: $text, reason: $layerRefusal);
		}

		$refusal = $this->checkText(run: $run, text: $text);

		return ['text' => $text, 'hash' => $this->hashOf(file: $redacted), 'refusal' => $refusal];
	}//end finish()

	/**
	 * For a scan, add the text layer and record OpenRegister's second verdict
	 * on it; the refusal when the layer cannot be added or the verdict is not
	 * clean. A file that needs no layer is left alone.
	 *
	 * @param array{redacted: File, redaction: RedactedValues} $layer The verified redacted file and the redacted values,
	 *                                                               for the second verdict.
	 * @param TextRecord                                       $text  The record, given the layer verdict.
	 *
	 * @return string The refusal, or '' when there is none.
	 */
	private function layerRefusal(array $layer, array &$text): string {
		if ($text['layerRequired'] !== true) {
			return '';
		}

		$verdict = $this->addLayer(redacted: $layer['redacted'], redaction: $layer['redaction']);
		$text['layerVerdict'] = $verdict?->verdict() ?? RedactionVerdict::UNVERIFIABLE;
		if ($verdict === null) {
			return $this->l10n->t('The searchable text layer could not be added to the redacted scan.');
		}

		$text['layerVerification'] = $verdict->summary();
		if ($verdict->isClean() === false) {
			return $this->l10n->t('OpenRegister has not confirmed that the redacted values are gone from the scan with its text layer.');
		}

		return '';
	}//end layerRefusal()

	/**
	 * The answer of a refused finish: the record, no hash, and the reason.
	 *
	 * @param TextRecord $text   The text-layer record.
	 * @param string               $reason The refusal shown to the user.
	 *
	 * @return LayerOutcome
	 */
	private static function refused(array $text, string $reason): array {
		return ['text' => $text, 'hash' => '', 'refusal' => $reason];
	}//end refused()

	/**
	 * Have filinq write the layer onto the redacted scan, then verify the
	 * final bytes again and keep a clean verdict where OpenRegister's publish reads it.
	 *
	 * @param File $redacted The redacted scan.
	 * @param RedactedValues $redaction The redacted values.
	 *
	 * @return RedactionVerdict|null The second verdict, or null when no layer could be written.
	 */
	private function addLayer(File $redacted, RedactedValues $redaction): ?RedactionVerdict {
		$fileId = (int)$redacted->getId();
		try {
			$this->container->get(ScanReader::OCR_SERVICE)->{self::TEXT_LAYER_METHOD}($fileId);
		} catch (\Throwable $e) {
			$this->logger->warning('[RedactedTextLayer] no text layer on file ' . $fileId . ': ' . get_class($e));
			return null;
		}

		$verdict = new RedactionVerdict(verification: $this->verifyAgain(file: $redacted, redaction: $redaction));
		if ($verdict->isClean() === true) {
			$this->keep(fileId: $fileId, verification: $verdict->summary());
		}

		return $verdict;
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
		try {
			$bytes = (string)$file->getContent();
			$mode = $this->outputModeOf(redaction: $redaction);
			$answer = $this->container->get(self::VERIFIER)->verify(bytes: $bytes, redactedValues: $redaction->values(), outputMode: $mode);
		} catch (\Throwable $e) {
			// The class only: a message could quote a redacted value.
			$this->logger->warning('[RedactedTextLayer] the second verification failed: ' . get_class($e));
			return null;
		}

		if (is_array($answer) === false) {
			return null;
		}

		return $answer;
	}//end verifyAgain()

	/**
	 * The output mode to verify in: the redaction's own, else PDF, because a
	 * scan's layer is only written onto a PDF.
	 *
	 * @param RedactedValues $redaction The redacted values and the output mode.
	 *
	 * @return string The output mode.
	 */
	private function outputModeOf(RedactedValues $redaction): string {
		$mode = $redaction->outputMode();
		if ($mode === '') {
			return 'pdf';
		}

		return $mode;
	}//end outputModeOf()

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
	 * @param RedactionRun $run The run, with the redacted file and its layer.
	 * @param TextRecord $text The record, given the pages and the result.
	 *
	 * @return string The refusal, or '' when the text is searchable.
	 */
	private function checkText(RedactionRun $run, array &$text): string {
		$redacted = $run->redacted;
		if ($redacted === null || strtolower((string)$redacted->getMimeType()) !== 'application/pdf') {
			$text['searchable'] = ($redacted !== null);
			return '';
		}

		$after = $this->pages->pdfPageTexts(file: $redacted);
		$expected = $this->expectedPages(run: $run);
		if ($after === null || $expected === null) {
			return $this->l10n->t('The text of the redacted file cannot be checked page by page.');
		}

		return $this->pageVerdict(pages: ['expected' => $expected, 'after' => $after], text: $text);
	}//end checkText()

	/**
	 * Record the pages, the pages without text and whether the text is
	 * searchable, and give the refusal: none when searchable, else the pages
	 * without text, or that the file has no text at all.
	 *
	 * @param array{expected: array<int>, after: array<int, string>} $pages The one-based pages that must carry text, and
	 *                                                                     the redacted file's text per page.
	 * @param TextRecord                                             $text  The record, given the pages and the result.
	 *
	 * @return string The refusal, or '' when the text is searchable.
	 */
	private function pageVerdict(array $pages, array &$text): string {
		$text['pages'] = count($pages['after']);
		$text['missingPages'] = self::missingPages(expected: $pages['expected'], after: $pages['after']);
		$text['searchable'] = ($text['missingPages'] === [] && $pages['after'] !== []);
		if ($text['searchable'] === true) {
			return '';
		}

		if ($text['missingPages'] === []) {
			return $this->l10n->t('The redacted file has no searchable text.');
		}

		return $this->l10n->t('No searchable text on pages %s.', [implode(', ', $text['missingPages'])]);
	}//end pageVerdict()

	/**
	 * The one-based pages that must carry text: those OCR found words on for
	 * a scan, those with text in the original otherwise; null when the
	 * original's pages cannot be read.
	 *
	 * @param RedactionRun $run The run, with the original and what OCR did.
	 *
	 * @return list<int>|null
	 */
	private function expectedPages(RedactionRun $run): ?array {
		if (($run->ocr['ran'] ?? false) === true) {
			return array_values(array_map('intval', (array)($run->ocr['pages'] ?? [])));
		}

		$before = $this->pages->pdfPageTexts(file: $run->original);
		if ($before === null) {
			return null;
		}

		$withText = array_filter(array_values($before), static fn ($pageText): bool => trim($pageText) !== '');
		return array_map(static fn (int $index): int => ($index + 1), array_keys($withText));
	}//end expectedPages()

	/**
	 * The expected pages that have no text in the redacted file.
	 *
	 * @param list<int> $expected The one-based pages that must carry text.
	 * @param array<int, string> $after The redacted file's text per page.
	 *
	 * @return list<int>
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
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
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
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
