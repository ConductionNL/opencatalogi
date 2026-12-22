<?php

/**
 * Registers the event listeners of OpenCatalogi.
 *
 * @category Listener
 * @package  OCA\OpenCatalogi\Listener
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
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenRegister\Event\CustomScopeEvaluatingEvent;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectDeletingEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCA\OpenRegister\Event\PermissionsDeclaringEvent;
use OCA\OpenRegister\Event\RegisterCreatedEvent;
use OCA\OpenRegister\Event\RegisterUpdatedEvent;
use OCA\OpenRegister\Event\TaskTerminalEvent;
use OCA\OpenRegister\Event\ToolRegistrationEvent;
use OCA\OpenCatalogi\Event\ObligationsRequestedEvent;
use OCA\OpenCatalogi\Harvest\HarvestObligationsListener;
use OCA\OpenCatalogi\Harvest\RegisterSourceFetchersListener;
use OCA\OpenRegister\Service\Sync\RegisterSourceFetchersEvent;
use OCA\OpenCatalogi\BackgroundJob\MetadataSuggestionQueue;
use OCA\OpenCatalogi\Contract\MetadataSuggestionQueueInterface;
use OCA\OpenCatalogi\Controller\Setup\SetupStatusStateListener;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;

/**
 * Registers the event listeners of OpenCatalogi.
 *
 * @spec exclude Component wiring; registers existing classes, no behaviour of its own.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) A wiring class names every listener and event it subscribes.
 */
class ListenerRegistrar {

	/**
	 * Register the event listeners.
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 *
	 * @psalm-suppress InvalidArgument OpenRegister events extend OCP Event.
	 *
	 * @spec exclude Component wiring; subscribes existing listeners, no behaviour of its own.
	 */
	public function register(IRegistrationContext $context): void {
		$this->registerObjectSaveFollowUps(context: $context);
		$this->registerCatalogListeners(context: $context);
		$this->registerWriteGuards(context: $context);
		$this->registerFileListeners(context: $context);
		$this->registerContributions(context: $context);
		$this->registerPublicationChecks(context: $context);
		$this->registerRegisterAndPageListeners(context: $context);

	}//end register()

	/**
	 * The listeners that follow up a saved object: metadata suggestions, portal
	 * account removal, PLOOI delivery, source absence and readiness checks.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @psalm-suppress InvalidArgument OpenRegister events extend OCP Event.
	 *
	 * @spec exclude Component wiring; subscribes existing listeners, no behaviour of its own.
	 */
	private function registerObjectSaveFollowUps(IRegistrationContext $context): void {
		$context->registerEventListener(event: ObjectCreatedEvent::class, listener: ObjectCreatedEventListener::class);

		// Woo metadata suggestions (REQ-WMS-001): queue the rules floor for a new
		// publication, so missing Woo metadata is proposed after the save.
		$context->registerEventListener(event: ObjectCreatedEvent::class, listener: MetadataSuggestionListener::class);
		// The listener queues through this contract; bound here, beside its only
		// caller, so the service bindings take no further dependency on BackgroundJob/.
		$context->registerServiceAlias(MetadataSuggestionQueueInterface::class, MetadataSuggestionQueue::class);
		$context->registerEventListener(event: ObjectUpdatedEvent::class, listener: ObjectUpdatedEventListener::class);

		// Woo citizen journey (citizen-collections, REQ-CCOL-007): when portaliq
		// marks a portal account removed, delete that resident's dossiers and
		// saved searches. portaliq has no removal event; the account update is it.
		$context->registerEventListener(event: ObjectUpdatedEvent::class, listener: PortalAccountRemovedListener::class);

		// PLOOI delivery (woo-national-delivery-repair, REQ-WND-003): queue a
		// delivery when a publication has just become public.
		$context->registerEventListener(event: ObjectUpdatedEvent::class, listener: PlooiDeliveryListener::class);

		// A harvested publication its source ended is taken down (capability-rows-close-gaps 2.8).
		$context->registerEventListener(event: ObjectUpdatedEvent::class, listener: SourceAbsenceListener::class);

		// Queue a readiness check when a catalogue is switched on for Woo (REQ-WIH-004).
		$context->registerEventListener(event: ObjectCreatedEvent::class, listener: WooReadinessTriggerListener::class);
		$context->registerEventListener(event: ObjectUpdatedEvent::class, listener: WooReadinessTriggerListener::class);

	}//end registerObjectSaveFollowUps()

	/**
	 * The catalog listeners: cache invalidation, schema rewrite, staff access and capability rights.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @psalm-suppress InvalidArgument OpenRegister events extend OCP Event.
	 *
	 * @spec exclude Component wiring; subscribes existing listeners, no behaviour of its own.
	 */
	private function registerCatalogListeners(IRegistrationContext $context): void {
		// Register catalog cache event listeners.
		foreach ([ObjectCreatedEvent::class, ObjectUpdatedEvent::class, ObjectDeletedEvent::class] as $cacheEvent) {
			$context->registerEventListener($cacheEvent, CatalogCacheEventListener::class);
			// A category write may change which schemas mayDeclare() answers for.
			$context->registerEventListener($cacheEvent, StoredCategorySchemaSlugsListener::class);
		}

		// Register catalog rewrite event listeners on the *pre-save* events so the
		// listener can mutate the in-flight payload via `setModifiedData(...)` instead
		// of issuing a second save. Subscribing to the post-save events caused an
		// infinite event loop on every catalog update/soft-delete.
		$context->registerEventListener(ObjectCreatingEvent::class, CatalogSchemaEventListener::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, CatalogSchemaEventListener::class);

		// Catalogue staff access (catalogue-staff-access): refuse a change by a
		// non-administrator before the write (deletes included), recompute the
		// covered schemas' rules after it.
		$catalogAccessEvents = [
			ObjectCreatingEvent::class,
			ObjectUpdatingEvent::class,
			ObjectDeletingEvent::class,
			ObjectCreatedEvent::class,
			ObjectUpdatedEvent::class,
			ObjectDeletedEvent::class,
		];
		foreach ($catalogAccessEvents as $catalogAccessEvent) {
			$context->registerEventListener($catalogAccessEvent, CatalogAccessListener::class);
		}

		// Capability rights (woo-access-boundary-hardening REQ-WAB-004): declare the
		// eight verbs to OpenRegister and decide them from the catalog schema's grants.
		$context->registerEventListener(PermissionsDeclaringEvent::class, CapabilityDeclarationListener::class);
		$context->registerEventListener(CustomScopeEvaluatingEvent::class, CapabilityScopeListener::class);

	}//end registerCatalogListeners()

	/**
	 * The listeners that check or complete a publication before OpenRegister writes
	 * it, and those that act on a completed OpenRegister task.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @psalm-suppress InvalidArgument OpenRegister events extend OCP Event.
	 *
	 * @spec exclude Component wiring; subscribes existing listeners, no behaviour of its own.
	 */
	private function registerPublicationChecks(IRegistrationContext $context): void {
		// Refuse a self-relation and mirror caseReference into sourceIdentifiers (REQ-PRS-001, REQ-PRS-003).
		$context->registerEventListener(ObjectCreatingEvent::class, PublicationRelationsListener::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, PublicationRelationsListener::class);

		// Document references (integration-publish-by-reference): refuse a URL
		// that is not a public https address before OpenRegister stores it.
		$context->registerEventListener(ObjectCreatingEvent::class, DocumentReferenceListener::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, DocumentReferenceListener::class);

		// A field with one lawful value for the officer fills itself before the first write (REQ-WMS-004).
		$context->registerEventListener(ObjectCreatingEvent::class, SingleLawfulValueListener::class);
		// A featured subject is shown by its title, so a featured save without one is
		// refused through any API (subjects-as-first-class-records, REQ-SUB-001).
		$context->registerEventListener(ObjectCreatingEvent::class, ThemeFeaturedCheckListener::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, ThemeFeaturedCheckListener::class);

		// A Woo publication does not go public without its mandatory DiWoo metadata,
		// and a document type is stored as its list member's URI (REQ-DWP-002, REQ-DWP-003).
		$context->registerEventListener(ObjectCreatingEvent::class, DiwooCompletenessListener::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, DiwooCompletenessListener::class);

		// A plain language summary is saved with its reading level, and its
		// provenance is the server's to write (publication-plain-language-and-translation, REQ-PPL-001).
		$context->registerEventListener(ObjectCreatingEvent::class, PlainSummaryCheck::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, PlainSummaryCheck::class);

		// A Woo publication is public by law: it cannot be limited to signed-in
		// readers (publications-for-signed-in-readers, REQ-PSR-004).
		$context->registerEventListener(ObjectCreatingEvent::class, PublicationAudienceCheck::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, PublicationAudienceCheck::class);

		// A Woo batch whose review task is rejected in OpenRegister goes back to its
		// author with the task's comment (woo-review-surface, REQ-WRV-002).
		$context->registerEventListener(TaskTerminalEvent::class, BatchReviewTaskListener::class);
		// An agent's withdrawal or archive request is taken when a publisher completes its task (hermiq-ai-tooling REQ-009).
		$context->registerEventListener(TaskTerminalEvent::class, AgentTaskCompletionListener::class);

		// A publication records whether it is complete and public; a source
		// system subscribes to the move to complete (publication-tells-its-source, REQ-PTS-002).
		$context->registerEventListener(ObjectCreatingEvent::class, CompletenessListener::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, CompletenessListener::class);

		// A publication carries its public page and its officer page (REQ-PTS-001).
		$context->registerEventListener(ObjectCreatingEvent::class, PublicationLinksListener::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, PublicationLinksListener::class);

		// A record a published collection publishes is filed under the collection's
		// Woo category before it is written, so it lands in that category's sitemap
		// (capability-rows-verify-scenarios, REQ-CVS-003).
		$context->registerEventListener(ObjectCreatingEvent::class, RuleCategoryListener::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, RuleCategoryListener::class);

	}//end registerPublicationChecks()

	/**
	 * The listeners on OpenRegister register events, and the page render that
	 * provides the manifest config.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @psalm-suppress InvalidArgument OpenRegister events extend OCP Event.
	 *
	 * @spec exclude Component wiring; subscribes existing listeners, no behaviour of its own.
	 */
	private function registerRegisterAndPageListeners(IRegistrationContext $context): void {
		// A seeded catalogue can name another app's register by slug (the
		// applicatielandschap catalogue names stackiq's). When that app is
		// installed after OpenCatalogi, its register event completes the scope
		// (publish-from-stackiq, REQ-PFS-004).
		$context->registerEventListener(RegisterCreatedEvent::class, CatalogScopePendingListener::class);
		$context->registerEventListener(RegisterUpdatedEvent::class, CatalogScopePendingListener::class);

		// Provide the manifest-config initial state on every SPA `index` render,
		// controller-independent. After the AppHost adoption (ADR-040) the `/`
		// index route resolves to OpenRegister's shared AppHost dashboard
		// controller, which serves templates/index.php without OpenCatalogi's
		// register/schema config, so a clean install then rendered no SPA. Hooking
		// the provision to BeforeTemplateRenderedEvent restores it for both the
		// AppHost `/` page and the UiController-served deep-link routes.
		$context->registerEventListener(event: BeforeTemplateRenderedEvent::class, listener: ProvideManifestConfigStateListener::class);
		// Speed: the SPA page carries the walkthrough preferences the shell reads (filinq#2644).
		$context->registerEventListener(event: BeforeTemplateRenderedEvent::class, listener: WalkthroughStateListener::class);
		// Speed: the SPA page carries the setup status the shell reads (nextcloud-vue useSetupStatus).
		$context->registerEventListener(event: BeforeTemplateRenderedEvent::class, listener: SetupStatusStateListener::class);

	}//end registerRegisterAndPageListeners()

	/**
	 * The listeners that check an object before OpenRegister writes it.
	 *
	 * A statutory end date written through any API lands on a working day
	 * (inspection-period-rolls-on-the-calendar, REQ-IPR-002). Once every stored
	 * Woo request moved to dossiq, the request schema is read-only here except
	 * for dossiq's stamp (woo-request-intake-hands-over-to-dossiq, REQ-WHD-004).
	 * A publication under embargo cannot have its publication date moved earlier
	 * by a caller who may not lift an embargo (publication-schedule-guards, REQ-PSG-001).
	 * A new licence on a catalogue or publication comes from the EU licences
	 * authority list (dcat-catalogue-completion, REQ-DCC-001).
	 * A correction to a public publication keeps the earlier public version,
	 * or is refused (publication-withdrawal-aftercare, REQ-PWA-001).
	 * Only an administrator marks a subject as an archive hotspot, with a
	 * reason; the marking sets the subject's appraisal and is audited after the
	 * save (theme-archive-hotspot, REQ-THA-001).
	 * A value-list choice cannot set a normative field of the national list
	 * (woo-value-list-curation, REQ-WVL-001).
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/tasks.md#task-1.1
	 * @spec openspec/changes/archive/2026-12-07-woo-request-intake-hands-over-to-dossiq/specs/woo-request-intake/spec.md#requirement-with-nothing-left-to-migrate-the-request-schema-is-read-only-req-whd-004
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-1.1
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/tasks.md#task-1.4
	 * @spec openspec/changes/archive/2026-11-25-theme-archive-hotspot/tasks.md#task-1.2
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-1.2
	 */
	private function registerWriteGuards(IRegistrationContext $context): void {
		$context->registerEventListener(ObjectCreatingEvent::class, TermRollListener::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, TermRollListener::class);
		$context->registerEventListener(ObjectCreatingEvent::class, HandedOverRecordsListener::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, HandedOverRecordsListener::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, EmbargoGuardListener::class);
		$context->registerEventListener(ObjectCreatingEvent::class, LicenceCheck::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, LicenceCheck::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, PublicationVersionListener::class);
		$context->registerEventListener(ObjectCreatingEvent::class, ThemeHotspotGuard::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, ThemeHotspotGuard::class);
		$context->registerEventListener(ObjectCreatedEvent::class, ThemeHotspotAudit::class);
		$context->registerEventListener(ObjectUpdatedEvent::class, ThemeHotspotAudit::class);
		$context->registerEventListener(ObjectCreatingEvent::class, ValueListChoiceListener::class);
		$context->registerEventListener(ObjectUpdatingEvent::class, ValueListChoiceListener::class);
	}//end registerWriteGuards()

	/**
	 * The listeners on files: re-import a published table when its file is
	 * replaced (data-file-import-failure-alert, REQ-DFA-003), on Nextcloud's
	 * write of the file's content and OpenRegister's restore of an older
	 * version; and stamp the publisher onto a file uploaded to a publication
	 * (REQ-PRO-002, task 2.2d).
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/data-file-import-failure-alert/tasks.md#1.4
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2d
	 */
	private function registerFileListeners(IRegistrationContext $context): void {
		$context->registerEventListener(event: NodeWrittenEvent::class, listener: PublishedTableReimportListener::class);
		$context->registerEventListener(
			event: PublishedTableReimportListener::VERSION_RESTORED_EVENT,
			listener: PublishedTableReimportListener::class
		);
		$context->registerEventListener(event: PublisherStampListener::FILE_ADDED_EVENT, listener: PublisherStampListener::class);
		// Woo metadata suggestions: a document uploaded to a publication asks Hermiq (REQ-WMS-005).
		$context->registerEventListener(
			event: MetadataSuggestionUploadListener::FILE_ADDED_EVENT,
			listener: MetadataSuggestionUploadListener::class
		);
	}//end registerFileListeners()

	/**
	 * The listeners that answer when they are asked for their contributions:
	 * this app's agent tools and its harvest source fetchers to OpenRegister
	 * (harvest-feed-intake, REQ-HFI-001), and the harvest source's obligations
	 * to the obligation overview (woo-obligation-overview, REQ-WOO-002).
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-1.2
	 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/tasks.md#task-1.2
	 */
	private function registerContributions(IRegistrationContext $context): void {
		$context->registerEventListener(event: ToolRegistrationEvent::class, listener: ToolRegistrationListener::class);
		$context->registerEventListener(event: RegisterSourceFetchersEvent::class, listener: RegisterSourceFetchersListener::class);
		$context->registerEventListener(event: ObligationsRequestedEvent::class, listener: HarvestObligationsListener::class);
	}//end registerContributions()
}//end class
