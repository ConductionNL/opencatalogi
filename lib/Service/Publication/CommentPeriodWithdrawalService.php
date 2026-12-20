<?php

/**
 * Withdraws a publication when its comment period closes.
 *
 * This is the one scheduled piece of the comment period, and everything else is
 * derived at the read for exactly that reason: a job that has not run yet must
 * never be the thing that makes a closed period read as closed. What the job
 * does is the one action a clock cannot derive, which is taking the publication
 * down from every channel it reached.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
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
 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-a-closed-period-can-withdraw-its-publication-req-pcp-005
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OCA\OpenCatalogi\Contract\CommentPeriodWithdrawalServiceInterface;
use OCA\OpenCatalogi\Service\ReadsObjectProperties;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IAppConfig;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Finds the closed periods that still owe a withdrawal, and performs it.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-a-closed-period-can-withdraw-its-publication-req-pcp-005
 */
class CommentPeriodWithdrawalService implements CommentPeriodWithdrawalServiceInterface {
	use ReadsObjectProperties;

	/**
	 * How many periods one pass considers.
	 *
	 * @var int
	 */
	private const PAGE = 500;

	/**
	 * The counts of a pass that considered nothing.
	 *
	 * @var array<string, int>
	 */
	private const NO_COUNTS = ['considered' => 0, 'withdrawn' => 0, 'failed' => 0];

	/**
	 * Why the publication came down, recorded on the depublication.
	 *
	 * @var string
	 */
	public const REASON = 'The public comment period on this publication closed, and the publication was set to be withdrawn when it did.';

	/**
	 * Who the withdrawal is attributed to.
	 *
	 * @var string
	 */
	public const ACTOR = 'comment-period-close';

	/**
	 * Cached OpenRegister ObjectService.
	 *
	 * @var object|null
	 */
	private ?object $objectService = null;

	/**
	 * Constructor.
	 *
	 * @param CommentPeriodService $periods Decides which period still owes a withdrawal.
	 * @param DepublicationService $depublications Takes a publication down from every channel it reached.
	 * @param IAppConfig $config Holds the register and schema identifiers.
	 * @param ContainerInterface $container Server container, for the consumed OR ObjectService.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		private readonly CommentPeriodService $periods,
		private readonly DepublicationService $depublications,
		private readonly IAppConfig $config,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Resolve the consumed OpenRegister ObjectService.
	 *
	 * @return object|null The service, or null when OpenRegister is unavailable.
	 *
	 * @spec exclude pure framework plumbing — resolves the consumed OR ObjectService.
	 */
	public function getObjectService(): ?object {
		if ($this->objectService === null) {
			try {
				$this->objectService = $this->container->get('OCA\OpenRegister\Service\ObjectService');
			} catch (\Throwable $e) {
				$this->logger->warning(
					'[CommentPeriodWithdrawalService] OpenRegister ObjectService unavailable: ' . $e->getMessage()
				);

				return null;
			}
		}

		return $this->objectService;
	}//end getObjectService()

	/**
	 * Withdraw every publication whose comment period closed and asked for it.
	 *
	 * @param DateTimeInterface|null $now The moment; defaults to now.
	 *
	 * @return array<string, int> How many periods were considered, withdrawn and failed.
	 *
	 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-a-closed-period-can-withdraw-its-publication-req-pcp-005
	 */
	public function withdrawClosedPeriods(?DateTimeInterface $now = null): array {
		$run = $this->openRun(now: $now);
		if ($run === null) {
			return self::NO_COUNTS;
		}

		$rows = $this->readPeriods(run: $run);
		if ($rows === null) {
			return self::NO_COUNTS;
		}

		return $this->withdrawDue(run: $run, rows: $rows);
	}//end withdrawClosedPeriods()

	/**
	 * Withdraw the publication of every read period whose withdrawal is due, counting each.
	 *
	 * @param CommentPeriodWithdrawalRun $run  The pass.
	 * @param array<int, mixed>          $rows The periods read.
	 *
	 * @return array<string, int> How many periods were considered, withdrawn and failed.
	 *
	 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-a-closed-period-can-withdraw-its-publication-req-pcp-005
	 */
	private function withdrawDue(CommentPeriodWithdrawalRun $run, array $rows): array {
		$counts = self::NO_COUNTS;
		foreach ($rows as $row) {
			$period = $this->asArray(object: $row);
			$counts['considered']++;
			if ($this->periods->withdrawalDue(period: $period, now: $run->moment) === false) {
				continue;
			}

			$counts[$this->tryWithdraw(run: $run, period: $period)]++;
		}

		return $counts;
	}//end withdrawDue()

	/**
	 * Start a pass: the object service, the configured register and schema, and the moment.
	 *
	 * @param DateTimeInterface|null $now The moment; defaults to now.
	 *
	 * @return CommentPeriodWithdrawalRun|null The pass, or null when the periods cannot be read.
	 *
	 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-a-closed-period-can-withdraw-its-publication-req-pcp-005
	 */
	private function openRun(?DateTimeInterface $now): ?CommentPeriodWithdrawalRun {
		$objectService = $this->getObjectService();
		$register = trim($this->config->getValueString('opencatalogi', 'publication_register', ''));
		$schema = trim($this->config->getValueString('opencatalogi', 'comment_period_schema', ''));
		if ($objectService === null || $register === '' || $schema === '') {
			$this->logUnconfigured();
			return null;
		}

		$moment = self::momentOf(now: $now);
		return new CommentPeriodWithdrawalRun(objectService: $objectService, register: $register, schema: $schema, moment: $moment);

	}//end openRun()

	/**
	 * Say that no withdrawal was considered: never counted as a pass with nothing to do, as a pass
	 * that could not read the periods looks identical to one where no period closed, and only one
	 * of those is fine.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-a-closed-period-can-withdraw-its-publication-req-pcp-005
	 */
	private function logUnconfigured(): void {
		$this->logger->warning(
			'[CommentPeriodWithdrawalService] No comment period register configured, so no withdrawal was '
			. 'considered. This is NOT "nothing to withdraw".'
		);
	}//end logUnconfigured()

	/**
	 * The moment of the run: the given one, or now in UTC.
	 *
	 * @param DateTimeInterface|null $now The moment to run at, or null for now.
	 *
	 * @return DateTimeImmutable
	 *
	 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-a-closed-period-can-withdraw-its-publication-req-pcp-005
	 */
	private static function momentOf(?DateTimeInterface $now): DateTimeImmutable {
		if ($now === null) {
			return new DateTimeImmutable('now', new DateTimeZone('UTC'));
		}

		return new DateTimeImmutable($now->format('Y-m-d\\TH:i:s.uP'));
	}//end momentOf()

	/**
	 * Read the periods that asked for a withdrawal.
	 *
	 * @param CommentPeriodWithdrawalRun $run The pass.
	 *
	 * @return array<int, mixed>|null The periods, or null when they could not be read.
	 *
	 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-a-closed-period-can-withdraw-its-publication-req-pcp-005
	 */
	private function readPeriods(CommentPeriodWithdrawalRun $run): ?array {
		try {
			$query = ['@self' => ['register' => $run->register, 'schema' => $run->schema], 'automaticWithdrawal' => true, '_limit' => self::PAGE];
			$result = $run->objectService->searchObjectsPaginated(query: $query, _rbac: false, _multitenancy: false);

			return (array)($result['results'] ?? []);
		} catch (\Throwable $e) {
			$this->logger->error(
				'[CommentPeriodWithdrawalService] The comment periods could not be read: ' . $e->getMessage()
			);

			return null;
		}

	}//end readPeriods()

	/**
	 * Withdraw one publication, and log a failure instead of ending the pass.
	 *
	 * @param CommentPeriodWithdrawalRun $run The pass.
	 * @param array<string, mixed> $period The period.
	 *
	 * @return string The count it adds to: `withdrawn` or `failed`.
	 *
	 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-a-closed-period-can-withdraw-its-publication-req-pcp-005
	 */
	private function tryWithdraw(CommentPeriodWithdrawalRun $run, array $period): string {
		try {
			$this->withdraw(run: $run, period: $period);

			return 'withdrawn';
		} catch (\Throwable $e) {
			$this->logger->error(
				'[CommentPeriodWithdrawalService] The withdrawal for period '
				. (string)($period['id'] ?? '?') . ' failed: ' . $e->getMessage()
			);

			return 'failed';
		}

	}//end tryWithdraw()

	/**
	 * Withdraw one publication and record it on its period.
	 *
	 * @param CommentPeriodWithdrawalRun $run The pass.
	 * @param array<string, mixed> $period The period.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-a-closed-period-can-withdraw-its-publication-req-pcp-005
	 */
	private function withdraw(CommentPeriodWithdrawalRun $run, array $period): void {
		$depublication = $this->depublications->depublish(
			publication: ['id' => (string)($period['publication'] ?? '')],
			reason: self::REASON,
			depublishedBy: self::ACTOR,
			channels: $this->channels(),
			now: $run->moment
		);

		$depublicationId = $this->saveDepublication(run: $run, depublication: $depublication);

		$period['withdrawnAt'] = $run->moment->format(DateTimeInterface::ATOM);
		if ($depublicationId !== '') {
			$period['depublication'] = $depublicationId;
		}

		$this->savePeriod(run: $run, period: $period);

	}//end withdraw()

	/**
	 * Save the withdrawn period back in its register, without RBAC or multitenancy.
	 *
	 * @param CommentPeriodWithdrawalRun $run    The pass.
	 * @param array<string, mixed>       $period The withdrawn period.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-a-closed-period-can-withdraw-its-publication-req-pcp-005
	 */
	private function savePeriod(CommentPeriodWithdrawalRun $run, array $period): void {
		$run->objectService->saveObject(
			object: $period,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $run->register, schema: $run->schema),
				uuid: (string)($period['id'] ?? '')
			),
			_rbac: false,
			_multitenancy: false
		);

	}//end savePeriod()

	/**
	 * Save the depublication, when a depublication schema is configured.
	 *
	 * @param CommentPeriodWithdrawalRun $run The pass.
	 * @param array<string, mixed> $depublication The depublication.
	 *
	 * @return string The saved depublication's id, or an empty string when none was saved.
	 *
	 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-a-closed-period-can-withdraw-its-publication-req-pcp-005
	 */
	private function saveDepublication(CommentPeriodWithdrawalRun $run, array $depublication): string {
		$depublicationSchema = trim($this->config->getValueString('opencatalogi', 'depublication_schema', ''));
		if ($depublicationSchema === '') {
			return '';
		}

		$saved = $this->asArray(
			object: $run->objectService->saveObject(
				object: $depublication,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: $run->register, schema: $depublicationSchema)),
				_rbac: false,
				_multitenancy: false
			)
		);

		return (string)($saved['id'] ?? '');
	}//end saveDepublication()

	/**
	 * The channels a withdrawal goes out to: the ones this instance has a source
	 * set for, which are the ones a publication could have reached.
	 *
	 * Read from `channel_sources`, the same key the delivery path reads, so a
	 * withdrawal cannot address a channel the publication was never sent to and
	 * cannot miss one it was.
	 *
	 * @return array<int, string> The channels.
	 *
	 * @spec exclude pure config plumbing — reads the configured channel sources.
	 */
	private function channels(): array {
		$decoded = json_decode($this->config->getValueString('opencatalogi', NationalIndexService::CHANNEL_SOURCES_KEY, '{}'), true);
		if (is_array($decoded) === false) {
			return [];
		}

		$channels = [];
		foreach (NationalIndexService::CONFIGURABLE_CHANNELS as $channel) {
			if (trim((string)($decoded[$channel] ?? '')) !== '') {
				$channels[] = $channel;
			}
		}

		return $channels;
	}//end channels()
}//end class
