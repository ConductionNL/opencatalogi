<?php

/**
 * OpenCatalogi SuggestPublicationMetadata job
 *
 * Runs the rules floor for one newly created publication, after its save.
 *
 * @category BackgroundJob
 * @package  OCA\OpenCatalogi\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\BackgroundJob;

use OCA\OpenCatalogi\Contract\OpenRegisterServicesInterface;
use OCA\OpenCatalogi\Service\ReadsObjectProperties;
use OCA\OpenCatalogi\Contract\MetadataRuleSuggesterInterface;
use OCA\OpenCatalogi\Contract\MetadataSuggestionStoreInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * The rules floor for one publication (design D2), queued so the save does not wait.
 *
 * The argument names the publication: `register`, `schema` and `id`. The job
 * reads what the instance knows around it (its schema's slug, the
 * organisation of the catalogue it sits in, the suggestions it already has),
 * asks MetadataSuggestionService for proposals and stores each as a
 * pending suggestion. Nothing is written to the publication itself.
 */
class SuggestPublicationMetadata extends QueuedJob {
	use ReadsObjectProperties;

	/**
	 * The most catalogues read to find the one a publication sits in.
	 *
	 * @var int
	 */
	private const CATALOG_PAGE = 200;

	/**
	 * Constructor.
	 *
	 * @param ITimeFactory $time The clock.
	 * @param MetadataRuleSuggesterInterface $suggestions The rules floor.
	 * @param MetadataSuggestionStoreInterface $store Where suggestions are stored.
	 * @param OpenRegisterServicesInterface $openRegister OpenRegister's services.
	 * @param IAppConfig $config Holds the catalogue register and schema.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		ITimeFactory $time,
		private readonly MetadataRuleSuggesterInterface $suggestions,
		private readonly MetadataSuggestionStoreInterface $store,
		private readonly OpenRegisterServicesInterface $openRegister,
		private readonly IAppConfig $config,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(time: $time);

	}//end __construct()

	/**
	 * Propose and store the missing Woo metadata of one publication.
	 *
	 * @param mixed $argument `register`, `schema` and `id` of the publication.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-missing-woo-metadata-is-proposed-from-data-the-instance-holds-req-wms-001
	 */
	protected function run($argument): void {
		$ref = $this->publicationRef(argument: $argument);
		if ($ref === null || $this->store->isConfigured() === false) {
			return;
		}

		$id = $ref[2];
		try {
			$this->suggestFor(ref: $ref);
		} catch (\Throwable $e) {
			$this->logger->error(
				message: '[SuggestPublicationMetadata] no suggestions for ' . $id . ': ' . $e->getMessage(),
				context: ['exception' => $e]
			);
		}

	}//end run()

	/**
	 * The publication's register, schema and id from the job argument, null when one is missing.
	 *
	 * @param mixed $argument `register`, `schema` and `id` of the publication.
	 *
	 * @return array{0: string, 1: string, 2: string}|null The register, schema and id.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-missing-woo-metadata-is-proposed-from-data-the-instance-holds-req-wms-001
	 */
	private function publicationRef($argument): ?array {
		$ref = [
			(string)($argument['register'] ?? ''),
			(string)($argument['schema'] ?? ''),
			(string)($argument['id'] ?? ''),
		];
		if (in_array('', $ref, true) === true) {
			return null;
		}

		return $ref;
	}//end publicationRef()

	/**
	 * Read the publication and its surroundings, then store each proposal.
	 *
	 * @param array{0: string, 1: string, 2: string} $ref The publication's register id, schema id and uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-missing-woo-metadata-is-proposed-from-data-the-instance-holds-req-wms-001
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function suggestFor(array $ref): void {
		[$register, $schema, $id] = $ref;
		$publication = $this->asArray(
			object: $this->openRegister->objectService()->find(id: $id, register: $register, schema: $schema)
		);
		if ($publication === []) {
			return;
		}

		$context = [
			'schemaSlug' => $this->schemaSlug(schema: $schema),
			'catalogOrganization' => $this->catalogOrganisation(schema: $schema),
			'existing' => $this->store->forPublication(publicationId: $id),
		];

		foreach ($this->suggestions->suggestFromRules(publication: $publication, context: $context) as $proposal) {
			$this->store->create(proposal: $proposal, publicationId: $id);
		}
	}//end suggestFor()

	/**
	 * The slug of the publication's schema, null when it cannot be read.
	 *
	 * @param string $schema The schema id.
	 *
	 * @return string|null The slug.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-missing-woo-metadata-is-proposed-from-data-the-instance-holds-req-wms-001
	 */
	private function schemaSlug(string $schema): ?string {
		try {
			$slug = $this->openRegister
				->installedService('OCA\OpenRegister\Db\SchemaMapper', 'OpenRegister schemas are not available.')
				->find((int)$schema)
				->getSlug();
		} catch (\Throwable $e) {
			return null;
		}

		if (is_string($slug) === false || $slug === '') {
			return null;
		}

		return $slug;
	}//end schemaSlug()

	/**
	 * The organisation of the first catalogue that lists the schema, null when none does or it cannot be read.
	 *
	 * @param string $schema The schema id.
	 *
	 * @return array{id: string, name: mixed, tooiIdentifier: mixed}|null The organisation.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-missing-woo-metadata-is-proposed-from-data-the-instance-holds-req-wms-001
	 */
	private function catalogOrganisation(string $schema): ?array {
		foreach ($this->catalogRows() as $row) {
			$catalog = $this->asArray(object: $row);
			$schemas = array_map('strval', (array)($catalog['schemas'] ?? []));
			$organisation = (string)($catalog['organization'] ?? '');
			if ($organisation !== '' && in_array($schema, $schemas, true) === true) {
				return $this->organisation(uuid: $organisation);
			}
		}

		return null;
	}//end catalogOrganisation()

	/**
	 * The first page of catalogues, empty when the catalogue register is not configured or cannot be read.
	 *
	 * @return array<int, mixed> The catalogue rows.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-missing-woo-metadata-is-proposed-from-data-the-instance-holds-req-wms-001
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function catalogRows(): array {
		$catalogRegister = trim($this->config->getValueString('opencatalogi', 'catalog_register', ''));
		$catalogSchema = trim($this->config->getValueString('opencatalogi', 'catalog_schema', ''));
		if ($catalogRegister === '' || $catalogSchema === '') {
			return [];
		}

		try {
			return $this->firstCatalogPage(target: ['register' => $catalogRegister, 'schema' => $catalogSchema]);
		} catch (\Throwable $e) {
			return [];
		}
	}//end catalogRows()

	/**
	 * The first page of catalogues in the register and schema, read past RBAC.
	 *
	 * @param array{register: string, schema: string} $target The catalogue register and schema.
	 *
	 * @return array<int, mixed> The catalogue rows.
	 *
	 * @throws \Throwable When OpenRegister cannot be read.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-missing-woo-metadata-is-proposed-from-data-the-instance-holds-req-wms-001
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function firstCatalogPage(array $target): array {
		$result = $this->openRegister->objectService()->searchObjectsPaginated(
			query: ['@self' => $target, '_limit' => self::CATALOG_PAGE],
			_rbac: false,
			_multitenancy: false
		);

		return (array)($result['results'] ?? []);
	}//end firstCatalogPage()

	/**
	 * One OpenRegister organisation, null when it cannot be read.
	 *
	 * @param string $uuid The organisation uuid.
	 *
	 * @return array{id: string, name: mixed, tooiIdentifier: mixed}|null The organisation.
	 */
	private function organisation(string $uuid): ?array {
		try {
			$found = $this->openRegister
				->installedService('OCA\OpenRegister\Db\OrganisationMapper', 'OpenRegister organisations are not available.')
				->findByUuidFollowingMerge($uuid);
		} catch (\Throwable $e) {
			return null;
		}

		return ['id' => $uuid, 'name' => $found->getName(), 'tooiIdentifier' => $found->getTooi()];
	}//end organisation()
}//end class
