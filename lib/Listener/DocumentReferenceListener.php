<?php

/**
 * OpenCatalogi Document Reference Listener.
 *
 * Refuses, before OpenRegister stores it, a document reference whose URL is
 * not a public https address (REQ-PBR-001), with the reason the form shows.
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
 *
 * @spec openspec/changes/integration-publish-by-reference/specs/publication-document-references/spec.md#requirement-an-editor-adds-a-document-by-its-public-url-req-pbr-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenCatalogi\Contract\DocumentReferencesInterface;
use OCA\OpenCatalogi\Contract\DocumentReferenceUrlPolicyInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IAppConfig;
use OCP\IUserSession;

/**
 * Stops the save of a reference to a private address.
 *
 * A write without a session (the seed import, a background job) is the
 * system's own and passes. An update that leaves the URL as it was passes too,
 * so the daily check can always record its result.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/integration-publish-by-reference/specs/publication-document-references/spec.md#requirement-an-editor-adds-a-document-by-its-public-url-req-pbr-001
 */
class DocumentReferenceListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param DocumentReferenceUrlPolicyInterface $policy Decides the URL.
	 * @param IAppConfig $config Holds the schema id.
	 * @param IUserSession $userSession The caller.
	 */
	public function __construct(
		private readonly DocumentReferenceUrlPolicyInterface $policy,
		private readonly IAppConfig $config,
		private readonly IUserSession $userSession,
	) {
	}//end __construct()

	/**
	 * Refuse a reference to an address that is not public.
	 *
	 * @param Event $event The pre-save event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integration-publish-by-reference/specs/publication-document-references/spec.md#requirement-an-editor-adds-a-document-by-its-public-url-req-pbr-001
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function handle(Event $event): void {
		if ($event instanceof ObjectCreatingEvent === false && $event instanceof ObjectUpdatingEvent === false) {
			return;
		}

		[$new, $old] = $this->objectsOf(event: $event);
		if ($this->isReference(object: $new) === false || $this->userSession->getUser() === null) {
			return;
		}

		$url = (string)(($new->getObject() ?? [])['url'] ?? '');
		if ($old !== null && $url === (string)(($old->getObject() ?? [])['url'] ?? '')) {
			return;
		}

		$this->refuseUnlessPublic(event: $event, url: $url);
	}//end handle()

	/**
	 * Stop the save with the policy's reason when the address is not public.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event The pre-save event.
	 * @param string                                  $url   The reference's address.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integration-publish-by-reference/specs/publication-document-references/spec.md#requirement-an-editor-adds-a-document-by-its-public-url-req-pbr-001
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function refuseUnlessPublic(ObjectCreatingEvent|ObjectUpdatingEvent $event, string $url): void {
		$reason = $this->policy->refusal(url: $url);
		if ($reason === null) {
			return;
		}

		$event->setErrors(['message' => $reason, 'field' => 'url']);
		$event->stopPropagation();
	}//end refuseUnlessPublic()

	/**
	 * The object being saved and, on an update, the stored one it replaces.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event The pre-save event.
	 *
	 * @return array{0: ObjectEntity, 1: ObjectEntity|null} The new object, and the old one on an update.
	 *
	 * @spec openspec/changes/integration-publish-by-reference/specs/publication-document-references/spec.md#requirement-an-editor-adds-a-document-by-its-public-url-req-pbr-001
	 */
	private function objectsOf(ObjectCreatingEvent|ObjectUpdatingEvent $event): array {
		if ($event instanceof ObjectUpdatingEvent === true) {
			return [$event->getNewObject(), $event->getOldObject()];
		}

		return [$event->getObject(), null];
	}//end objectsOf()

	/**
	 * Whether the object is a documentReference.
	 *
	 * @param ObjectEntity $object The object.
	 *
	 * @return bool True when it is.
	 */
	private function isReference(ObjectEntity $object): bool {
		$schema = $this->config->getValueString('opencatalogi', DocumentReferencesInterface::SCHEMA_KEY, '');
		return $schema !== '' && (string)$object->getSchema() === $schema;
	}//end isReference()
}//end class
