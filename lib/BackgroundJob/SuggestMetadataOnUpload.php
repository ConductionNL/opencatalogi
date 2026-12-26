<?php

/**
 * OpenCatalogi Woo metadata suggestions: Hermiq asked once a document is uploaded.
 *
 * @category BackgroundJob
 * @package  OCA\OpenCatalogi\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\BackgroundJob;

use OCA\OpenCatalogi\Contract\HermiqUploadSuggesterInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * Asks Hermiq for the publication's missing fields once a file added to it has
 * extracted text, and stores what it proposes as pending suggestions.
 *
 * The same path as Ask Hermiq (REQ-WMS-002): only missing fields are asked,
 * every value is checked against its value list, and nothing reaches the
 * publication until an editor accepts it (REQ-WMS-003). OpenRegister extracts
 * a file's text after the upload, so while the file has none the job comes
 * back on a later cron run, up to MAX_ATTEMPTS times; then it gives up and
 * the editor can still press Ask Hermiq.
 *
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
 */
class SuggestMetadataOnUpload extends QueuedJob {

	/**
	 * How many cron runs the job waits for the file's text before it gives up.
	 *
	 * @var int
	 */
	public const MAX_ATTEMPTS = 12;

	/**
	 * Constructor.
	 *
	 * @param ITimeFactory $time The clock.
	 * @param IJobList $jobList Where the job queues itself again while the text is not there yet.
	 * @param HermiqUploadSuggesterInterface $uploads Asks Hermiq and stores its answers.
	 * @param LoggerInterface $logger Logger.
	 *
	 * @spec exclude pure framework plumbing: constructor dependency injection.
	 */
	public function __construct(
		ITimeFactory $time,
		private readonly IJobList $jobList,
		private readonly HermiqUploadSuggesterInterface $uploads,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(time: $time);

	}//end __construct()

	/**
	 * The job argument for one added file.
	 *
	 * @param string $register The register id.
	 * @param string $schema   The schema id.
	 * @param string $id       The publication's uuid.
	 * @param int    $fileId   The file added.
	 * @param string $userId   The editor who added it.
	 * @param int    $attempt  How many runs already waited for the text.
	 *
	 * @return array{register: string, schema: string, id: string, fileId: int, userId: string, attempt: int} The argument.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	public static function argument(string $register, string $schema, string $id, int $fileId, string $userId, int $attempt=0): array {
		return [
			'register' => $register,
			'schema' => $schema,
			'id' => $id,
			'fileId' => $fileId,
			'userId' => $userId,
			'attempt' => $attempt,
		];
	}//end argument()

	/**
	 * Ask Hermiq about the publication of the added file.
	 *
	 * @param mixed $argument See argument().
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	protected function run($argument): void {
		$ref = self::refOf(argument: $argument);
		if ($this->canRun(ref: $ref) === false) {
			return;
		}

		if ($this->uploads->hasText(fileId: $ref['fileId']) === false) {
			$this->again(ref: $ref);
			return;
		}

		$this->suggest(ref: $ref);

	}//end run()

	/**
	 * The argument of this run, each field cast to its type.
	 *
	 * @param mixed $argument What the job list handed this run.
	 *
	 * @return array{register: string, schema: string, id: string, fileId: int, userId: string, attempt: int} The reference.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	private static function refOf(mixed $argument): array {
		return self::argument(
			register: (string)($argument['register'] ?? ''),
			schema: (string)($argument['schema'] ?? ''),
			id: (string)($argument['id'] ?? ''),
			fileId: (int)($argument['fileId'] ?? 0),
			userId: (string)($argument['userId'] ?? ''),
			attempt: (int)($argument['attempt'] ?? 0)
		);
	}//end refOf()

	/**
	 * Whether the argument is complete and the suggestion service is available.
	 *
	 * @param array{register: string, schema: string, id: string, fileId: int, userId: string, attempt: int} $ref The argument of this run.
	 *
	 * @return bool True when the job can go on.
	 */
	private function canRun(array $ref): bool {
		if (in_array('', [$ref['register'], $ref['schema'], $ref['id'], $ref['userId']], true) === true || $ref['fileId'] <= 0) {
			return false;
		}

		return $this->uploads->isAvailable();
	}//end canRun()

	/**
	 * Ask for the suggestions; a failure is logged, not thrown.
	 *
	 * @param array{register: string, schema: string, id: string, fileId: int, userId: string, attempt: int} $ref The argument of this run.
	 *
	 * @return void
	 */
	private function suggest(array $ref): void {
		try {
			$this->uploads->suggest(register: $ref['register'], schema: $ref['schema'], id: $ref['id'], userId: $ref['userId']);
		} catch (\Throwable $e) {
			$this->logger->error(
				message: '[SuggestMetadataOnUpload] no Hermiq suggestions for ' . $ref['id'] . ': ' . $e->getMessage(),
				context: ['exception' => $e]
			);
		}
	}//end suggest()

	/**
	 * Queue the job once more while the file's text is not extracted yet, until MAX_ATTEMPTS.
	 *
	 * @param array{register: string, schema: string, id: string, fileId: int, userId: string, attempt: int} $ref The argument of this run.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	private function again(array $ref): void {
		$next = ($ref['attempt'] + 1);
		if ($next >= self::MAX_ATTEMPTS) {
			$this->logger->info('[SuggestMetadataOnUpload] file ' . $ref['fileId'] . ' has no extracted text; Hermiq is not asked.');
			return;
		}

		$this->jobList->add(self::class, array_merge($ref, ['attempt' => $next]));
	}//end again()
}//end class
