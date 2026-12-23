<?php

/**
 * OpenCatalogi attachment reading job.
 *
 * Runs after an attachment of a publication is published, outside the publish
 * request, and records whether search can read it: OpenRegister's extracted
 * text, or else filinq's OCR fallback, which hands the recognised words to
 * OpenRegister's chunk index. Without filinq it says so and does nothing else.
 *
 * @category BackgroundJob
 * @package  OCA\OpenCatalogi\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\BackgroundJob;

use OCA\OpenCatalogi\Contract\AttachmentReadingStoreInterface;
use OCA\OpenCatalogi\Contract\RedactedOriginalGuardInterface;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads one published attachment and records its reading state.
 *
 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
 */
class AttachmentReadingJob extends QueuedJob {

	/**
	 * OpenRegister extracted typed text from the file.
	 */
	public const STATE_TYPED = 'typed';

	/**
	 * OCR read the file and OpenRegister took its text.
	 */
	public const STATE_OCR = 'ocr';

	/**
	 * OCR ran, but its text is not in the index yet.
	 */
	public const STATE_WAITING = 'waiting';

	/**
	 * The file has no text search can read.
	 */
	public const STATE_NONE = 'none';

	/**
	 * No OCR is installed.
	 */
	public const STATE_UNAVAILABLE = 'unavailable';

	/**
	 * Reading failed; the reason says why.
	 */
	public const STATE_FAILED = 'failed';

	/**
	 * OpenRegister's text extraction service.
	 */
	public const TEXT_EXTRACTION_CLASS = 'OCA\OpenRegister\Files\Service\TextExtractionService';

	/**
	 * The app that owns OCR (ADR-022), as its appinfo/info.xml names it.
	 */
	public const OCR_APP = 'filinq';

	/**
	 * filinq's OCR fallback, looked up by name so opencatalogi does not depend on filinq.
	 */
	public const OCR_FALLBACK_CLASS = 'OCA\Filinq\Service\Ocr\OcrExtractionFallback';

	/**
	 * The fallback's method: afterExtraction(int $fileId, object $textExtractor, bool $force): array.
	 */
	public const OCR_FALLBACK_METHOD = 'afterExtraction';

	/**
	 * OpenRegister's scope for app-initiated work without a user session.
	 *
	 * @var string
	 */
	public const SYSTEM_SCOPE = 'OCA\\OpenRegister\\Service\\SystemOperationContext';

	/**
	 * OpenRegister's system-scope contract (since openregister 23323cda).
	 *
	 * @var string
	 */
	public const SYSTEM_SCOPE_CONTRACT = 'OCA\\OpenRegister\\Kernel\\Contracts\\SystemOperationContextInterface';

	/**
	 * The reason recorded for the original of a redacted document (design D3).
	 */
	public const REDACTED_ORIGINAL = 'Original of a redacted document is not indexed';

	/**
	 * Constructor.
	 *
	 * @param ITimeFactory $time Time factory.
	 * @param ContainerInterface $container Resolves OpenRegister's extraction, filinq's fallback and the root folder.
	 * @param AttachmentReadingStoreInterface $store Records the state.
	 * @param LoggerInterface $logger Logger.
	 * @param RedactedOriginalGuardInterface|null $redactions Tells the original of a redacted document; null reads every file.
	 */
	public function __construct(
		ITimeFactory $time,
		private readonly ContainerInterface $container,
		private readonly AttachmentReadingStoreInterface $store,
		private readonly LoggerInterface $logger,
		private readonly ?RedactedOriginalGuardInterface $redactions=null,
	) {
		parent::__construct(time: $time);

	}//end __construct()

	/**
	 * Read the queued attachment and record its state.
	 *
	 * @param mixed $argument `{fileId, publication, force}`.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
	 */
	protected function run($argument): void {
		$subject = $this->subject(argument: $argument);
		if ($subject === null) {
			return;
		}

		[$fileId, $publication, $force] = $subject;
		[$state, $reason] = $this->read(fileId: $fileId, force: $force);
		$this->record(fileId: $fileId, publication: $publication, outcome: ['state' => $state, 'reason' => $reason]);

	}//end run()

	/**
	 * Store the reading state; a failure to store it is logged, not thrown.
	 *
	 * @param int                  $fileId      The file id.
	 * @param mixed                $publication The publication id.
	 * @param array<string, mixed> $outcome     The state and its reason.
	 *
	 * @return void
	 */
	private function record(int $fileId, mixed $publication, array $outcome): void {
		try {
			$this->store->record(fileId: $fileId, publicationId: $publication, state: $outcome['state'], reason: $outcome['reason']);
		} catch (Throwable $e) {
			$this->logger->error(
				'[AttachmentReadingJob] the reading state could not be recorded',
				['fileId' => $fileId, 'state' => $outcome['state'], 'exception' => $e->getMessage()]
			);
		}
	}//end record()

	/**
	 * The file, publication and force flag a queued argument names, or null
	 * when it names no file or no publication.
	 *
	 * @param mixed $argument `{fileId, publication, force}`.
	 *
	 * @return array{0: int, 1: string, 2: bool}|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
	 */
	private function subject(mixed $argument): ?array {
		if (is_array($argument) === false) {
			return null;
		}

		$fileId = (int)($argument['fileId'] ?? 0);
		$publication = (string)($argument['publication'] ?? '');
		if ($fileId <= 0 || $publication === '') {
			return null;
		}

		return [$fileId, $publication, (($argument['force'] ?? false) === true)];

	}//end subject()

	/**
	 * The reading state of one file, and its reason.
	 *
	 * @param int $fileId The Nextcloud file id.
	 * @param bool $force Whether an editor asked to read it again.
	 *
	 * @return array{0: string, 1: string} The state and the reason.
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-without-filinq-the-state-says-so-and-nothing-breaks-req-socr-002
	 */
	public function read(int $fileId, bool $force): array {
		// Only the published bytes are read (design D3): the original of a
		// redacted document never reaches the text index. Fails closed: a
		// guard that cannot check reads nothing.
		$refusal = $this->redactionRefusal(fileId: $fileId);
		if ($refusal !== null) {
			return $refusal;
		}

		$extractor = $this->textExtractor();
		if ($extractor === null) {
			return [self::STATE_FAILED, 'Text extraction is not available'];
		}

		$typed = $this->typedState(extractor: $extractor, fileId: $fileId);
		if ($typed !== null) {
			return $typed;
		}

		return $this->readScan(fileId: $fileId, call: ['extractor' => $extractor, 'force' => $force]);

	}//end read()

	/**
	 * The state of a file whose text layer was read (typed, or failed to read), or null when it has none and must be scanned.
	 *
	 * @param object $extractor The text extractor.
	 * @param int    $fileId    The Nextcloud file id.
	 *
	 * @return array{0: string, 1: string}|null The state and the reason, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-without-filinq-the-state-says-so-and-nothing-breaks-req-socr-002
	 */
	private function typedState(object $extractor, int $fileId): ?array {
		$typed = $this->hasTypedText(extractor: $extractor, fileId: $fileId);
		if ($typed === null) {
			return [self::STATE_FAILED, 'The extracted text could not be read'];
		}

		if ($typed === true) {
			return [self::STATE_TYPED, ''];
		}

		return null;
	}//end typedState()

	/**
	 * The state of a file that must not be read because it is the original of
	 * a redacted document, or because that cannot be checked; null to read it.
	 *
	 * @param int $fileId The file.
	 *
	 * @return array{0: string, 1: string}|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
	 */
	private function redactionRefusal(int $fileId): ?array {
		$redacted = false;
		if ($this->redactions !== null) {
			$redacted = $this->redactions->isRedactedOriginal(fileId: $fileId);
		}

		if ($redacted === true) {
			return [self::STATE_NONE, self::REDACTED_ORIGINAL];
		}

		if ($redacted === null) {
			return [self::STATE_FAILED, 'Whether this is the original of a redacted document could not be checked'];
		}

		return null;

	}//end redactionRefusal()

	/**
	 * The state for the fallback's answer; see OcrAnswerState.
	 *
	 * @param mixed $answer What afterExtraction() returned.
	 *
	 * @return array{0: string, 1: string} The state and the reason.
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-without-filinq-the-state-says-so-and-nothing-breaks-req-socr-002
	 */
	public function fromOcrAnswer(mixed $answer): array {
		return (new OcrAnswerState())->stateOf(answer: $answer);

	}//end fromOcrAnswer()

	/**
	 * Whether OpenRegister extracted text from the file, or null when that cannot be read.
	 *
	 * @param object $extractor OpenRegister's TextExtractionService.
	 * @param int $fileId The Nextcloud file id.
	 *
	 * @return bool|null True for typed text.
	 */
	private function hasTypedText(object $extractor, int $fileId): ?bool {
		try {
			$text = $extractor->getExtractedText($fileId);
		} catch (Throwable $e) {
			$this->logger->warning('[AttachmentReadingJob] extracted text unreadable', ['fileId' => $fileId, 'exception' => $e->getMessage()]);
			return null;
		}

		return is_string($text) === true && trim($text) !== '';

	}//end hasTypedText()

	/**
	 * Send a PDF or image without text to filinq's OCR fallback.
	 *
	 * @param int                                   $fileId The Nextcloud file id.
	 * @param array{extractor: object, force: bool} $call   OpenRegister's TextExtractionService and whether an editor asked again.
	 *
	 * @return array{0: string, 1: string} The state and the reason.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	private function readScan(int $fileId, array $call): array {
		$refusal = $this->typeRefusal(fileId: $fileId);
		if ($refusal !== null) {
			return $refusal;
		}

		$fallback = $this->ocrFallback();
		if ($fallback === null) {
			return [self::STATE_UNAVAILABLE, 'OCR is not installed'];
		}

		return $this->runOcr(fileId: $fileId, fallback: $fallback, call: $call);

	}//end readScan()

	/**
	 * Run the OCR fallback in OpenRegister's system scope and turn its answer into a state.
	 *
	 * The job runs from cron, where there is no user: OpenRegister's RBAC refused
	 * the OCR result filinq stores ("User 'Anonymous' does not have permission"),
	 * so every scan ended as failed. The call runs in the system scope, entered
	 * from code only and ended with the call.
	 *
	 * @param int    $fileId   The file.
	 * @param object $fallback The OCR fallback service.
	 * @param array  $call     The extractor and force flag.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function runOcr(int $fileId, object $fallback, array $call): array {
		$extractor = $call['extractor'];
		$force = $call['force'];
		$read = static fn (): mixed => $fallback->{self::OCR_FALLBACK_METHOD}($fileId, $extractor, $force);
		$scoped = $this->inSystemScope(read: $read);

		try {
			$answer = $scoped();
		} catch (Throwable $e) {
			$this->logger->warning('[AttachmentReadingJob] the OCR fallback failed', ['fileId' => $fileId, 'exception' => $e->getMessage()]);
			return [self::STATE_FAILED, 'OCR failed'];
		}

		return $this->fromOcrAnswer(answer: $answer);

	}//end runOcr()

	/**
	 * The state of a file OCR does not read: one that cannot be found, or
	 * one that is neither a PDF nor an image; null when OCR may read it.
	 *
	 * @param int $fileId The file.
	 *
	 * @return array{0: string, 1: string}|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
	 */
	private function typeRefusal(int $fileId): ?array {
		$mimeType = $this->mimeType(fileId: $fileId);
		if ($mimeType === null) {
			return [self::STATE_FAILED, 'The file cannot be found'];
		}

		if ($mimeType !== 'application/pdf' && str_starts_with($mimeType, 'image/') === false) {
			return [self::STATE_NONE, 'No text found'];
		}

		return null;

	}//end typeRefusal()

	/**
	 * OpenRegister's TextExtractionService, or null when it cannot be resolved.
	 *
	 * @return object|null The service.
	 */
	private function textExtractor(): ?object {
		try {
			$extractor = $this->container->get(self::TEXT_EXTRACTION_CLASS);
		} catch (Throwable $e) {
			return null;
		}

		if (is_object($extractor) === false || method_exists($extractor, 'getExtractedText') === false) {
			return null;
		}

		return $extractor;

	}//end textExtractor()

	/**
	 * filinq's OCR fallback, or null when filinq is not enabled or has no such class.
	 *
	 * @return object|null The fallback.
	 */
	private function ocrFallback(): ?object {
		try {
			if ($this->ocrInstalled() === false) {
				return null;
			}

			$fallback = $this->container->get(self::OCR_FALLBACK_CLASS);
		} catch (Throwable $e) {
			$this->logger->warning('[AttachmentReadingJob] the OCR fallback cannot be resolved', ['exception' => $e->getMessage()]);
			return null;
		}

		if (is_object($fallback) === false || method_exists($fallback, self::OCR_FALLBACK_METHOD) === false) {
			return null;
		}

		return $fallback;

	}//end ocrFallback()

	/**
	 * Whether filinq is enabled and its OCR fallback class exists.
	 *
	 * @return bool
	 *
	 * @throws Throwable When the app manager cannot be resolved.
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
	 */
	private function ocrInstalled(): bool {
		$apps = $this->container->get(IAppManager::class);
		if ($apps->isEnabledForUser(self::OCR_APP) === false) {
			return false;
		}

		return class_exists(self::OCR_FALLBACK_CLASS);

	}//end ocrInstalled()

	/**
	 * The file's MIME type, or null when the file cannot be found.
	 *
	 * @param int $fileId The Nextcloud file id.
	 *
	 * @return string|null The MIME type.
	 */
	private function mimeType(int $fileId): ?string {
		try {
			// Resolved on use, so the constructor keeps five collaborators.
			$node = $this->container->get(IRootFolder::class)->getFirstNodeById($fileId);
		} catch (Throwable $e) {
			return null;
		}

		if ($node instanceof File === false) {
			return null;
		}

		return $node->getMimeType();

	}//end mimeType()

	/**
	 * The read wrapped in OpenRegister's system scope, or the read itself without one.
	 *
	 * Through the SystemOperationContextInterface contract; an OpenRegister from
	 * before the contract offers a static run(), used only when it is statically
	 * callable (since openregister 23323cda it is an instance method).
	 *
	 * @param callable(): mixed $read The read.
	 *
	 * @return callable(): mixed The scoped read.
	 */
	private function inSystemScope(callable $read): callable {
		$context = $this->systemScopeContract();
		if ($context !== null) {
			return static fn (): mixed => $context->run($read);
		}

		if (class_exists(self::SYSTEM_SCOPE) === true && is_callable([self::SYSTEM_SCOPE, 'run']) === true) {
			return static fn (): mixed => call_user_func([self::SYSTEM_SCOPE, 'run'], $read);
		}

		return $read;
	}//end inSystemScope()

	/**
	 * OpenRegister's system scope contract, or null when it is not there.
	 *
	 * Asked through get() alone: the app container's has() answers false for
	 * another app's interface alias that get() does resolve.
	 *
	 * @return object|null The scope contract.
	 */
	private function systemScopeContract(): ?object {
		if (interface_exists(self::SYSTEM_SCOPE_CONTRACT) === false) {
			return null;
		}

		try {
			return $this->container->get(self::SYSTEM_SCOPE_CONTRACT);
		} catch (Throwable) {
			return null;
		}
	}//end systemScopeContract()
}//end class
