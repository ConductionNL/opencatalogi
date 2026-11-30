<?php

/**
 * Rewrites the public and officer pages of every publication.
 *
 * A publication's `publicUrl` and `officerUrl` are written when it is created.
 * When an administrator changes `publication_url_template` or
 * `publication_url_catalog`, every stored page may be wrong, so a queued job
 * runs this pass and saves each publication whose pages changed
 * (publication-tells-its-source, REQ-PTS-001).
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
 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IAppConfig;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * One pass over every publication, saving those whose pages changed.
 *
 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
 */
class PublicationLinksRewriteService {

	/**
	 * Publications read per page.
	 *
	 * @var integer
	 */
	public const PAGE = 100;

	/**
	 * The most pages one pass reads.
	 *
	 * @var integer
	 */
	public const MAX_PAGES = 1000;

	/**
	 * Constructor.
	 *
	 * @param PublicationLinks   $links     Builds both pages.
	 * @param ContainerInterface $container Resolves OpenRegister's object service.
	 * @param IAppConfig         $config    Names the publication register and schema.
	 * @param LoggerInterface    $logger    Records a publication that could not be rewritten.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	public function __construct(
		private readonly PublicationLinks $links,
		private readonly ContainerInterface $container,
		private readonly IAppConfig $config,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Rewrite the pages of every publication.
	 *
	 * @return array{checked: int, changed: int, failed: int} The counts.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	public function rewrite(): array {
		$counts = ['checked' => 0, 'changed' => 0, 'failed' => 0];
		$scope  = $this->rewriteScope();
		if ($scope === null) {
			return $counts;
		}

		for ($page = 1; $page <= self::MAX_PAGES; $page++) {
			$rows = $this->pageOf(scope: $scope, page: $page);
			foreach ($this->rewriteRows(scope: $scope, rows: $rows) as $outcome => $count) {
				$counts[$outcome] += $count;
			}

			if (count($rows) < self::PAGE) {
				break;
			}
		}

		return $counts;
	}//end rewrite()

	/**
	 * The publication pair and the object store a pass reads; null when there is nothing to read.
	 *
	 * @return array{objects: object, register: string, schema: string}|null The scope.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function rewriteScope(): ?array {
		$register = $this->config->getValueString('opencatalogi', 'publication_register', '');
		$schema   = $this->config->getValueString('opencatalogi', 'publication_schema', '');
		if ($register === '' || $schema === '' || $this->openRegisterAvailable() === false) {
			return null;
		}

		return [
			'objects'  => $this->container->get('OCA\OpenRegister\Service\ObjectService'),
			'register' => $register,
			'schema'   => $schema,
		];

	}//end rewriteScope()

	/**
	 * One page of publications, read past RBAC and multitenancy.
	 *
	 * @param array{objects: object, register: string, schema: string} $scope The pass scope.
	 * @param int $page The 1-based page.
	 *
	 * @return array<int, mixed> The rows.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function pageOf(array $scope, int $page): array {
		return array_values(
			(array)($scope['objects']->searchObjectsPaginated(
				query: ['@self' => ['register' => $scope['register'], 'schema' => $scope['schema']], '_limit' => self::PAGE, '_page' => $page],
				_rbac: false,
				_multitenancy: false
			)['results'] ?? [])
		);

	}//end pageOf()

	/**
	 * Rewrite the pages of one page's publications, and count what happened.
	 *
	 * @param array{objects: object, register: string, schema: string} $scope The pass scope.
	 * @param array<int, mixed> $rows The page's rows.
	 *
	 * @return array{checked: int, changed: int, failed: int} The page's counts.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function rewriteRows(array $scope, array $rows): array {
		$counts = ['checked' => 0, 'changed' => 0, 'failed' => 0];
		foreach ($rows as $row) {
			if (is_array($row) === false) {
				continue;
			}

			$counts['checked']++;
			$outcome = $this->rewriteOne(objects: $scope['objects'], row: $row, scope: $scope);
			if ($outcome !== 'unchanged') {
				$counts[$outcome]++;
			}
		}

		return $counts;

	}//end rewriteRows()

	/**
	 * Save one publication when its pages changed.
	 *
	 * @param object                                  $objects OpenRegister's object service.
	 * @param array<string, mixed>                    $row     The listed publication.
	 * @param array{register: string, schema: string} $scope   The publication register and schema.
	 *
	 * @return string `changed`, `unchanged` or `failed`.
	 */
	private function rewriteOne(object $objects, array $row, array $scope): string {
		$uuid = (string)($row['@self']['id'] ?? ($row['id'] ?? ''));
		try {
			$links = $this->links->for(uuid: $uuid, schema: $scope['schema']);
			if ($uuid === '' || ($row['publicUrl'] ?? '') === $links['publicUrl'] && ($row['officerUrl'] ?? '') === $links['officerUrl']) {
				return 'unchanged';
			}

			$data = $row;
			unset($data['@self']);
			$objects->saveObject(
				object: array_merge($data, $links),
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: $scope['register'], schema: $scope['schema']),
					uuid: $uuid
				),
				_rbac: false,
				_multitenancy: false
			);
			return 'changed';
		} catch (\Throwable $e) {
			$this->logger->warning('[PublicationLinksRewriteService] The pages of publication ' . $uuid . ' could not be rewritten: ' . $e->getMessage());
			return 'failed';
		}//end try
	}//end rewriteOne()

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
