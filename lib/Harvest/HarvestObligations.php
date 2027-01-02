<?php

/**
 * The publication obligations of harvested items, read from OpenRegister.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Harvest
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
 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/specs/woo-compliance/spec.md#requirement-harvested-items-count-as-a-source-req-woo-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use DateInterval;
use DateTimeImmutable;
use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * Every harvested item whose publication is not public yet is an obligation.
 *
 * The items are OpenRegister's sync records of the sources this app owns:
 * the latest record per harvested item, not tombstoned, that names a local
 * publication. Its due date is the publication's creation, which is the
 * item's first import, plus the source's `publishWithinDays`; without that
 * setting the due date is unknown. A public publication is a met obligation.
 * Nothing of this is stored by OpenCatalogi.
 *
 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/specs/woo-compliance/spec.md#requirement-harvested-items-count-as-a-source-req-woo-002
 */
class HarvestObligations {

	/**
	 * The source app id the obligation overview registers this reader under.
	 */
	public const SOURCE = 'harvest';

	/**
	 * The application the sources read are owned by, as HarvestFeedService stores it.
	 */
	public const APPLICATION = 'opencatalogi';

	/**
	 * The latest record statuses that name an imported publication: imported
	 * now, imported earlier and unchanged since, waiting on a collision, or
	 * kept aside a local version.
	 *
	 * @var array<int, string>
	 */
	public const COUNTED_STATUSES = ['imported', 'unchanged', 'conflict', 'shadowed'];

	/**
	 * OpenRegister's source table.
	 */
	private const SOURCE_MAPPER = 'OCA\OpenRegister\Db\SourceMapper';

	/**
	 * OpenRegister's listing parameter object, named as text so an older OpenRegister without it still loads.
	 */
	private const LIST_QUERY = 'OCA\OpenRegister\Kernel\Contracts\ListQuery';

	/**
	 * OpenRegister's sync record table.
	 */
	private const RECORD_MAPPER = 'OCA\OpenRegister\Db\SyncRecordMapper';

	/**
	 * OpenRegister's object service.
	 */
	private const OBJECT_SERVICE = 'OCA\OpenRegister\Service\ObjectService';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface               $container  Resolves OpenRegister's services.
	 * @param IAppManager                      $appManager Whether OpenRegister is installed.
	 * @param PublicationStateServiceInterface $states     Whether a publication is public.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IAppManager $appManager,
		private readonly PublicationStateServiceInterface $states,
	) {
	}//end __construct()

	/**
	 * The obligations of every OpenCatalogi source.
	 *
	 * @param DateTimeImmutable|null $now The moment the publication state is read at.
	 *
	 * @return array<int, array<string, mixed>> The obligations, as ObligationsRequestedEvent takes them.
	 *
	 * @throws RuntimeException When OpenRegister or a source's records cannot be read.
	 *
	 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/tasks.md#task-1.2
	 */
	public function read(?DateTimeImmutable $now=null): array {
		$moment = ($now ?? new DateTimeImmutable());
		$obligations = [];
		foreach ($this->sources() as $source) {
			$obligations = array_merge($obligations, $this->ofSource(source: $source, now: $moment));
		}

		return $obligations;
	}//end read()

	/**
	 * The sources this app owns.
	 *
	 * @return array<int, object> The sources.
	 *
	 * @throws RuntimeException When they cannot be read.
	 */
	private function sources(): array {
		try {
			$sources = $this->listSources(mapper: $this->service(serviceId: self::SOURCE_MAPPER));
		} catch (Throwable $e) {
			throw new RuntimeException('The harvest sources could not be read: ' . $e->getMessage(), 0, $e);
		}

		return array_values(
			array_filter(
				$sources,
				static fn (mixed $source): bool => is_object($source) === true && $source->getApplication() === self::APPLICATION
			)
		);
	}//end sources()

	/**
	 * The sources of this app, without a limit: through findList on the current OpenRegister, findAll on an older one.
	 *
	 * @param object $mapper OpenRegister's source mapper.
	 *
	 * @return array<int, object> The sources.
	 */
	private function listSources(object $mapper): array {
		$filters = ['application' => self::APPLICATION];

		if (method_exists(object_or_class: $mapper, method: 'findList') === true) {
			$query = self::LIST_QUERY;
			return array_values((array) $mapper->findList($query::unbounded(filters: $filters)));
		}

		return array_values((array) $mapper->findAll(null, null, $filters));
	}//end listSources()

	/**
	 * One source's obligations.
	 *
	 * @param object            $source The source.
	 * @param DateTimeImmutable $now    The moment.
	 *
	 * @return array<int, array<string, mixed>> The obligations.
	 *
	 * @throws RuntimeException When the source's records cannot be read.
	 */
	private function ofSource(object $source, DateTimeImmutable $now): array {
		$days        = self::publishWithinDays(config: $source->getConfig());
		$obligations = [];
		foreach ($this->records(source: $source) as $record) {
			$publication = $this->publication(uuid: (string) $record->getObjectUuid());
			if ($publication !== null) {
				$obligations[] = $this->obligation(publication: $publication, days: $days, now: $now);
			}
		}

		return $obligations;
	}//end ofSource()

	/**
	 * The source's latest records that name a publication still harvested.
	 *
	 * @param object $source The source.
	 *
	 * @return array<int, object> The records.
	 *
	 * @throws RuntimeException When they cannot be read.
	 */
	private function records(object $source): array {
		try {
			$records = $this->service(serviceId: self::RECORD_MAPPER)->findLatestBySource(sourceId: (int) $source->getId());
		} catch (Throwable $e) {
			throw new RuntimeException('The sync records of harvest feed ' . (string) $source->getTitle() . ' could not be read: ' . $e->getMessage(), 0, $e);
		}

		return array_values(array_filter($records, static fn (mixed $record): bool => self::counts(record: $record)));
	}//end records()

	/**
	 * Whether a record is an item that is harvested and has a publication here.
	 *
	 * @param mixed $record The record.
	 *
	 * @return bool True when it counts.
	 *
	 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/tasks.md#task-1.2
	 */
	public static function counts(mixed $record): bool {
		return is_object($record) === true
			&& in_array($record->getStatus(), self::COUNTED_STATUSES, true) === true
			&& $record->getTombstoned() !== true
			&& trim((string) $record->getObjectUuid()) !== '';
	}//end counts()

	/**
	 * The publication a record names, or null when it is gone.
	 *
	 * @param string $uuid The publication.
	 *
	 * @return array<string, mixed>|null The publication's properties and metadata.
	 */
	private function publication(string $uuid): ?array {
		try {
			$object = $this->service(serviceId: self::OBJECT_SERVICE)->find(id: $uuid, _rbac: false, _multitenancy: false);
		} catch (Throwable) {
			return null;
		}

		if (is_object($object) === false) {
			return null;
		}

		return $object->jsonSerialize();
	}//end publication()

	/**
	 * The obligation of one harvested publication.
	 *
	 * @param array<string, mixed> $publication The publication.
	 * @param int|null             $days        The source's term in days.
	 * @param DateTimeImmutable    $now         The moment.
	 *
	 * @return array<string, mixed> The obligation.
	 *
	 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/tasks.md#task-1.2
	 */
	public function obligation(array $publication, ?int $days, DateTimeImmutable $now): array {
		$publishedAt = '';
		if ($this->states->stateOf(publication: $publication, now: $now) === PublicationStateServiceInterface::STATE_PUBLIC) {
			$publishedAt = (string) ($publication['publicationDate'] ?? '');
		}

		return [
			'title' => (string) ($publication['title'] ?? ($publication['@self']['name'] ?? '')),
			'reference' => (string) ($publication['@self']['id'] ?? ($publication['id'] ?? '')),
			'category' => (string) ($publication['wooCategory'] ?? ''),
			'dueDate' => self::dueDate(created: ($publication['@self']['created'] ?? null), days: $days),
			'publishedAt' => $publishedAt,
		];
	}//end obligation()

	/**
	 * The source's term, a whole number of days of at least one, or null.
	 *
	 * @param mixed $config The source config.
	 *
	 * @return int|null The days.
	 *
	 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/tasks.md#task-1.2
	 */
	public static function publishWithinDays(mixed $config): ?int {
		$days = null;
		if (is_array($config) === true) {
			$days = filter_var(($config['publishWithinDays'] ?? null), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		}

		if (is_int($days) === false) {
			return null;
		}

		return $days;
	}//end publishWithinDays()

	/**
	 * The due date: the first import plus the term, or empty when either is unknown.
	 *
	 * @param mixed    $created When the publication was created, which is the item's first import.
	 * @param int|null $days    The term.
	 *
	 * @return string The ISO 8601 due date, or ''.
	 *
	 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/tasks.md#task-1.2
	 */
	public static function dueDate(mixed $created, ?int $days): string {
		if ($days === null || self::isMoment(value: $created) === false) {
			return '';
		}

		try {
			return (new DateTimeImmutable($created))->add(new DateInterval('P' . $days . 'D'))->format(DATE_ATOM);
		} catch (Throwable) {
			return '';
		}
	}//end dueDate()

	/**
	 * Whether a value is a non-blank date-time string.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool True for a non-blank string.
	 */
	private static function isMoment(mixed $value): bool {
		return is_string($value) === true && trim($value) !== '';
	}//end isMoment()

	/**
	 * One of OpenRegister's services.
	 *
	 * @param string $serviceId The service.
	 *
	 * @return object The service.
	 *
	 * @throws RuntimeException When OpenRegister is not installed.
	 */
	private function service(string $serviceId): object {
		if (in_array('openregister', $this->appManager->getInstalledApps(), true) === false) {
			throw new RuntimeException('OpenRegister is not installed.');
		}

		return $this->container->get($serviceId);
	}//end service()
}//end class
