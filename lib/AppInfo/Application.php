<?php

/**
 * Main Application class for OpenCatalogi.
 *
 * @category AppInfo
 * @package  OCA\OpenCatalogi\AppInfo
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/dashboard/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\AppInfo;

use OCA\OpenCatalogi\Contract\AppIdentity;
use OCA\OpenCatalogi\AppInfo\StandIn\OpenRegisterRequiredController;
use OCA\OpenCatalogi\AppInfo\StandIn\OpenRegisterRequiredHealthController;
use OCA\OpenCatalogi\Dashboard\DashboardRegistrar;
use OCA\OpenCatalogi\Listener\ListenerRegistrar;
use OCA\OpenCatalogi\Mcp\McpRegistrar;
use OCA\OpenCatalogi\Middleware\MiddlewareRegistrar;
use OCA\OpenCatalogi\Observability\ObservabilityRegistrar;
use OCA\OpenCatalogi\Portal\PortalRegistrar;
use OCA\OpenCatalogi\Service\ServiceRegistrar;
use OCA\OpenCatalogi\Tool\ToolRegistrar;
use OCA\OpenRegister\AppHost\Controller\GenericDashboardController;
use OCA\OpenRegister\AppHost\Controller\GenericHealthController;
use OCA\OpenRegister\AppHost\Controller\GenericMetricsController;
use OCA\OpenRegister\AppHost\Controller\GenericPreferencesController;
use OCA\OpenRegister\AppHost\Controller\GenericStoreController;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Controller;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Main Application class for OpenCatalogi.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/changes/archive/2026-11-25-robust-first-run-setup/specs/first-time-onboarding/spec.md#requirement-openregister-apphost-compatibility-guard-onb-009
 */
class Application extends App implements IBootstrap {
	public const APP_ID = AppIdentity::APP_ID;

	/**
	 * Canonical national OpenCatalogi directory URL, see AppIdentity.
	 *
	 * @var string
	 */
	public const DEFAULT_DIRECTORY_URL = AppIdentity::DEFAULT_DIRECTORY_URL;

	/**
	 * Constructor.
	 *
	 * @psalm-suppress PossiblyUnusedMethod
	 */
	public function __construct() {
		parent::__construct(appName: self::APP_ID);

	}//end __construct()

	/**
	 * Register app services and event listeners.
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 *
	 * @psalm-suppress InvalidArgument OpenRegister events extend OCP Event.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 * @spec openspec/changes/archive/2026-11-25-robust-first-run-setup/specs/first-time-onboarding/spec.md#requirement-openregister-apphost-compatibility-guard-onb-009
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size
	 */
	public function register(IRegistrationContext $context): void {
		include_once __DIR__ . '/../../vendor/autoload.php';

		// Each component registers its own classes.
		(new DashboardRegistrar())->register($context);
		(new ListenerRegistrar())->register($context);
		(new McpRegistrar())->register($context);
		(new ObservabilityRegistrar())->register($context);
		(new PortalRegistrar())->register($context);
		(new ServiceRegistrar(appName: self::APP_ID))->register($context);
		(new ToolRegistrar())->register($context);

		// API contract, noindex, staging and Woo request hand-over middleware, in
		// that order (REQ-WAB-003, REQ-STG-003, REQ-WHD-004, REQ-WHD-005).
		(new MiddlewareRegistrar())->register($context);

		// ONB-009: tells an administrator when OpenRegister is too old for the
		// AppHost bindings below. Registering the class probes nothing.
		$context->registerSetupCheck(OpenRegisterVersionCheck::class);

		// ONB-009: every AppHost binding below asks standIn() first. On an
		// OpenRegister older than 2.0 the generics do not exist, and building
		// one was a fatal "Class not found" 500 on every page. standIn() answers
		// the route with a notice instead. The question is asked when a
		// controller is built for a request, never here: at register() time
		// OpenRegister is not on the autoloader yet (see OpenRegisterCompatibility).

		$this->registerAppHostObservability(context: $context);
		$this->registerAppHostPages(context: $context);
		$this->registerAppHostStore(context: $context);

	}//end register()

	/**
	 * Bind the AppHost health and metrics controller names to OpenRegister's generics.
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-robust-first-run-setup/specs/first-time-onboarding/spec.md#requirement-openregister-apphost-compatibility-guard-onb-009
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size
	 */
	private function registerAppHostObservability(IRegistrationContext $context): void {
		// AppHost observability adoption (ADR-040). The /api/health and
		// /api/metrics routes resolve to leaf-namespaced controller class names
		// (OCA\OpenCatalogi\AppHost\Controller\Generic{Health,Metrics}Controller)
		// that do not physically exist in this app; bind them to OpenRegister's
		// shared AppHost generics so the engine serves both endpoints from the
		// `observability` block of src/manifest.json. URL + contract unchanged.
		//
		// These MUST be registerService closures (not registerServiceAlias) so
		// this app's id is injected as the controllers' $appName — exactly like
		// the Dashboard/Preferences registrations below. A bare alias leaves
		// $appName to be autowired, and because the target class lives in the
		// OCA\OpenRegister namespace the cross-container fallback resolves it to
		// `openregister`, so /api/health + /api/metrics would report the wrong
		// app and load OpenRegister's manifest instead of this app's.
		$context->registerService(
			'OCA\\OpenCatalogi\\AppHost\\Controller\\GenericHealthController',
			static fn ($c) => self::healthController(container: $c)
		);
		$context->registerService(
			'OCA\\OpenCatalogi\\AppHost\\Controller\\GenericMetricsController',
			static fn ($c) => self::metricsController(container: $c)
		);

	}//end registerAppHostObservability()

	/**
	 * The health controller: OpenRegister's generic one with this app's id, or the stand-in when it is absent.
	 *
	 * @param mixed $container The service container.
	 *
	 * @return object The health controller.
	 *
	 * @spec openspec/changes/archive/2026-11-25-robust-first-run-setup/specs/first-time-onboarding/spec.md#requirement-openregister-apphost-compatibility-guard-onb-009
	 */
	private static function healthController(mixed $container): object {
		$standIn = self::standIn(container: $container, health: true);
		if ($standIn !== null) {
			return $standIn;
		}

		return new GenericHealthController(
			appName: self::APP_ID,
			request: $container->get('OCP\\IRequest'),
			manifestLoader: $container->get('OCA\\OpenRegister\\AppHost\\Observability\\ManifestLoader'),
			executor: $container->get('OCA\\OpenRegister\\AppHost\\Observability\\HealthCheckExecutor')
		);
	}//end healthController()

	/**
	 * Bind the AppHost dashboard and preferences controller names to OpenRegister's generics.
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-robust-first-run-setup/specs/first-time-onboarding/spec.md#requirement-openregister-apphost-compatibility-guard-onb-009
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size
	 */
	private function registerAppHostPages(IRegistrationContext $context): void {
		// AppHost boilerplate adoption (ADR-040). The Dashboard (SPA page +
		// catch-all) and per-user Preferences controllers were byte-for-byte
		// copies of OpenRegister's shared AppHost generics, so bind this app's
		// conventional controller class names to the engine generics with the
		// leaf app id injected as $appName. URLs, route names and JSON
		// contracts are unchanged; the engine owns the (identical) auth
		// posture so the leaf can never drift it. The bespoke
		// DashboardController + PreferencesController classes were deleted.
		//
		// NOT adopted (kept bespoke — domain-entangled): SettingsController
		// (carries getPublishingOptions/updatePublishingOptions/getVersionInfo/
		// manualImport + a GET load() that runs the register.d fragment-merge
		// via the bespoke SettingsService — the generic SettingsController only
		// does index/create/load with force-reimport semantics and does not
		// reproduce that envelope), the OpenCatalogiAdmin AdminSettings (its
		// getAuthorizedAppConfig() declares an OpenCatalogi-specific allow-list
		// regex that the manifest-driven GenericAdminSettings does not
		// reproduce — required for delegated-admin gating), and the federation/
		// DCAT/catalog domain services + listeners.
		// The /api/preferences/{key} and / + /{path} routes resolve to
		// leaf-namespaced AppHost controller class names
		// (OCA\OpenCatalogi\AppHost\Controller\Generic{Dashboard,Preferences}Controller)
		// that do not physically exist in this app — same pattern as the
		// Health/Metrics adoption above. Register them as services that
		// construct the OpenRegister generics with this app's id injected as
		// $appName, so templates/index.php and the `pref_` user-value namespace
		// are scoped to opencatalogi, never OpenRegister.
		$this->registerGenericDashboard(context: $context);
		$this->registerGenericPreferences(context: $context);

	}//end registerAppHostPages()

	/**
	 * Bind this app's Dashboard controller name to OpenRegister's generic one,
	 * with this app's id.
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 */
	private function registerGenericDashboard(IRegistrationContext $context): void {
		$context->registerService(
			'OCA\\OpenCatalogi\\AppHost\\Controller\\GenericDashboardController',
			static function ($c) {
				return self::standIn(container: $c, health: false) ?? new GenericDashboardController(
					appName: self::APP_ID,
					request: $c->get('OCP\\IRequest')
				);
			}
		);
	}//end registerGenericDashboard()

	/**
	 * Bind this app's Preferences controller name to OpenRegister's generic
	 * one, with this app's id, so `pref_` user values are scoped to it.
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 */
	private function registerGenericPreferences(IRegistrationContext $context): void {
		$context->registerService(
			'OCA\\OpenCatalogi\\AppHost\\Controller\\GenericPreferencesController',
			static function ($c) {
				return self::standIn(container: $c, health: false) ?? new GenericPreferencesController(
					appName: self::APP_ID,
					request: $c->get('OCP\\IRequest'),
					config: $c->get('OCP\\IConfig'),
					userSession: $c->get('OCP\\IUserSession')
				);
			}
		);
	}//end registerGenericPreferences()

	/**
	 * Bind the AppHost store controller name to OpenRegister's store generic.
	 *
	 * The Marketplace page reads /api/store/items. OpenRegister hosts the store
	 * (ADR-080, ADR-114 Decision 4), so the route resolves to a leaf-namespaced
	 * name with no file in this app, built here as the engine's generic with this
	 * app's id, as for Health and Metrics. Without a registry it answers
	 * `not_configured` and makes no network call.
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/marketplace/spec.md#requirement-the-marketplace-entry-opens-a-working-store-page-mkt-001
	 */
	private function registerAppHostStore(IRegistrationContext $context): void {
		$context->registerService(
			'OCA\\OpenCatalogi\\AppHost\\Controller\\GenericStoreController',
			static fn ($c) => (self::standIn(container: $c, health: false) ?? self::storeController(container: $c))
		);

	}//end registerAppHostStore()

	/**
	 * OpenRegister's store generic, bound to this app's id.
	 *
	 * @param ContainerInterface $container The app container.
	 *
	 * @return GenericStoreController
	 *
	 * @spec openspec/specs/marketplace/spec.md#requirement-the-marketplace-entry-opens-a-working-store-page-mkt-001
	 */
	private static function storeController(ContainerInterface $container): GenericStoreController {
		return new GenericStoreController(
			appName: self::APP_ID,
			request: $container->get('OCP\\IRequest'),
			services: $container->get('OCA\\OpenRegister\\AppHost\\Controller\\Support\\GenericStoreControllerServices')
		);

	}//end storeController()

	/**
	 * Boot the application.
	 *
	 * Imports the configuration once after a clean install (ONB-001), and
	 * registers the app-menu navigation entry via INavigationManager (see body).
	 *
	 * @param IBootContext $context The boot context.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-robust-first-run-setup/specs/first-time-onboarding/spec.md#requirement-setup-wizard-gates-the-shell-on-required-publishing-configuration-onb-001
	 */
	public function boot(IBootContext $context): void {
		// ONB-001: a clean `app:install` / `app:enable` runs no <post-migration>
		// repair step, so InitializeSettings never imported the configuration.
		// Import it once here; FirstRunSettings records success and skips
		// every later request.
		$context->getAppContainer()->get(FirstRunSettings::class)->ensureInitialized();

		//
		// Register the app-menu navigation entry in PHP instead of info.xml.
		// The dashboard SPA is served by the engine-namespaced AppHost route
		// OCA\OpenCatalogi\AppHost\Controller\GenericDashboard#page (see appinfo/routes.php),
		// whose generated route name contains backslashes. info.xml's <navigations><route>
		// is validated against the App Store's info.xsd pattern [0-9a-zA-Z_]+(\.[0-9a-zA-Z_]+){2},
		// which rejects that name (HTTP 400 on publish). IURLGenerator::linkToRoute() carries
		// no such constraint, so registering here keeps the app-menu href working AND lets the
		// release pass App Store validation.
		$server = $context->getServerContainer();
		$navigationManager = $server->get(\OCP\INavigationManager::class);
		$navigationManager->add(static fn () => self::navigationEntry(server: $server));
	}//end boot()

	/**
	 * The app-menu entry, built when the menu is rendered.
	 *
	 * @param mixed $server The server container.
	 *
	 * @return array<string, mixed> The navigation entry.
	 *
	 * @spec openspec/changes/archive/2026-11-25-robust-first-run-setup/specs/first-time-onboarding/spec.md#requirement-setup-wizard-gates-the-shell-on-required-publishing-configuration-onb-001
	 */
	private static function navigationEntry(mixed $server): array {
		$urlGenerator = $server->get(\OCP\IURLGenerator::class);
		$l10n = $server->get(\OCP\L10N\IFactory::class)->get(self::APP_ID);

		return [
			'id' => self::APP_ID,
			'order' => 10,
			'href' => $urlGenerator->linkToRoute('opencatalogi.oca\opencatalogi\apphost\controller\genericdashboard.page'),
			'icon' => $urlGenerator->imagePath(self::APP_ID, 'app.svg'),
			'name' => $l10n->t('Catalogi'),
			'type' => 'link',
		];
	}//end navigationEntry()

	/**
	 * The metrics route's controller: OpenRegister's generic with its access guard, or the
	 * stand-in on an OpenRegister without the AppHost engine.
	 *
	 * @param ContainerInterface $container The app container.
	 *
	 * @return object The controller (OpenRegister's generic, or the stand-in).
	 *
	 * @spec openspec/specs/prometheus-metrics/spec.md
	 */
	private static function metricsController(ContainerInterface $container): object {
		$standIn = self::standIn(container: $container, health: false);
		if ($standIn !== null) {
			return $standIn;
		}

		return new GenericMetricsController(
			appName: self::APP_ID,
			request: $container->get('OCP\\IRequest'),
			manifestLoader: $container->get('OCA\\OpenRegister\\AppHost\\Observability\\ManifestLoader'),
			engine: $container->get('OCA\\OpenRegister\\AppHost\\Observability\\MetricsEngine'),
			accessGuard: self::metricsAccessGuard(container: $container)
		);

	}//end metricsController()

	/**
	 * OpenRegister's access decision for the metrics route. The generic refuses every
	 * caller without one (403, administrators too), so it is always passed when the
	 * installed OpenRegister has it.
	 *
	 * @param ContainerInterface $container The app container.
	 *
	 * @return object|null The MetricsAccessGuard, or null on an OpenRegister without it.
	 *
	 * @spec openspec/specs/prometheus-metrics/spec.md
	 */
	private static function metricsAccessGuard(ContainerInterface $container): ?object {
		$guard = 'OCA\\OpenRegister\\AppHost\\Observability\\MetricsAccessGuard';
		if (class_exists($guard) === false) {
			return null;
		}

		return $container->get($guard);

	}//end metricsAccessGuard()

	/**
	 * The controller to answer an AppHost route with when OpenRegister is too
	 * old for the AppHost generics, or null when the generic can be built.
	 *
	 * Called from the registerService closures, so when a controller is built
	 * for a request, after every app has registered (ONB-009).
	 *
	 * @param ContainerInterface $container The app container.
	 * @param bool               $health    Whether the route is the public health endpoint.
	 *
	 * @return Controller|null The stand-in, or null when OpenRegister is new enough.
	 *
	 * @spec openspec/changes/archive/2026-11-25-robust-first-run-setup/specs/first-time-onboarding/spec.md#requirement-openregister-apphost-compatibility-guard-onb-009
	 */
	private static function standIn(ContainerInterface $container, bool $health): ?Controller {
		$compatibility = $container->get(OpenRegisterCompatibility::class);
		if ($compatibility->appHostAvailable() === true) {
			return null;
		}

		$container->get(LoggerInterface::class)->warning(
			'OpenCatalogi needs OpenRegister ' . OpenRegisterCompatibility::REQUIRED_VERSION
				. ' or newer; ' . $compatibility->markerClass() . ' is missing, so a notice answers instead of the app.',
			['app' => self::APP_ID]
		);

		if ($health === true) {
			return new OpenRegisterRequiredHealthController(appName: self::APP_ID, request: $container->get('OCP\\IRequest'));
		}

		return new OpenRegisterRequiredController(appName: self::APP_ID, request: $container->get('OCP\\IRequest'), l: $container->get('OCP\\IL10N'));

	}//end standIn()
}//end class
