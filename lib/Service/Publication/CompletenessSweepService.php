<?php

/**
 * Re-evaluates publications that became public, or stopped being public, by date.
 *
 * A scheduled publication becomes public when its publication date passes,
 * without anyone writing it, so no save evaluates it. This pass finds the
 * publications whose publication or depublication date passed since the
 * previous pass, evaluates them, and saves those whose completeness changed.
 * The save is an ordinary OpenRegister update, so a source system subscribed
 * to the move to complete is told (publication-tells-its-source, REQ-PTS-002).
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
 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-records-whether-it-is-complete-and-public-req-pts-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use DateTimeImmutable;
use DateTimeInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IAppConfig;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * One sweep over the publications whose dates passed in a window.
 *
 * @phpstan-type SweepScope array{
 *     objects: object,
 *     register: string,
 *     schema: string,
 *     since: DateTimeInterface,
 *     now: DateTimeInterface
 * }
 *
 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-records-whether-it-is-complete-and-public-req-pts-002
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) the dependencies are the class job (opencatalogi main-green 2026-12-23)
 */
class CompletenessSweepService {

	/**
	 * Publications read per page.
	 *
	 * @var integer
	 */
	public const PAGE = 100;

	/**
	 * The most pages one sweep reads.
	 *
	 * @var integer
	 */
	public const MAX_PAGES = 100;

	/**
	 * The dates whose passing changes whether a publication is public.
	 *
	 * @var array<int, string>
	 */
	private const DATES = ['publicationDate', 'depublicationDate'];

	/**
	 * Constructor.
	 *
	 * @param CompletenessService $completeness Evaluates a publication.
	 * @param ContainerInterface  $container    Resolves OpenRegister's object service.
	 * @param IAppConfig          $config       Names the publication register and schema.
	 * @param LoggerInterface     $logger       Records a publication that could not be swept.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-records-whether-it-is-complete-and-public-req-pts-002
	 */
	public function __construct(
		private readonly CompletenessService $completeness,
		private readonly ContainerInterface $container,
		private readonly IAppConfig $config,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Re-evaluate every publication whose publication or depublication date lies in (since, now].
	 *
	 * @param DateTimeInterface $since The previous pass.
	 * @param DateTimeInterface $now   This pass.
	 *
	 * @return array{checked: int, changed: int, failed: int} The counts.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-records-whether-it-is-complete-and-public-req-pts-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 */
	public function sweep(DateTimeInterface $since, DateTimeInterface $now): array {
		$counts = ['checked' => 0, 'changed' => 0, 'failed' => 0];
		$scope  = $this->sweepScope(since: $since, now: $now);
		if ($scope === null) {
			return $counts;
		}

		for ($page = 1; $page <= self::MAX_PAGES; $page++) {
			$rows = $this->page(scope: $scope, page: $page);
			$counts = $this->tallied(counts: $counts, rows: $rows, scope: $scope);
			if (count($rows) < self::PAGE) {
				break;
			}
		}

		return $counts;
	}//end sweep()

	/**
	 * The running counts with one page of rows added.
	 *
	 * @param array<string, int> $counts The counts so far.
	 * @param array              $rows   The page of rows.
	 * @param array              $scope  The sweep scope.
	 *
	 * @return array<string, int> The counts.
	 */
	private function tallied(array $counts, array $rows, array $scope): array {
		foreach ($this->sweepRows(rows: $rows, scope: $scope) as $count => $added) {
			$counts[$count] += $added;
		}

		return $counts;
	}//end tallied()

	/**
	 * What one sweep reads: the object service, the publication register and schema, and its window; null when unconfigured or OpenRegister is missing.
	 *
	 * @param DateTimeInterface $since The previous pass.
	 * @param DateTimeInterface $now   This pass.
	 *
	 * @return array{objects: object, register: string, schema: string, since: DateTimeInterface, now: DateTimeInterface}|null The scope.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-records-whether-it-is-complete-and-public-req-pts-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 */
	private function sweepScope(DateTimeInterface $since, DateTimeInterface $now): ?array {
		$register = $this->config->getValueString('opencatalogi', 'publication_register', '');
		$schema   = $this->config->getValueString('opencatalogi', 'publication_schema', '');
		if ($register === '' || $schema === '' || $this->openRegisterAvailable() === false) {
			return null;
		}

		return [
			'objects'  => $this->container->get('OCA\OpenRegister\Service\ObjectService'),
			'register' => $register,
			'schema'   => $schema,
			'since'    => $since,
			'now'      => $now,
		];
	}//end sweepScope()

	/**
	 * Re-evaluate the publications of one page whose date passed, and count them.
	 *
	 * @param array<int, mixed> $rows The page.
	 * @param array<string, mixed> $scope The ObjectService, register, schema and the window.
	 *
	 * @return array{checked: int, changed: int, failed: int} The counts of this page.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-records-whether-it-is-complete-and-public-req-pts-002
	 */
	private function sweepRows(array $rows, array $scope): array {
		$counts = ['checked' => 0, 'changed' => 0, 'failed' => 0];
		foreach ($rows as $row) {
			if (is_array($row) === false || $this->datePassed(publication: $row, scope: $scope) === false) {
				continue;
			}

			$counts['checked']++;
			$outcome = $this->refresh(scope: $scope, id: $this->idOf(row: $row));
			if ($outcome !== 'unchanged') {
				$counts[$outcome]++;
			}
		}

		return $counts;
	}//end sweepRows()

	/**
	 * Re-evaluate one publication after its files changed, and save it when its completeness changed.
	 *
	 * The file publish and withdraw paths call this after they act, because
	 * sharing or withdrawing a file writes no publication, so no save
	 * evaluates it (REQ-PTS-002). A publication that cannot be evaluated is
	 * left as stored.
	 *
	 * @param string $id The publication's uuid.
	 *
	 * @return string `changed`, `unchanged`, `failed`, or `skipped` when no publication register, schema or OpenRegister is configured.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-records-whether-it-is-complete-and-public-req-pts-002
	 */
	public function reevaluate(string $id): string {
		$register = $this->config->getValueString('opencatalogi', 'publication_register', '');
		$schema   = $this->config->getValueString('opencatalogi', 'publication_schema', '');
		if ($id === '' || $register === '' || $schema === '' || $this->openRegisterAvailable() === false) {
			return 'skipped';
		}

		return $this->refresh(scope: $this->singleScope(register: $register, schema: $schema), id: $id);
	}//end reevaluate()

	/**
	 * The scope for re-evaluating one publication right now.
	 *
	 * @param string $register The publication register.
	 * @param string $schema   The publication schema.
	 *
	 * @return array The scope.
	 */
	private function singleScope(string $register, string $schema): array {
		$now = new DateTimeImmutable();

		return [
			'objects'  => $this->container->get('OCA\OpenRegister\Service\ObjectService'),
			'register' => $register,
			'schema'   => $schema,
			'since'    => $now,
			'now'      => $now,
		];
	}//end singleScope()

	/**
	 * One page of publications.
	 *
	 * @param SweepScope $scope The sweep's object service, register, schema and window.
	 * @param int $page The page, from 1.
	 *
	 * @return array<int, mixed> The rows.
	 */
	private function page(array $scope, int $page): array {
		$result = $scope['objects']->searchObjectsPaginated(
			query: [
				'@self'  => ['register' => $scope['register'], 'schema' => $scope['schema']],
				'_limit' => self::PAGE,
				'_page'  => $page,
			],
			_rbac: false,
			_multitenancy: false
		);

		return array_values((array)($result['results'] ?? []));
	}//end page()

	/**
	 * Evaluate one publication and save it when its completeness changed.
	 *
	 * @param SweepScope $scope The sweep's object service, register, schema and window.
	 * @param string $id The publication's uuid.
	 *
	 * @return string `changed`, `unchanged` or `failed`.
	 */
	private function refresh(array $scope, string $id): string {
		['objects' => $objects, 'register' => $register, 'schema' => $schema] = $scope;
		try {
			$options = new ObjectFindOptions(register: $register, schema: $schema);
			$entity = $objects->find(id: $id, options: $options, _rbac: false, _multitenancy: false);
			if ($entity instanceof ObjectEntity === false) {
				return 'failed';
			}

			return $this->sweepEntity(scope: $scope, entity: $entity, id: $id);
		} catch (\Throwable $e) {
			$this->logger->warning('[CompletenessSweepService] Publication ' . $id . ' could not be swept: ' . $e->getMessage());
			return 'failed';
		}//end try
	}//end refresh()

	/**
	 * Re-evaluate one publication and save it when its completeness changed.
	 *
	 * @param array<string, mixed> $scope  The sweep scope (objects, register, schema, now).
	 * @param ObjectEntity         $entity The publication.
	 * @param string               $id     The publication uuid.
	 *
	 * @return string 'changed' or 'unchanged'.
	 */
	private function sweepEntity(array $scope, ObjectEntity $entity, string $id): string {
		['objects' => $objects, 'register' => $register, 'schema' => $schema, 'now' => $now] = $scope;
		$data  = (array)$entity->getObject();
		$value = $this->completeness->evaluate(publication: $data, object: $entity, now: $now);
		if ($value === ($data['completeness'] ?? CompletenessService::INCOMPLETE)) {
			return 'unchanged';
		}

		$objects->saveObject(
			object: array_merge($data, $this->completeness->propertiesFor(value: $value, previous: $data, now: $now)),
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: $register, schema: $schema), uuid: $id),
			_rbac: false,
			_multitenancy: false
		);
		return 'changed';
	}//end sweepEntity()

	/**
	 * Whether the publication's publication or depublication date lies in (since, now].
	 *
	 * @param array<string, mixed> $publication The publication.
	 * @param SweepScope $scope The sweep's window: `since` the previous pass, `now` this pass.
	 *
	 * @return bool
	 */
	private function datePassed(array $publication, array $scope): bool {
		foreach (self::DATES as $field) {
			if (self::momentPassed(value: ($publication[$field] ?? null), scope: $scope) === true) {
				return true;
			}
		}

		return false;
	}//end datePassed()

	/**
	 * Whether a stored date is a readable date in (since, now].
	 *
	 * @param mixed      $value The stored date.
	 * @param SweepScope $scope The sweep's window: `since` the previous pass, `now` this pass.
	 *
	 * @return bool False for a missing, blank or unreadable date.
	 */
	private static function momentPassed(mixed $value, array $scope): bool {
		if (is_string($value) === false || trim($value) === '') {
			return false;
		}

		try {
			$moment = new DateTimeImmutable($value);
		} catch (\Exception) {
			return false;
		}

		return $moment > $scope['since'] && $moment <= $scope['now'];
	}//end momentPassed()

	/**
	 * The uuid of a listed publication.
	 *
	 * @param array<string, mixed> $row The row.
	 *
	 * @return string The uuid.
	 */
	private function idOf(array $row): string {
		return (string)($row['@self']['id'] ?? ($row['id'] ?? ''));
	}//end idOf()

	/**
	 * Whether OpenRegister's object service can be resolved (ADR-083: established before the lookup).
	 *
	 * @return bool
	 */
	private function openRegisterAvailable(): bool {
		return class_exists('OCA\OpenRegister\Service\ObjectService') === true
			&& $this->container->has('OCA\OpenRegister\Service\ObjectService') === true;
	}//end openRegisterAvailable()
}//end class
