<?php

/**
 * OpenCatalogi Redaction Setup.
 *
 * Sets up one redaction of a document and finishes it: whether OpenRegister
 * can redact at all, OpenRegister's services for the run, and, before
 * detection, a scan read by OCR so detection has its words and their
 * positions (REQ-WRT-001); after a verified redaction, the text layer of a
 * scan, its second verdict and the text check (REQ-WRT-003).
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

use OCA\OpenCatalogi\Service\Publication\RedactedValues;
use OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor;
use OCA\OpenCatalogi\Service\Disclosure\RedactionRun;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\IL10N;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Sets up one redaction: OpenRegister's services and the scan read.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
 */
class RedactionSetup {

	/**
	 * Reads a scan before detection.
	 *
	 * @var ScanReader
	 */
	private ScanReader $scanReader;

	/**
	 * Adds the text layer to a redacted scan and checks the text.
	 *
	 * @var RedactedTextLayer
	 */
	private RedactedTextLayer $textLayer;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's redaction services and the app manager.
	 * @param IL10N $l10n The officer-facing reasons.
	 * @param LoggerInterface $logger Failure diagnostics (never the document text).
	 * @param ScanReader|null $scanReader Reads a scan through OCR; built from the same services when not given.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
		?ScanReader $scanReader = null,
	) {
		$this->scanReader = ($scanReader ?? new ScanReader(container: $container, l10n: $l10n, logger: $logger));
		$this->textLayer = new RedactedTextLayer(container: $container, l10n: $l10n, logger: $logger, pages: $this->scanReader);

	}//end __construct()

	/**
	 * Why no redaction can run, or null when OpenRegister is installed.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	public function unavailable(): ?string {
		try {
			$appManager = $this->container->get(IAppManager::class);
		} catch (\Throwable) {
			// No app manager to ask: the service lookup in run() decides.
			return null;
		}

		if (($appManager instanceof IAppManager) === false || $appManager->isInstalled('openregister') === true) {
			return null;
		}

		return $this->l10n->t('Redaction is unavailable because OpenRegister is not installed.');
	}//end unavailable()

	/**
	 * The redaction of a document with OpenRegister's services, its scan read
	 * first, or null when OpenRegister cannot provide the services. A scan
	 * that cannot be read leaves the run's refusal set.
	 *
	 * @param File $original The original document.
	 *
	 * @return RedactionRun|null The run.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
	 */
	public function run(File $original): ?RedactionRun {
		$services = $this->openRegisterServices();
		if ($services === null) {
			return null;
		}

		$run = new RedactionRun();
		$run->original = $original;
		$run->files = $services['files'];
		$run->relations = $services['relations'];
		$this->readScan(run: $run);

		return $run;
	}//end run()

	/**
	 * OpenRegister's file service and relation mapper, null when either is unavailable.
	 *
	 * @return array{files: mixed, relations: mixed}|null
	 */
	private function openRegisterServices(): ?array {
		try {
			return [
				'files' => $this->container->get('OCA\OpenRegister\Service\FileService'),
				'relations' => $this->container->get('OCA\OpenRegister\Db\EntityRelationMapper'),
			];
		} catch (\Throwable $e) {
			$this->logger->warning('[RedactionSetup] OpenRegister redaction unavailable: ' . get_class($e));
			return null;
		}
	}//end openRegisterServices()

	/**
	 * Read the original into the run: what OCR did, and the refusal when the scan is blocked.
	 *
	 * @param RedactionRun $run The run, with its original.
	 *
	 * @return void
	 */
	private function readScan(RedactionRun $run): void {
		$scan = $this->scanReader->read(file: $run->original);
		$run->ocr = $scan['ocr'];
		if ($scan['state'] === ScanReader::BLOCKED) {
			$run->refusal = $scan['reason'];
		}
	}//end readScan()

	/**
	 * Finish a verified redaction: a scan gets its text layer and a second
	 * verdict, and every redacted file must keep searchable text. The hash
	 * becomes that of the final bytes; any refusal fails the redaction.
	 * Any other result is returned as it is.
	 *
	 * @param RedactionRun $run The run, with the redacted file.
	 * @param array<string, mixed> $result The verified redaction, with its log.
	 *
	 * @return array<string, mixed> The redaction, with `redactionText`.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
	 */
	public function finish(RedactionRun $run, array $result): array {
		if (($result['redactionStatus'] ?? '') !== DocumentRedactor::VERIFIED || $run->redacted === null) {
			return $result;
		}

		$outcome = $this->layerOutcome(run: $run, result: $result);
		$result['redactionText'] = $outcome['text'];
		$refusal = $this->refusalOf(outcome: $outcome);
		if ($refusal !== '') {
			return $this->failed(result: $result, refusal: $refusal);
		}

		$result['anonymizedDocumentHash'] = $outcome['hash'];

		return $result;
	}//end finish()

	/**
	 * What the text layer made of the verified redaction.
	 *
	 * @param RedactionRun         $run    The run, with the redacted file.
	 * @param array<string, mixed> $result The verified redaction, with its log.
	 *
	 * @return array{text: mixed, refusal: string, hash: string}
	 */
	private function layerOutcome(RedactionRun $run, array $result): array {
		return $this->textLayer->finish(
			run: $run,
			redaction: new RedactedValues(redactionLog: ($result['redactionLog'] ?? null), verification: ($result['redactionVerification'] ?? null))
		);
	}//end layerOutcome()

	/**
	 * Why the text layer refused the redaction, empty when it did not.
	 *
	 * @param array{text: mixed, refusal: string, hash: string} $outcome The text layer's outcome.
	 *
	 * @return string
	 */
	private function refusalOf(array $outcome): string {
		if ($outcome['refusal'] === '' && $outcome['hash'] === '') {
			return $this->l10n->t('The redacted file cannot be verified.');
		}

		return $outcome['refusal'];
	}//end refusalOf()

	/**
	 * The redaction marked failed, with no document and the refusal as message.
	 *
	 * @param array<string, mixed> $result  The verified redaction.
	 * @param string               $refusal Why it fails.
	 *
	 * @return array<string, mixed>
	 */
	private function failed(array $result, string $refusal): array {
		$result['anonymizedDocument'] = '';
		$result['anonymizedDocumentHash'] = '';
		$result['redactionStatus'] = DocumentRedactor::FAILED;
		$result['redactionMessage'] = $refusal;

		return $result;
	}//end failed()
}//end class
