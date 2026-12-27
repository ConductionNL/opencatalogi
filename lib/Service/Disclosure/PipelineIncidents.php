<?php

/**
 * Records a failure of the Woo publication pipeline as an incident a named group receives.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Disclosure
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
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Disclosure;

use DateTimeImmutable;
use DateTimeInterface;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Service\ReadsObjectProperties;
use OCA\OpenCatalogi\Service\SchemaObjects;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Creates one `wooPipelineIncident` per failure. The schema's own notification rule
 * (declared, not dispatched here) tells the incident group by Nextcloud
 * notification and e-mail. An identical incident that is still open and was
 * raised in the last 24 hours is not created again, so a job that fails every
 * run does not flood the group.
 *
 * Raising never throws: a pipeline failure must not become a second failure in
 * the caller. When the incident cannot be stored, that is logged as an error.
 *
 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-a-pipeline-failure-reaches-a-named-group-req-wno-004
 */
class PipelineIncidents {
	use ReadsObjectProperties;

	/**
	 * How long an open incident absorbs identical ones, in seconds.
	 *
	 * @var integer
	 */
	public const COALESCE_SECONDS = 86400;

	/**
	 * The register config key.
	 *
	 * @var string
	 */
	public const REGISTER_KEY = 'woo_register';

	/**
	 * The schema config key.
	 *
	 * @var string
	 */
	public const SCHEMA_KEY = 'woo_pipeline_incident_schema';

	/**
	 * The incident kind of a failed PLOOI delivery or withdrawal.
	 *
	 * @var string
	 */
	public const KIND_PLOOI = 'plooi-delivery';

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterLookupInterface $openRegister OpenRegister's ObjectService and the register configuration.
	 * @param ITimeFactory                $time         The clock.
	 * @param LoggerInterface             $logger       Records an incident that could not be stored.
	 */
	public function __construct(
		private readonly OpenRegisterLookupInterface $openRegister,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The message of a failed PLOOI delivery or withdrawal, naming the publication and the reason.
	 *
	 * Both the delivery service and the national channel raise with it, so one
	 * failure coalesces into one incident.
	 *
	 * @param string $title  The publication's title.
	 * @param string $reason The platform's or the transport's reason.
	 * @param string $action What failed: `delivery` or `withdrawal`.
	 *
	 * @return string The message.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-a-pipeline-failure-reaches-a-named-group-req-wno-004
	 */
	public static function plooiFailure(string $title, string $reason, string $action = 'delivery'): string {
		return 'PLOOI ' . $action . " of '" . $title . "' failed: " . $reason;
	}//end plooiFailure()

	/**
	 * Raise an incident, unless an identical one is open and recent.
	 *
	 * @param string $kind    What failed, such as `plooi-delivery` or `diwoo-version`.
	 * @param string $subject What it failed for, such as a publication id or a catalogue slug.
	 * @param string $message The reason, as a person reads it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-a-pipeline-failure-reaches-a-named-group-req-wno-004
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	public function raise(string $kind, string $subject, string $message): void {
		$this->store(incident: ['kind' => $kind, 'subject' => $subject, 'message' => $message]);
	}//end raise()

	/**
	 * Store one incident, unless an identical one is open and recent; a failure to store is logged.
	 *
	 * @param array{kind: string, subject: string, message: string} $incident What failed, for what, and why.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	private function store(array $incident): void {
		try {
			$target = $this->target();
			if ($this->coalesced(target: $target, incident: $incident) === true) {
				return;
			}

			$target->save(object: array_merge($incident, ['at' => $this->now()->format(DateTimeInterface::ATOM)]));
		} catch (Throwable $e) {
			$this->logger->error(
				'[PipelineIncidents] a pipeline incident could not be stored: ' . $incident['kind'] . ' ' . $incident['subject'] . ': ' . $incident['message'],
				['exception' => $e->getMessage()]
			);
		}
	}//end store()

	/**
	 * Whether an identical incident is open and was raised within the coalescing window.
	 *
	 * @param SchemaObjects                                         $target   The incident objects.
	 * @param array{kind: string, subject: string, message: string} $incident The incident to raise.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	private function coalesced(SchemaObjects $target, array $incident): bool {
		$found = $target->search(filters: ['kind' => $incident['kind'], 'subject' => $incident['subject'], '_limit' => 100]);

		foreach ((array)($this->asRecord(object: $found)['results'] ?? []) as $row) {
			if ($this->isRecentDuplicate(open: $this->asRecord(object: $row), incident: $incident) === true) {
				return true;
			}
		}

		return false;
	}//end coalesced()

	/**
	 * Whether a stored incident is the same, still open, and was raised within the coalescing window.
	 *
	 * @param array<string, mixed> $open     The stored incident.
	 * @param array<string, mixed> $incident The incident to raise.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	private function isRecentDuplicate(array $open, array $incident): bool {
		$identity = fn (array $row): array => [(string)($row['kind'] ?? ''), (string)($row['subject'] ?? ''), (string)($row['message'] ?? '')];
		if ($identity($open) !== $identity($incident) || ($open['resolvedAt'] ?? null) !== null) {
			return false;
		}

		$raisedAt = strtotime((string)($open['at'] ?? ''));

		return $raisedAt !== false && $raisedAt >= $this->now()->getTimestamp() - self::COALESCE_SECONDS;
	}//end isRecentDuplicate()

	/**
	 * The incident objects in the configured register and schema.
	 *
	 * @return SchemaObjects
	 */
	private function target(): SchemaObjects {
		$ids = $this->openRegister->registerConfiguration(registerKey: self::REGISTER_KEY, schemaKey: self::SCHEMA_KEY);

		return new SchemaObjects(
			objects: $this->openRegister->installedObjectService(),
			target: [(string)$ids['register'], (string)$ids['schema']]
		);
	}//end target()

	/**
	 * The current moment.
	 *
	 * @return DateTimeImmutable
	 */
	private function now(): DateTimeImmutable {
		return new DateTimeImmutable('@' . $this->time->getTime());
	}//end now()
}//end class
