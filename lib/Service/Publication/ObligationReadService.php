<?php

/**
 * OpenCatalogi Obligation Read Service.
 *
 * Asks every enabled obligation source what it must still publish and hands
 * the answers to ObligationOverviewService. A source is asked through
 * ObligationsRequestedEvent, which the app that owns it answers; a source
 * whose app does not answer, or whose reader throws, stays in the overview as
 * unread with the reason.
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
 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/specs/woo-compliance/spec.md#requirement-the-overview-reads-every-registered-source-and-shows-the-ones-it-could-not-read-req-woo-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OCA\OpenCatalogi\Contract\ObligationReadServiceInterface;
use OCA\OpenCatalogi\Event\ObligationsRequestedEvent;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Reads the registered sources and assembles the obligation overview.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The dispatcher and its event, the overview assembler,
 *                                                 the config, the container, the app manager and the
 *                                                 date classes are each one step of reading the sources.
 *
 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/specs/woo-compliance/spec.md#requirement-the-overview-reads-every-registered-source-and-shows-the-ones-it-could-not-read-req-woo-001
 */
class ObligationReadService implements ObligationReadServiceInterface {

	/**
	 * The reason a source carries when no app answered for it.
	 */
	public const NO_READER = 'No reader answered for this source.';

	/**
	 * Constructor.
	 *
	 * @param IEventDispatcher $dispatcher The event dispatcher.
	 * @param ObligationOverviewService $overview The overview assembler.
	 * @param IAppConfig $config App configuration.
	 * @param ContainerInterface $container The container, for OpenRegister's ObjectService.
	 * @param IAppManager $appManager Tells whether OpenRegister is installed.
	 */
	public function __construct(
		private readonly IEventDispatcher $dispatcher,
		private readonly ObligationOverviewService $overview,
		private readonly IAppConfig $config,
		private readonly ContainerInterface $container,
		private readonly IAppManager $appManager,
	) {

	}//end __construct()

	/**
	 * Read every enabled source and assemble the overview.
	 *
	 * Besides the assembled overview the answer carries `dueThisWeek`,
	 * `publishedThisMonth` and `bySource` (per source: outstanding, late and
	 * the next due date), and the obligations ordered late first, then by due
	 * date.
	 *
	 * @param DateTimeInterface|null $now The moment; defaults to now.
	 *
	 * @return array<string, mixed> The overview.
	 *
	 * @throws RuntimeException When the sources themselves cannot be read.
	 *
	 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/specs/woo-compliance/spec.md#requirement-the-overview-reads-every-registered-source-and-shows-the-ones-it-could-not-read-req-woo-001
	 */
	public function read(?DateTimeInterface $now = null): array {
		$moment = $this->moment(now: $now);
		$sources = $this->loadSources();
		$overview = $this->overview->assemble(sources: $sources, obligationsBySource: $this->answersOf(sources: $sources), now: $moment);

		return $this->summarise(overview: $overview, context: ['sources' => $sources, 'now' => $moment]);
	}//end read()

	/**
	 * The given moment, else now, in UTC.
	 *
	 * @param DateTimeInterface|null $now The moment.
	 *
	 * @return DateTimeImmutable
	 */
	private function moment(?DateTimeInterface $now): DateTimeImmutable {
		if ($now === null) {
			return new DateTimeImmutable('now', new DateTimeZone('UTC'));
		}

		return new DateTimeImmutable($now->format(DateTimeInterface::ATOM));
	}//end moment()

	/**
	 * What every enabled source answers, keyed by app id.
	 *
	 * @param array<int, array<string, mixed>> $sources The registered sources.
	 *
	 * @return array<string, array<int, array<string, mixed>>|\Throwable> The obligations, or why there are none.
	 */
	private function answersOf(array $sources): array {
		$answers = [];
		foreach ($sources as $source) {
			if ((bool)($source['enabled'] ?? true) === false) {
				continue;
			}

			$appId = (string)($source['appId'] ?? '');
			$answers[$appId] = $this->ask(appId: $appId);
		}

		return $answers;
	}//end answersOf()

	/**
	 * Ask one source for its obligations.
	 *
	 * @param string $appId The source's app id.
	 *
	 * @return array<int, array<string, mixed>>|\Throwable The obligations, or why there are none.
	 */
	private function ask(string $appId): array|\Throwable {
		try {
			$event = new ObligationsRequestedEvent(appId: $appId);
			$this->dispatcher->dispatchTyped($event);
		} catch (\Throwable $e) {
			return $e;
		}

		return ($event->getObligations() ?? new RuntimeException(self::NO_READER));
	}//end ask()

	/**
	 * Add the totals and the per-source rows the page shows.
	 *
	 * @param array<string, mixed> $overview The assembled overview.
	 * @param array{sources: array<int, array<string, mixed>>, now: DateTimeImmutable} $context The registered sources and the moment.
	 *
	 * @return array<string, mixed> The overview with its summaries.
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function summarise(array $overview, array $context): array {
		['sources' => $sources, 'now' => $now] = $context;
		$obligations = $overview['obligations'];
		$bySource = $this->outstandingBySource(obligations: $obligations, sources: $sources);

		$overview['obligations'] = $this->byUrgency(obligations: $obligations);
		$overview['dueThisWeek'] = $this->dueBy(obligations: $obligations, weekEnd: $now->add(new DateInterval('P7D')));
		$overview['publishedThisMonth'] = $this->publishedSince(
			obligations: $obligations,
			monthStart: $now->setDate((int)$now->format('Y'), (int)$now->format('m'), 1)->setTime(0, 0)
		);
		$overview['bySource'] = array_values($bySource);

		return $overview;
	}//end summarise()

	/**
	 * How many obligations are due, not late, by the end of the week.
	 *
	 * @param array<int, array<string, mixed>> $obligations The obligations.
	 * @param DateTimeImmutable $weekEnd Seven days from now.
	 *
	 * @return int
	 */
	private function dueBy(array $obligations, DateTimeImmutable $weekEnd): int {
		$count = 0;
		foreach ($obligations as $obligation) {
			if ($obligation['state'] !== 'due') {
				continue;
			}

			$due = $this->dateOf(value: $obligation['dueDate'] ?? '');
			$count += (int)($due !== null && $due <= $weekEnd);
		}

		return $count;
	}//end dueBy()

	/**
	 * How many obligations were published since the start of the month.
	 *
	 * @param array<int, array<string, mixed>> $obligations The obligations.
	 * @param DateTimeImmutable $monthStart The first of this month, at midnight.
	 *
	 * @return int
	 */
	private function publishedSince(array $obligations, DateTimeImmutable $monthStart): int {
		$count = 0;
		foreach ($obligations as $obligation) {
			if ($obligation['state'] !== 'published') {
				continue;
			}

			$publishedAt = $this->dateOf(value: $obligation['publishedAt'] ?? '');
			$count += (int)($publishedAt !== null && $publishedAt >= $monthStart);
		}

		return $count;
	}//end publishedSince()

	/**
	 * The row of every enabled source with its outstanding obligations counted in.
	 *
	 * @param array<int, array<string, mixed>> $obligations The obligations.
	 * @param array<int, array<string, mixed>> $sources The registered sources.
	 *
	 * @return array<string, array<string, mixed>> The rows, keyed by app id.
	 */
	private function outstandingBySource(array $obligations, array $sources): array {
		$bySource = $this->sourceRows(sources: $sources);
		foreach ($obligations as $obligation) {
			if ($obligation['state'] === 'published') {
				continue;
			}

			$source = $obligation['source'];
			$due = $this->dateOf(value: $obligation['dueDate'] ?? '');
			$bySource[$source] = $this->countInto(row: $bySource[$source], state: $obligation['state'], due: $due);
		}

		return $bySource;
	}//end outstandingBySource()

	/**
	 * The obligations late first, then due, unknown and published, each by due date.
	 *
	 * @param array<int, array<string, mixed>> $obligations The obligations.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function byUrgency(array $obligations): array {
		$order = ['late' => 0, 'due' => 1, 'unknown' => 2, 'published' => 3];
		usort(
			$obligations,
			fn (array $a, array $b): int => [$order[$a['state']] ?? 4, (string)($a['dueDate'] ?? '')]
				<=> [$order[$b['state']] ?? 4, (string)($b['dueDate'] ?? '')]
		);

		return $obligations;
	}//end byUrgency()

	/**
	 * An empty row per enabled source, keyed by app id.
	 *
	 * @param array<int, array<string, mixed>> $sources The registered sources.
	 *
	 * @return array<string, array<string, mixed>> The rows.
	 */
	private function sourceRows(array $sources): array {
		$rows = [];
		foreach ($sources as $source) {
			if ((bool)($source['enabled'] ?? true) === false) {
				continue;
			}

			$appId = (string)($source['appId'] ?? '');
			$rows[$appId] = $this->emptySourceRow(appId: $appId, title: (string)($source['title'] ?? $appId));
		}

		return $rows;
	}//end sourceRows()

	/**
	 * A source's row before any obligation is counted in.
	 *
	 * @param string $appId The source's app id.
	 * @param string $title The source's title.
	 *
	 * @return array<string, mixed> The row.
	 */
	private function emptySourceRow(string $appId, string $title): array {
		return [
			'appId' => $appId,
			'title' => $title,
			'outstanding' => 0,
			'late' => 0,
			'nextDue' => null,
		];
	}//end emptySourceRow()

	/**
	 * Count one outstanding obligation into its source's row.
	 *
	 * @param array<string, mixed> $row The source's row.
	 * @param string $state The obligation's state.
	 * @param DateTimeImmutable|null $due Its due date.
	 *
	 * @return array<string, mixed> The row.
	 */
	private function countInto(array $row, string $state, ?DateTimeImmutable $due): array {
		$row['outstanding']++;
		$row['late'] += (int)($state === 'late');

		$next = $this->dateOf(value: $row['nextDue']);
		if ($due !== null && ($next === null || $due < $next)) {
			$row['nextDue'] = $due->format(DateTimeInterface::ATOM);
		}

		return $row;
	}//end countInto()

	/**
	 * Read a date, or null when it cannot be read.
	 *
	 * @param mixed $value The stored value.
	 *
	 * @return DateTimeImmutable|null The date.
	 */
	private function dateOf(mixed $value): ?DateTimeImmutable {
		if (is_string($value) === false || trim($value) === '') {
			return null;
		}

		try {
			return new DateTimeImmutable($value);
		} catch (\Throwable $e) {
			return null;
		}

	}//end dateOf()

	/**
	 * The registered sources, as arrays.
	 *
	 * @return array<int, array<string, mixed>> The sources; none when the schema is not configured.
	 *
	 * @throws RuntimeException When OpenRegister cannot be asked.
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function loadSources(): array {
		$register = $this->config->getValueString('opencatalogi', 'publication_register', '');
		$schema = $this->config->getValueString('opencatalogi', 'obligation_source_schema', '');
		if ($register === '' || $schema === '') {
			return [];
		}

		if ($this->appManager->isInstalled('openregister') === false) {
			throw new RuntimeException('The obligation sources could not be read: OpenRegister is not installed');
		}

		$sources = [];
		foreach (($this->searchSources(self: ['register' => $register, 'schema' => $schema])['results'] ?? []) as $object) {
			$sources[] = $this->asArray(object: $object);
		}

		return $sources;
	}//end loadSources()

	/**
	 * Search the obligation sources in their register and schema.
	 *
	 * @param array{register: string, schema: string} $self The register and schema.
	 *
	 * @return array<string, mixed> The search answer.
	 *
	 * @throws RuntimeException When OpenRegister cannot answer.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function searchSources(array $self): array {
		try {
			return $this->container->get('OCA\OpenRegister\Service\ObjectService')->searchObjectsPaginated(
				query: ['@self' => $self, '_limit' => 200],
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable $e) {
			throw new RuntimeException('The obligation sources could not be read: ' . $e->getMessage(), 0, $e);
		}
	}//end searchSources()

	/**
	 * An OpenRegister object as a flat array of its properties.
	 *
	 * Kept beside ReadsObjectProperties on purpose: it prefers the envelope's
	 * `uuid` over its `id`, which neither asArray() nor asRecord() does.
	 *
	 * @param mixed $object The object or its array.
	 *
	 * @return array<string, mixed> The properties.
	 */
	private function asArray(mixed $object): array {
		if (is_object($object) === true && method_exists($object, 'jsonSerialize') === true) {
			$object = $object->jsonSerialize();
		}

		if (is_array($object) === false) {
			return [];
		}

		if (isset($object['object']) === true && is_array($object['object']) === true) {
			return array_merge($object['object'], ['id' => ($object['uuid'] ?? $object['id'] ?? null)]);
		}

		return $object;
	}//end asArray()
}//end class
