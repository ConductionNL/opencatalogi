<?php

/**
 * The first-time-setup status the wizard reads.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller\Setup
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
 * @spec openspec/specs/first-time-setup/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller\Setup;

use OCA\OpenCatalogi\Contract\AppIdentity;
use OCA\OpenCatalogi\Contract\DemoDataServiceInterface;
use OCA\OpenCatalogi\Contract\DirectoryServiceInterface;
use OCP\IAppConfig;

/**
 * Derives the status of every setup step from real app-config and object state.
 *
 * @spec openspec/specs/first-time-setup/spec.md
 */
class SetupStatusReport {
	/**
	 * Constructor.
	 *
	 * @param IAppConfig $config App configuration.
	 * @param DemoDataServiceInterface $demoDataService Demo dataset import, for the dataset choices.
	 * @param DirectoryServiceInterface $directoryService Directory service, for the default directory URL.
	 * @param SetupCatalogSteps $catalogSteps Register and catalog state.
	 */
	public function __construct(
		private readonly IAppConfig $config,
		private readonly DemoDataServiceInterface $demoDataService,
		private readonly DirectoryServiceInterface $directoryService,
		private readonly SetupCatalogSteps $catalogSteps,
	) {
	}//end __construct()

	/**
	 * The first-time-setup status: `{ version, completed, registersReady, datasets, steps }`.
	 *
	 * Each step's `done` is computed from real state. It exposes only booleans
	 * and the dataset choices, no sensitive values.
	 *
	 * @return array<string, mixed> The status payload.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md#requirement-setup-server-contract-endpoints-onb-005
	 * @spec openspec/changes/wizard-dataset-card-load/specs/first-time-setup/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function payload(): array {
		$registersWired = $this->catalogSteps->registersConfigured();
		$steps = $this->steps();
		return [
			'version' => SetupCatalogSteps::SETUP_VERSION,
			'completed' => $steps['done']['done'],
			'registersReady' => $registersWired,
			// The choice step reads its options from here: it declares
			// `optionsSource: datasets` and no options of its own, so a
			// dataset missing from this list is a dataset nobody can pick.
			'datasets' => $this->demoDataService->listChoices(),
			'steps' => $steps,
		];

	}//end payload()

	/**
	 * Each wizard step and whether it is done: exactly the ids of
	 * `manifest.setup.steps`, since a step the server never reports stays open
	 * and reopens the wizard.
	 *
	 * Completed (`done`) = every gating (required) step is satisfied. The
	 * optional federation step never blocks completion. The register check is
	 * not a wizard step any more: the admin settings page re-imports the
	 * configuration (wizard-dataset-card-load), and `registersReady` reports its
	 * state as information.
	 *
	 * The sync-all-directories step is idempotent maintenance work: it just
	 * re-hits every registered peer. Rather than track "last synced at" in a
	 * separate config key, it is done as soon as connect-federation is, because
	 * that guarantees at least one sync happened. The wizard never gates
	 * completion on it, so the false-then-true window is only cosmetic.
	 *
	 * @return array<string, array{done: bool}> The steps.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function steps(): array {
		$scopeChosen = ($this->config->getValueString(AppIdentity::APP_ID, 'default_catalog_scope', '') !== '');
		$catalogReady = $this->catalogSteps->catalogExists();
		$federationDone = $this->federationDealtWith();
		return [
			'welcome' => ['done' => true],
			'demo-data' => ['done' => $this->demoDataDealtWith()],
			'catalog-scope' => ['done' => $scopeChosen],
			'create-catalog' => ['done' => $catalogReady],
			'connect-federation' => ['done' => $federationDone],
			'sync-all-directories' => ['done' => $federationDone],
			'done' => ['done' => ($scopeChosen === true && $catalogReady === true)],
		];
	}//end steps()

	/**
	 * Whether the demo-data step is DEALT WITH, not whether demo objects exist:
	 * an operator who declines demo data has finished the step, and re-offering
	 * it on every visit would make "no thanks" impossible to express. A pick
	 * without a load still counts: a wizard that predates `loadAction` can only
	 * record the pick.
	 *
	 * @return bool Whether the step is done.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function demoDataDealtWith(): bool {
		$decided = ($this->config->getValueString(AppIdentity::APP_ID, SetupDemoDataSteps::DEMO_DATA_DECIDED_KEY, '') !== '');
		$picked = $this->config->getValueString(AppIdentity::APP_ID, SetupDemoDataSteps::DATASET_KEY, '');
		return $decided === true || $picked !== '';
	}//end demoDataDealtWith()

	/**
	 * Whether the federation step is DEALT WITH: the operator either connected to
	 * the default directory or chose not to. Declining counts as done, so an
	 * operator who does not federate is not sent back to the wizard on every visit.
	 *
	 * @return bool Whether the step is done.
	 *
	 * @spec openspec/changes/federation-step-can-be-declined/specs/first-time-setup/spec.md
	 */
	private function federationDealtWith(): bool {
		$declined = ($this->config->getValueString(AppIdentity::APP_ID, SetupFederationSteps::FEDERATION_DECIDED_KEY, '') !== '');
		return $declined === true || $this->defaultDirectorySubscribed();
	}//end federationDealtWith()

	/**
	 * Whether the default national directory is already a known listing.
	 *
	 * @return boolean True when a listing references the default directory URL.
	 */
	private function defaultDirectorySubscribed(): bool {
		$objectService = $this->catalogSteps->getObjectService();
		if ($objectService === null) {
			return false;
		}

		$location = $this->listingLocation();
		if ($location === null) {
			return false;
		}

		$defaultUrl = $this->directoryService->getDefaultDirectoryUrl();

		$listings = $this->catalogSteps->searchAll(objectService: $objectService, location: $location);
		if (is_array($listings) === false) {
			return false;
		}

		return $this->listsDirectory(listings: $listings, url: $defaultUrl);
	}//end defaultDirectorySubscribed()

	/**
	 * The configured listing register and schema, or null when either is unset.
	 *
	 * @return array{register: string, schema: string}|null The location.
	 */
	private function listingLocation(): ?array {
		$register = $this->config->getValueString(AppIdentity::APP_ID, 'listing_register', '');
		$schema = $this->config->getValueString(AppIdentity::APP_ID, 'listing_schema', '');
		if ($register === '' || $schema === '') {
			return null;
		}

		return ['register' => $register, 'schema' => $schema];
	}//end listingLocation()

	/**
	 * Whether one of the listings references a directory URL.
	 *
	 * @param array<int, object> $listings The listing objects.
	 * @param mixed $url The directory URL.
	 *
	 * @return boolean True when a listing references it.
	 */
	private function listsDirectory(array $listings, mixed $url): bool {
		foreach ($listings as $listing) {
			$data = $listing->jsonSerialize();
			$obj = ($data['object'] ?? $data);
			if (($obj['directory'] ?? null) === $url) {
				return true;
			}
		}

		return false;
	}//end listsDirectory()
}//end class
