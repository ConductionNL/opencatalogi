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
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function rewrite(): array {
		$scope = $this->publicationScope();
		if ($scope === null) {
			return ['checked' => 0, 'changed' => 0, 'failed' => 0];
		}

		return $this->rewriteScope(scope: $scope);
	}//end rewrite()

	/**
	 * Rewrite the publications of the scope, page by page, up to the page cap.
	 *
	 * @param array{register: string, schema: string} $scope The publication scope.
	 *
	 * @return array{checked: int, changed: int, failed: int} The counts.
	 */
	private function rewriteScope(array $scope): array {
		$counts  = ['checked' => 0, 'changed' => 0, 'failed' => 0];
		$objects = $this->container->get('OCA\OpenRegister\Service\ObjectService');
		for ($page = 1; $page <= self::MAX_PAGES; $page++) {
			$rows = $this->publicationPage(objects: $objects, query: ['@self' => $scope, '_limit' => self::PAGE, '_page' => $page]);
			$counts = $this->rewritePage(page: ['objects' => $objects, 'rows' => $rows, 'scope' => $scope], counts: $counts);
			if (count($rows) < self::PAGE) {
				break;
			}
		}

		return $counts;
	}//end rewriteScope()

	/**
	 * Rewrite every publication row of one page and add the outcomes to the counts.
	 *
	 * @param array{objects: object, rows: array<int, mixed>, scope: array<string, mixed>} $page   The object service, the page's rows and the publication scope.
	 * @param array{checked: int, changed: int, failed: int}                               $counts The counts so far.
	 *
	 * @return array{checked: int, changed: int, failed: int} The counts.
	 */
	private function rewritePage(array $page, array $counts): array {
		foreach (array_filter($page['rows'], 'is_array') as $row) {
			$counts = $this->counted(counts: $counts, outcome: $this->rewriteOne(objects: $page['objects'], job: ['row' => $row, 'scope' => $page['scope']]));
		}

		return $counts;
	}//end rewritePage()

	/**
	 * The publication register and schema, or null when either is unset or OpenRegister is absent.
	 *
	 * @return array{register: string, schema: string}|null The scope.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function publicationScope(): ?array {
		$register = $this->config->getValueString('opencatalogi', 'publication_register', '');
		$schema   = $this->config->getValueString('opencatalogi', 'publication_schema', '');
		if ($register === '' || $schema === '' || $this->openRegisterAvailable() === false) {
			return null;
		}

		return ['register' => $register, 'schema' => $schema];
	}//end publicationScope()

	/**
	 * One page of publications, as listed (rows that are not arrays included, so the page size stays honest).
	 *
	 * @param object               $objects OpenRegister's object service.
	 * @param array<string, mixed> $query   The page's query.
	 *
	 * @return array<int, mixed> The listed rows.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function publicationPage(object $objects, array $query): array {
		return array_values(
			(array)($objects->searchObjectsPaginated(query: $query, _rbac: false, _multitenancy: false)['results'] ?? [])
		);
	}//end publicationPage()

	/**
	 * The counts with one more publication checked and its outcome counted.
	 *
	 * @param array{checked: int, changed: int, failed: int} $counts  The counts so far.
	 * @param string                                         $outcome `changed`, `unchanged` or `failed`.
	 *
	 * @return array{checked: int, changed: int, failed: int} The counts.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function counted(array $counts, string $outcome): array {
		$counts['checked']++;
		if ($outcome !== 'unchanged') {
			$counts[$outcome]++;
		}

		return $counts;
	}//end counted()

	/**
	 * Save one publication when its pages changed.
	 *
	 * @param object                                                                       $objects OpenRegister's object service.
	 * @param array{row: array<string, mixed>, scope: array{register: string, schema: string}} $job     The publication and its pair.
	 *
	 * @return string `changed`, `unchanged` or `failed`.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	private function rewriteOne(object $objects, array $job): string {
		$row = $job['row'];
		$uuid = (string)($row['@self']['id'] ?? ($row['id'] ?? ''));
		try {
			$links = $this->links->for(uuid: $uuid, schema: $job['scope']['schema']);
			if ($uuid === '' || ($row['publicUrl'] ?? '') === $links['publicUrl'] && ($row['officerUrl'] ?? '') === $links['officerUrl']) {
				return 'unchanged';
			}

			$this->saveWithLinks(objects: $objects, row: $row, links: $links, target: ['scope' => $job['scope'], 'uuid' => $uuid]);
			return 'changed';
		} catch (\Throwable $e) {
			$this->logger->warning('[PublicationLinksRewriteService] The pages of publication ' . $uuid . ' could not be rewritten: ' . $e->getMessage());
			return 'failed';
		}//end try
	}//end rewriteOne()

	/**
	 * Save the publication with its page links replaced, without RBAC.
	 *
	 * @param object                                                         $objects OpenRegister's object service.
	 * @param array<string, mixed>                                           $row     The publication as read.
	 * @param array{publicUrl: string, officerUrl: string}                   $links   Its page links.
	 * @param array{scope: array{register: string, schema: string}, uuid: string} $target  Where it is stored.
	 *
	 * @return void
	 */
	private function saveWithLinks(object $objects, array $row, array $links, array $target): void {
		$data = $row;
		unset($data['@self']);
		$objects->saveObject(
			object: array_merge($data, $links),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $target['scope']['register'], schema: $target['scope']['schema']),
				uuid: $target['uuid']
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end saveWithLinks()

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
