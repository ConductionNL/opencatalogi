<?php

/**
 * Pins what each component registrar registers.
 *
 * Application::register() delegates to one registrar per component. These
 * tests hold the exact registrations, so a listener, widget or binding that
 * goes missing in a registrar fails here instead of silently at runtime.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\AppInfo;

use OCA\OpenCatalogi\Dashboard\CatalogWidget;
use OCA\OpenCatalogi\Dashboard\DashboardRegistrar;
use OCA\OpenCatalogi\Dashboard\MostViewedPublicationsWidget;
use OCA\OpenCatalogi\Dashboard\RetentionWidget;
use OCA\OpenCatalogi\Dashboard\UnpublishedAttachmentsWidget;
use OCA\OpenCatalogi\Dashboard\UnpublishedPublicationsWidget;
use OCA\OpenCatalogi\Listener\AgentTaskCompletionListener;
use OCA\OpenCatalogi\Listener\BatchReviewTaskListener;
use OCA\OpenCatalogi\Listener\CapabilityDeclarationListener;
use OCA\OpenCatalogi\Listener\CapabilityScopeListener;
use OCA\OpenCatalogi\Listener\CatalogAccessListener;
use OCA\OpenCatalogi\Listener\CatalogCacheEventListener;
use OCA\OpenCatalogi\Listener\StoredCategorySchemaSlugsListener;
use OCA\OpenCatalogi\Listener\CatalogSchemaEventListener;
use OCA\OpenCatalogi\Listener\CatalogScopePendingListener;
use OCA\OpenCatalogi\Listener\CompletenessListener;
use OCA\OpenCatalogi\Listener\DiwooCompletenessListener;
use OCA\OpenCatalogi\Listener\DocumentReferenceListener;
use OCA\OpenCatalogi\Listener\ListenerRegistrar;
use OCA\OpenCatalogi\Listener\MetadataSuggestionListener;
use OCA\OpenCatalogi\Listener\MetadataSuggestionUploadListener;
use OCA\OpenCatalogi\Listener\ObjectCreatedEventListener;
use OCA\OpenCatalogi\Listener\ObjectUpdatedEventListener;
use OCA\OpenCatalogi\Listener\EmbargoGuardListener;
use OCA\OpenCatalogi\Listener\LicenceCheck;
use OCA\OpenCatalogi\Listener\PublicationVersionListener;
use OCA\OpenCatalogi\Listener\PlainSummaryCheck;
use OCA\OpenCatalogi\Listener\ThemeHotspotAudit;
use OCA\OpenCatalogi\Listener\ValueListChoiceListener;
use OCA\OpenCatalogi\Listener\ThemeHotspotGuard;
use OCA\OpenCatalogi\Listener\PublicationAudienceCheck;
use OCA\OpenCatalogi\Listener\PlooiDeliveryListener;
use OCA\OpenCatalogi\Listener\SourceAbsenceListener;
use OCA\OpenCatalogi\Listener\PortalAccountRemovedListener;
use OCA\OpenCatalogi\Listener\ProvideManifestConfigStateListener;
use OCA\OpenCatalogi\Listener\WalkthroughStateListener;
use OCA\OpenCatalogi\Controller\Setup\SetupStatusStateListener;
use OCA\OpenCatalogi\Listener\PublicationLinksListener;
use OCA\OpenCatalogi\Listener\RuleCategoryListener;
use OCA\OpenCatalogi\Listener\PublicationRelationsListener;
use OCA\OpenCatalogi\Listener\SingleLawfulValueListener;
use OCA\OpenCatalogi\Listener\TermRollListener;
use OCA\OpenCatalogi\Listener\HandedOverRecordsListener;
use OCA\OpenCatalogi\Listener\PublishedTableReimportListener;
use OCA\OpenCatalogi\Listener\PublisherStampListener;
use OCA\OpenCatalogi\Event\ObligationsRequestedEvent;
use OCA\OpenCatalogi\Harvest\HarvestObligationsListener;
use OCA\OpenCatalogi\Harvest\RegisterSourceFetchersListener;
use OCA\OpenCatalogi\Listener\ThemeFeaturedCheckListener;
use OCA\OpenCatalogi\Listener\ToolRegistrationListener;
use OCA\OpenCatalogi\Listener\WooReadinessTriggerListener;
use OCA\OpenCatalogi\Mcp\McpRegistrar;
use OCA\OpenCatalogi\Mcp\OpenCatalogiScannableServices;
use OCA\OpenCatalogi\Observability\ObservabilityRegistrar;
use OCA\OpenCatalogi\Observability\OpenCatalogiMetricsProvider;
use OCA\OpenCatalogi\Observability\SearchBackendHealthProvider;
use OCA\OpenCatalogi\Service\Catalogue\GatewayCaseTypeSourceReader;
use OCA\OpenCatalogi\Service\Publication\PublicationRuleService;
use OCA\OpenCatalogi\Service\Publication\PublishedCollectionsService;
use OCA\OpenCatalogi\Service\AppliedFilters;
use OCA\OpenCatalogi\Service\ServiceRegistrar;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Tests for the per-component registrars.
 */
class ComponentRegistrarsTest extends TestCase {

	private const OR_EVENT = 'OCA\\OpenRegister\\Event\\';

	/**
	 * Dashboard widgets, in registration order.
	 *
	 * @return void
	 */
	public function testDashboardRegistrarRegistersEveryWidget(): void {
		$widgets = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerDashboardWidget')->willReturnCallback(
			static function (string $widget) use (&$widgets): void {
				$widgets[] = $widget;
			}
		);

		(new DashboardRegistrar())->register($context);

		$this->assertSame(
			[
				CatalogWidget::class,
				UnpublishedPublicationsWidget::class,
				UnpublishedAttachmentsWidget::class,
				MostViewedPublicationsWidget::class,
				RetentionWidget::class,
			],
			$widgets
		);

	}//end testDashboardRegistrarRegistersEveryWidget()

	/**
	 * Every event listener, in registration order.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-listeners-wired-at-bootstrap
	 */
	public function testListenerRegistrarSubscribesEveryListener(): void {
		$pairs = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerEventListener')->willReturnCallback(
			static function (string $event, string $listener) use (&$pairs): void {
				$pairs[] = [$event, $listener];
			}
		);

		(new ListenerRegistrar())->register($context);

		$e = self::OR_EVENT;
		$this->assertSame(
			[
				[$e . 'ObjectCreatedEvent', ObjectCreatedEventListener::class],
				[$e . 'ObjectCreatedEvent', MetadataSuggestionListener::class],
				[$e . 'ObjectUpdatedEvent', ObjectUpdatedEventListener::class],
				[$e . 'ObjectUpdatedEvent', PortalAccountRemovedListener::class],
				[$e . 'ObjectUpdatedEvent', PlooiDeliveryListener::class],
				[$e . 'ObjectUpdatedEvent', SourceAbsenceListener::class],
				[$e . 'ObjectCreatedEvent', WooReadinessTriggerListener::class],
				[$e . 'ObjectUpdatedEvent', WooReadinessTriggerListener::class],
				[$e . 'ObjectCreatedEvent', CatalogCacheEventListener::class],
				[$e . 'ObjectCreatedEvent', StoredCategorySchemaSlugsListener::class],
				[$e . 'ObjectUpdatedEvent', CatalogCacheEventListener::class],
				[$e . 'ObjectUpdatedEvent', StoredCategorySchemaSlugsListener::class],
				[$e . 'ObjectDeletedEvent', CatalogCacheEventListener::class],
				[$e . 'ObjectDeletedEvent', StoredCategorySchemaSlugsListener::class],
				[$e . 'ObjectCreatingEvent', CatalogSchemaEventListener::class],
				[$e . 'ObjectUpdatingEvent', CatalogSchemaEventListener::class],
				[$e . 'ObjectCreatingEvent', CatalogAccessListener::class],
				[$e . 'ObjectUpdatingEvent', CatalogAccessListener::class],
				[$e . 'ObjectDeletingEvent', CatalogAccessListener::class],
				[$e . 'ObjectCreatedEvent', CatalogAccessListener::class],
				[$e . 'ObjectUpdatedEvent', CatalogAccessListener::class],
				[$e . 'ObjectDeletedEvent', CatalogAccessListener::class],
				[$e . 'PermissionsDeclaringEvent', CapabilityDeclarationListener::class],
				[$e . 'CustomScopeEvaluatingEvent', CapabilityScopeListener::class],
				[$e . 'ObjectCreatingEvent', TermRollListener::class],
				[$e . 'ObjectUpdatingEvent', TermRollListener::class],
				[$e . 'ObjectCreatingEvent', HandedOverRecordsListener::class],
				[$e . 'ObjectUpdatingEvent', HandedOverRecordsListener::class],
				[$e . 'ObjectUpdatingEvent', EmbargoGuardListener::class],
				[$e . 'ObjectCreatingEvent', LicenceCheck::class],
				[$e . 'ObjectUpdatingEvent', LicenceCheck::class],
				[$e . 'ObjectUpdatingEvent', PublicationVersionListener::class],
				[$e . 'ObjectCreatingEvent', ThemeHotspotGuard::class],
				[$e . 'ObjectUpdatingEvent', ThemeHotspotGuard::class],
				[$e . 'ObjectCreatedEvent', ThemeHotspotAudit::class],
				[$e . 'ObjectUpdatedEvent', ThemeHotspotAudit::class],
				[$e . 'ObjectCreatingEvent', ValueListChoiceListener::class],
				[$e . 'ObjectUpdatingEvent', ValueListChoiceListener::class],
				[\OCP\Files\Events\Node\NodeWrittenEvent::class, PublishedTableReimportListener::class],
				[$e . 'FileVersionRestoredEvent', PublishedTableReimportListener::class],
				[$e . 'FileAddedEvent', PublisherStampListener::class],
				[$e . 'FileAddedEvent', MetadataSuggestionUploadListener::class],
				[$e . 'ToolRegistrationEvent', ToolRegistrationListener::class],
				['OCA\\OpenRegister\\Service\\Sync\\RegisterSourceFetchersEvent', RegisterSourceFetchersListener::class],
				[ObligationsRequestedEvent::class, HarvestObligationsListener::class],
				[$e . 'ObjectCreatingEvent', PublicationRelationsListener::class],
				[$e . 'ObjectUpdatingEvent', PublicationRelationsListener::class],
				[$e . 'ObjectCreatingEvent', DocumentReferenceListener::class],
				[$e . 'ObjectUpdatingEvent', DocumentReferenceListener::class],
				[$e . 'ObjectCreatingEvent', SingleLawfulValueListener::class],
				[$e . 'ObjectCreatingEvent', ThemeFeaturedCheckListener::class],
				[$e . 'ObjectUpdatingEvent', ThemeFeaturedCheckListener::class],
				[$e . 'ObjectCreatingEvent', DiwooCompletenessListener::class],
				[$e . 'ObjectUpdatingEvent', DiwooCompletenessListener::class],
				[$e . 'ObjectCreatingEvent', PlainSummaryCheck::class],
				[$e . 'ObjectUpdatingEvent', PlainSummaryCheck::class],
				[$e . 'ObjectCreatingEvent', PublicationAudienceCheck::class],
				[$e . 'ObjectUpdatingEvent', PublicationAudienceCheck::class],
				[$e . 'TaskTerminalEvent', BatchReviewTaskListener::class],
				[$e . 'TaskTerminalEvent', AgentTaskCompletionListener::class],
				[$e . 'ObjectCreatingEvent', CompletenessListener::class],
				[$e . 'ObjectUpdatingEvent', CompletenessListener::class],
				[$e . 'ObjectCreatingEvent', PublicationLinksListener::class],
				[$e . 'ObjectUpdatingEvent', PublicationLinksListener::class],
				[$e . 'ObjectCreatingEvent', RuleCategoryListener::class],
				[$e . 'ObjectUpdatingEvent', RuleCategoryListener::class],
				[$e . 'RegisterCreatedEvent', CatalogScopePendingListener::class],
				[$e . 'RegisterUpdatedEvent', CatalogScopePendingListener::class],
				['OCP\\AppFramework\\Http\\Events\\BeforeTemplateRenderedEvent', ProvideManifestConfigStateListener::class],
				['OCP\\AppFramework\\Http\\Events\\BeforeTemplateRenderedEvent', WalkthroughStateListener::class],
				['OCP\\AppFramework\\Http\\Events\\BeforeTemplateRenderedEvent', SetupStatusStateListener::class],
			],
			$pairs
		);

	}//end testListenerRegistrarSubscribesEveryListener()

	/**
	 * The metadata suggestion listener's queue contract is bound beside it.
	 *
	 * @return void
	 */
	public function testListenerRegistrarBindsTheSuggestionQueue(): void {
		$context = $this->createMock(IRegistrationContext::class);
		$context->expects($this->once())->method('registerServiceAlias')->with(
			'OCA\\OpenCatalogi\\Contract\\MetadataSuggestionQueueInterface',
			'OCA\\OpenCatalogi\\BackgroundJob\\MetadataSuggestionQueue'
		);

		(new ListenerRegistrar())->register($context);

	}//end testListenerRegistrarBindsTheSuggestionQueue()

	/**
	 * The MCP and metrics providers are bound under the keys OpenRegister enumerates.
	 *
	 * @return void
	 */
	public function testProviderRegistrarsBindTheEnumeratedKeys(): void {
		$aliases = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerServiceAlias')->willReturnCallback(
			static function (string $alias, string $target) use (&$aliases): void {
				$aliases[$alias] = $target;
			}
		);

		(new McpRegistrar())->register($context);
		(new ObservabilityRegistrar())->register($context);

		$this->assertSame(
			[
				'OCA\\OpenRegister\\Mcp\\IMcpScannableServices::opencatalogi' => OpenCatalogiScannableServices::class,
				'OCA\\OpenRegister\\AppHost\\IMetricsProvider::opencatalogi' => OpenCatalogiMetricsProvider::class,
				'OCA\\OpenRegister\\AppHost\\IHealthCheckProvider::opencatalogi' => SearchBackendHealthProvider::class,
			],
			$aliases
		);

	}//end testProviderRegistrarsBindTheEnumeratedKeys()

	/**
	 * The service registrar binds the case type reader and builds the collections service with the app id.
	 *
	 * @return void
	 */
	public function testServiceRegistrarBindsReaderAndScopesCollectionsToTheApp(): void {
		$aliases = [];
		$factories = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerServiceAlias')->willReturnCallback(
			static function (string $alias, string $target) use (&$aliases): void {
				$aliases[$alias] = $target;
			}
		);
		$context->method('registerService')->willReturnCallback(
			static function (string $name, callable $factory) use (&$factories): void {
				$factories[$name] = $factory;
			}
		);

		(new ServiceRegistrar(appName: 'catalogue-app'))->register($context);

		$this->assertSame(
			GatewayCaseTypeSourceReader::class,
			$aliases['OCA\\OpenCatalogi\\Service\\Catalogue\\CaseTypeSourceReader'] ?? null
		);
		$this->assertSame([PublishedCollectionsService::class, AppliedFilters::class], array_keys($factories));
		$this->assertInstanceOf(AppliedFilters::class, ($factories[AppliedFilters::class])());

		// The DiWoo listener, repair step and Woo controller reach the vocabulary and the
		// completeness check through these contracts (diwoo-metadata-on-the-publication).
		$this->assertSame(
			'OCA\\OpenCatalogi\\Service\\TooiVocabularyService',
			$aliases['OCA\\OpenCatalogi\\Contract\\DocumentTypeVocabularyInterface'] ?? null
		);
		$this->assertSame(
			'OCA\\OpenCatalogi\\Service\\SitemapDocumentMapper',
			$aliases['OCA\\OpenCatalogi\\Contract\\DiwooCompletenessInterface'] ?? null
		);

		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())
			->method('getValueString')
			->with('catalogue-app', $this->anything(), $this->anything())
			->willReturn('');
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap(
			[
				[IAppConfig::class, $config],
				[PublicationRuleService::class, $this->createMock(PublicationRuleService::class)],
			]
		);

		$service = $factories[PublishedCollectionsService::class]($container);
		$this->assertInstanceOf(PublishedCollectionsService::class, $service);
		$service->collections();

	}//end testServiceRegistrarBindsReaderAndScopesCollectionsToTheApp()
}//end class
