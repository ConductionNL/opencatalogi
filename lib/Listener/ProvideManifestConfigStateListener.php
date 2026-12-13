<?php

/**
 * OpenCatalogi Manifest-Config Initial-State Listener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Surfaces the configured register/schema ids (and the national-directory URL)
 * as frontend initial state whenever the OpenCatalogi SPA `index` template is
 * rendered — regardless of which controller served the page. It also provides
 * the Features and roadmap list from the shipped docs/features.json.
 *
 * Before this listener the manifest-config initial state was provided inline by
 * UiController::makeSpaResponse. After the AppHost adoption (ADR-040) the `/`
 * index route resolves to OpenRegister's shared AppHost GenericDashboardController
 * (which renders `templates/index.php` but knows nothing of OpenCatalogi's config
 * keys), so a clean install served the SPA without the `@resolve:<key>` sentinels
 * it needs — the frontend then failed with "Invalid configuration for object
 * type: catalog" and never rendered. Hooking the provision to
 * BeforeTemplateRenderedEvent makes it controller-independent: the AppHost `/`
 * page and the UiController-served `/catalogi`, `/search`, … routes all deliver
 * the same initial state.
 *
 * @category Listener
 * @package  OCA\OpenCatalogi\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenCatalogi\Contract\AppIdentity;
use OCA\OpenCatalogi\Service\InstanceMode;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IAppConfig;

/**
 * Provides the manifest-config initial state on every OpenCatalogi SPA render.
 *
 * @template-implements IEventListener<BeforeTemplateRenderedEvent>
 */
class ProvideManifestConfigStateListener implements IEventListener {
	/**
	 * The template name of the SPA index page (see templates/index.php).
	 *
	 * @var string
	 */
	private const SPA_TEMPLATE = 'index';

	/**
	 * The IAppConfig register/schema keys surfaced to the frontend so the
	 * manifest renderer can resolve `@resolve:<key>` sentinels synchronously
	 * (zero-network) instead of hitting the catch-all-shadowed
	 * `/api/configs/<key>` route. Only non-empty values are provided.
	 *
	 * Kept in sync with the object types OpenCatalogi's frontend registers.
	 *
	 * @var string[]
	 */
	private const MANIFEST_CONFIG_KEYS = [
		'catalog_register',
		'catalog_schema',
		'listing_register',
		'listing_schema',
		'organization_register',
		'organization_schema',
		'theme_register',
		'theme_schema',
		'glossary_register',
		'glossary_schema',
		'publication_register',
		'publication_schema',
		'woo_register',
		'woo_batch_schema',
		'woo_assessment_schema',
		'service_catalogue_register',
		'service_catalogue_entry_schema',
		'case_type_definition_schema',
		'knowledge_article_schema',
		'error_report_schema',
	];

	/**
	 * Constructor.
	 *
	 * @param IAppConfig    $appConfig    App configuration interface.
	 * @param IInitialState $initialState Initial-state service.
	 * @param string        $featuresFile The Features and roadmap list the release package ships.
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly IInitialState $initialState,
		private readonly string $featuresFile = __DIR__ . '/../../docs/features.json',
	) {
	}//end __construct()

	/**
	 * Provide the manifest-config initial state for the OpenCatalogi SPA index.
	 *
	 * No-ops for any template render that is not this app's `index` page, so
	 * error pages, other apps' templates and non-SPA responses are untouched.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec exclude ADR-040 AppHost gap fix; relocates UiController's specced initial-state provision, controller-independent.
	 * @spec openspec/changes/fix-woo-capability-provisioning/specs/woo-transparency/spec.md#requirement-every-manifest-resolve-sentinel-is-backed-by-provided-initial-state-woo-prov-003
	 * @spec openspec/specs/features-roadmap/spec.md#requirement-the-features-and-roadmap-page-lists-the-shipped-features-frm-001
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function handle(Event $event): void {
		if ($this->rendersTheSpa(event: $event) === false) {
			return;
		}

		$this->provideManifestConfig();

		// Every page shows the staging banner while the instance is in staging
		// (instance-staging-mode REQ-STG-001); an unreadable mode reads as staging.
		$this->initialState->provideInitialState('instance_mode', $this->instanceMode());

		$features = $this->roadmapFeatures();
		if ($features !== null) {
			$this->initialState->provideInitialState('features_roadmap_features', $features);
		}

	}//end handle()

	/**
	 * Whether the event renders this app's SPA index page.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return bool True for this app's `index` template.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function rendersTheSpa(Event $event): bool {
		if (($event instanceof BeforeTemplateRenderedEvent) === false) {
			return false;
		}

		$response = $event->getResponse();

		return $response->getApp() === AppIdentity::APP_ID && $response->getTemplateName() === self::SPA_TEMPLATE;
	}//end rendersTheSpa()

	/**
	 * Provide every non-empty manifest config value and the resolved national-directory URL.
	 *
	 * The directory URL falls back to the canonical constant, so the
	 * Add-Directory modal and the first-time-setup federation step default to a
	 * single source of truth.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/fix-woo-capability-provisioning/specs/woo-transparency/spec.md#requirement-every-manifest-resolve-sentinel-is-backed-by-provided-initial-state-woo-prov-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function provideManifestConfig(): void {
		foreach (self::MANIFEST_CONFIG_KEYS as $key) {
			$value = $this->appConfig->getValueString(AppIdentity::APP_ID, $key, '');
			if ($value !== '') {
				$this->initialState->provideInitialState($key, $value);
			}
		}

		$this->initialState->provideInitialState(
			'default_directory_url',
			$this->appConfig->getValueString(AppIdentity::APP_ID, 'default_directory_url', AppIdentity::DEFAULT_DIRECTORY_URL)
		);
	}//end provideManifestConfig()

	/**
	 * The features the Features and roadmap page lists, or null when the file is missing or not a list.
	 *
	 * @return array<int, array<string, mixed>>|null
	 *
	 * @spec openspec/specs/features-roadmap/spec.md#requirement-the-features-and-roadmap-page-lists-the-shipped-features-frm-001
	 */
	private function roadmapFeatures(): ?array {
		if (is_file($this->featuresFile) === false) {
			return null;
		}

		$features = json_decode((string) file_get_contents($this->featuresFile), associative: true);
		if (is_array($features) === false || array_is_list($features) === false) {
			return null;
		}

		return $features;
	}//end roadmapFeatures()

	/**
	 * The instance mode for the staging banner: production, or staging for anything else.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-25-instance-staging-mode/specs/admin-settings/spec.md#requirement-an-administrator-puts-the-instance-in-staging-req-stg-001
	 */
	private function instanceMode(): string {
		$reason = (new InstanceMode(appConfig: $this->appConfig))->stagingReason();
		if ($reason === null) {
			return InstanceMode::PRODUCTION;
		}

		return InstanceMode::STAGING;
	}//end instanceMode()
}//end class
