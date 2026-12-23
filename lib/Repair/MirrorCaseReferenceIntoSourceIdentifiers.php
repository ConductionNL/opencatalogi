<?php

/**
 * OpenCatalogi repair step: mirror each stored publication's case reference into its source identifiers.
 *
 * @category Repair
 * @package  OCA\OpenCatalogi\Repair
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
 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-a-publication-carries-its-source-identifiers-searchable-req-prs-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Repair;

use OCA\OpenCatalogi\Service\Publication\PublicationLinkRules;
use OCA\OpenCatalogi\Service\Publication\RequiredToPublish;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;

/**
 * Once for every stored publication, the same mirror the pre-save listener applies to new saves.
 *
 * Idempotent: a publication whose case reference is already an entry is not
 * written, so a second run changes nothing. Never removes an entry.
 *
 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-a-publication-carries-its-source-identifiers-searchable-req-prs-003
 */
class MirrorCaseReferenceIntoSourceIdentifiers implements IRepairStep {

	/**
	 * How many publications one search page reads.
	 */
	private const PAGE_SIZE = 500;

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $config App configuration naming the publication register and schema.
	 * @param ContainerInterface $container Server container for resolving OpenRegister.
	 */
	public function __construct(
		private readonly IAppConfig $config,
		private readonly ContainerInterface $container,
	) {

	}//end __construct()

	/**
	 * The step's name in the upgrade output.
	 *
	 * @return string The name.
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-a-publication-carries-its-source-identifiers-searchable-req-prs-003
	 */
	public function getName(): string {
		return 'Add the case reference of every publication to its source identifiers';
	}//end getName()

	/**
	 * Mirror the case reference of every stored publication that lacks the entry.
	 *
	 * @param IOutput $output The upgrade output.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-a-publication-carries-its-source-identifiers-searchable-req-prs-003
	 */
	public function run(IOutput $output): void {
		$register = $this->config->getValueString('opencatalogi', 'publication_register', '');
		$schema = $this->config->getValueString('opencatalogi', 'publication_schema', '');
		if ($register === '' || $schema === '') {
			$output->info('No publication register and schema configured; no source identifiers written');
			return;
		}

		$objects = $this->objectService();
		if ($objects === null) {
			$output->warning('OpenRegister is not available; no source identifiers written');
			return;
		}

		$counts = $this->mirrorAll(objects: $objects, scope: ['register' => $register, 'schema' => $schema]);
		$this->report(output: $output, counts: $counts);
	}//end run()

	/**
	 * Tell what was mirrored and what could not be saved.
	 *
	 * @param IOutput                         $output The repair output.
	 * @param array{written: int, failed: int} $counts How many publications were written, and how many could not be saved.
	 *
	 * @return void
	 */
	private function report(IOutput $output, array $counts): void {
		$output->info('Case reference added to the source identifiers of ' . $counts['written'] . ' publication(s)');
		if ($counts['failed'] > 0) {
			$output->warning('Source identifiers of ' . $counts['failed'] . ' publication(s) could not be saved; they are mirrored on their next save');
		}
	}//end report()

	/**
	 * Mirror the case reference on every publication, page by page.
	 *
	 * @param object $objects OpenRegister's object service.
	 * @param array  $scope   The publication `register` and `schema`.
	 *
	 * @return array{written: int, failed: int} How many publications were written, and how many could not be saved.
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-a-publication-carries-its-source-identifiers-searchable-req-prs-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function mirrorAll(object $objects, array $scope): array {
		$written = 0;
		$failed = 0;
		$page = 1;
		$source = ['objects' => $objects, 'scope' => $scope];
		do {
			$result = $this->fetchPage(source: $source, page: $page);
			$counts = $this->mirrorPage(source: $source, results: ($result['results'] ?? []));
			$written += $counts['written'];
			$failed += $counts['failed'];

			$page++;
		} while ($page <= (int)($result['pages'] ?? 1));

		return ['written' => $written, 'failed' => $failed];
	}//end mirrorAll()

	/**
	 * Fetch one page of publications, unrestricted by RBAC and tenancy.
	 *
	 * @param array $source OpenRegister's object service (`objects`) and the publication `register` and `schema` (`scope`).
	 * @param int   $page   The page number.
	 *
	 * @return array The paginated result.
	 */
	private function fetchPage(array $source, int $page): array {
		return $source['objects']->searchObjectsPaginated(
			query: ['@self' => $source['scope'], '_limit' => self::PAGE_SIZE, '_page' => $page],
			_rbac: false,
			_multitenancy: false
		);
	}//end fetchPage()

	/**
	 * Mirror every publication of one page; one that cannot be saved is counted, not thrown.
	 *
	 * @param array $source  OpenRegister's object service (`objects`) and the publication `register` and `schema` (`scope`).
	 * @param mixed $results The page's publications.
	 *
	 * @return array{written: int, failed: int} Counts for this page.
	 */
	private function mirrorPage(array $source, mixed $results): array {
		$written = 0;
		$failed = 0;
		foreach ($results as $object) {
			try {
				$written += $this->mirror(objects: $source['objects'], object: $object, scope: $source['scope']);
			} catch (\Throwable $e) {
				// One publication that cannot be saved must not abort the upgrade;
				// the pre-save listener mirrors its entry on its next save.
				$failed++;
			}
		}

		return ['written' => $written, 'failed' => $failed];
	}//end mirrorPage()

	/**
	 * Write one publication's mirrored identifiers when it lacks the entry.
	 *
	 * A legacy publication that misses a field now required to publish is saved with that gap recorded.
	 *
	 * @param object $objects OpenRegister's ObjectService.
	 * @param mixed $object The stored publication.
	 * @param array{register: string, schema: string} $scope The publication register and schema.
	 *
	 * @return int 1 when written, else 0.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-required-at-publish/design.md#d2-existing-publications
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 * @SuppressWarnings(PHPMD.StaticAccess) RequiredToPublish::recordGaps() is a pure record transform.
	 */
	private function mirror(object $objects, mixed $object, array $scope): int {
		if (is_object($object) === true && method_exists($object, 'jsonSerialize') === true) {
			$object = $object->jsonSerialize();
		}

		if (is_array($object) === false) {
			return 0;
		}

		$identifiers = (new PublicationLinkRules())->withMirroredCaseReference(data: $object);
		if ($identifiers === null) {
			return 0;
		}

		$object['sourceIdentifiers'] = $identifiers;
		self::save(objects: $objects, write: ['publication' => RequiredToPublish::recordGaps(publication: $object), 'scope' => $scope]);

		return 1;
	}//end mirror()

	/**
	 * Save a publication with its mirrored identifiers in its register and schema, RBAC off.
	 *
	 * @param object               $objects OpenRegister's ObjectService.
	 * @param array<string, mixed> $write   The publication (`publication`) and its register and schema (`scope`).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function save(object $objects, array $write): void {
		$publication = $write['publication'];
		$objects->saveObject(
			object: $publication,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $write['scope']['register'], schema: $write['scope']['schema']),
				uuid: (string)($publication['id'] ?? $publication['@self']['id'] ?? '')
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end save()

	/**
	 * OpenRegister's ObjectService, or null when OpenRegister is missing.
	 *
	 * @return object|null The service.
	 */
	private function objectService(): ?object {
		try {
			return $this->container->get('OCA\OpenRegister\Service\ObjectService');
		} catch (\Throwable $e) {
			return null;
		}
	}//end objectService()
}//end class
