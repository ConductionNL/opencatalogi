<?php

/**
 * Agent publishing on the publication lifecycle
 *
 * An agent publishes only what a human moved to `approved`, through the same
 * checks and lifecycle transition as the publish button, as the person whose
 * session the agent acts in.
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
 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenCatalogi\Contract\AgentPublishingInterface;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Contract\PublicationRightsInterface;
use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use Throwable;

/**
 * Publishes approved publications for an agent, one item at a time, each refusal named.
 *
 * The human approval is the publication's own review: a publisher or reviewer
 * moved it to `approved` in the screen. The agent cannot approve, so a draft or
 * a publication still in review is refused even where review is switched off.
 * Every other check is the publish button's: the publish right, the update
 * right on the item, an embargo, and a publication without documents (the
 * agent cannot confirm that one). An embargo is judged with nobody allowed to
 * lift it: an agent never releases an embargoed publication early, even for a
 * person who may; that person lifts it in the screen.
 *
 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
 */
class AgentPublishing implements AgentPublishingInterface {

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterLookupInterface      $openRegister OpenRegister's object service and the publication register and schema.
	 * @param PublicationRightsInterface       $rights       The publish right, and the update right on one publication.
	 * @param PublicationStateServiceInterface $states       The record a publish now stores.
	 * @param PublishTransition                $publisher    The lifecycle transition, the embargo check and the document count.
	 *
	 * @spec exclude pure framework plumbing: constructor dependency injection.
	 */
	public function __construct(
		private readonly OpenRegisterLookupInterface $openRegister,
		private readonly PublicationRightsInterface $rights,
		private readonly PublicationStateServiceInterface $states,
		private readonly PublishTransition $publisher,
	) {
	}//end __construct()

	/**
	 * Publish each approved publication; every other one is refused with its reason.
	 *
	 * @param list<string> $ids The publication ids, at most MAX_ITEMS.
	 *
	 * @return array{published: list<string>, refused: list<array{id: string, code: string}>}|array{error: string}
	 *         Per item; `error` only when the register is not configured. A caller who may not publish
	 *         is refused per item, in the publish button's order, so the same user gets the same refusal.
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-every-write-runs-the-existing-rbacd-path-as-the-granting-user-req-008
	 */
	public function publishApproved(array $ids): array {
		$options = $this->target();
		if ($options === null) {
			return ['error' => 'not_configured'];
		}

		$codes = array_map(fn (string $id): ?string => $this->publishOne(id: $id, options: $options), $ids);

		return self::outcome(ids: $ids, codes: $codes);
	}//end publishApproved()

	/**
	 * Where publications live, or null when the register or schema is not configured.
	 *
	 * @return ObjectFindOptions|null The publication register and schema.
	 */
	private function target(): ?ObjectFindOptions {
		try {
			$target = $this->openRegister->registerConfiguration(registerKey: 'publication_register', schemaKey: 'publication_schema');
		} catch (Throwable) {
			return null;
		}

		$register = (string)($target['register'] ?? '');
		$schema   = (string)($target['schema'] ?? '');
		if ($register === '' || $schema === '') {
			return null;
		}

		return new ObjectFindOptions(register: $register, schema: $schema);
	}//end target()

	/**
	 * Sort the ids into the published and the refused, each refusal with its code.
	 *
	 * @param list<string>      $ids   The publication ids.
	 * @param list<string|null> $codes The refusal code per id, or null when it was published.
	 *
	 * @return array{published: list<string>, refused: list<array{id: string, code: string}>} The answer per item.
	 */
	private static function outcome(array $ids, array $codes): array {
		$answer = ['published' => [], 'refused' => []];
		foreach ($codes as $index => $code) {
			if ($code === null) {
				$answer['published'][] = $ids[$index];
				continue;
			}

			$answer['refused'][] = ['id' => $ids[$index], 'code' => $code];
		}

		return $answer;
	}//end outcome()

	/**
	 * Publish one publication, or say why not.
	 *
	 * @param string            $id      The publication id.
	 * @param ObjectFindOptions $options The publication register and schema.
	 *
	 * @return string|null Null when published; else `not_found`, `forbidden`, `not_a_publisher`,
	 *                     `not_approved`, `embargo_holds`, `no_documents` or `not_published`.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectProperties::fromObject() is a pure read of the answer.
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-every-write-runs-the-existing-rbacd-path-as-the-granting-user-req-008
	 */
	private function publishOne(string $id, ObjectFindOptions $options): ?string {
		$publication = $this->read(id: $id, options: $options);
		if ($publication === null) {
			return 'not_found';
		}

		return ($this->refusal(id: $id, publication: $publication) ?? $this->publishNow(id: $id, publication: $publication));
	}//end publishOne()

	/**
	 * Read one publication with the caller's rights, or null when it cannot be read.
	 *
	 * @param string            $id      The publication id.
	 * @param ObjectFindOptions $options The publication register and schema.
	 *
	 * @return object|null The publication.
	 */
	private function read(string $id, ObjectFindOptions $options): ?object {
		try {
			$publication = $this->openRegister->objectService()->find(id: $id, options: $options, _rbac: true);
		} catch (Throwable) {
			return null;
		}

		if (is_object($publication) === true) {
			return $publication;
		}

		return null;
	}//end read()

	/**
	 * Publish a publication that passed the checks.
	 *
	 * @param string $id          The publication id.
	 * @param object $publication The publication as read with RBAC.
	 *
	 * @return string|null Null when published, else `not_published`.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectProperties::fromObject() is a pure read of the answer.
	 */
	private function publishNow(string $id, object $publication): ?string {
		try {
			$record = $this->states->publishedRecord(publication: ObjectProperties::fromObject(object: $publication));
			$this->publisher->publish(id: $id, stored: 'approved', publicationDate: (string)$record['publicationDate']);
		} catch (Throwable) {
			return 'not_published';
		}

		return null;
	}//end publishNow()

	/**
	 * Why the publish button would refuse this publication for the caller, or null.
	 *
	 * The order is the button's (`PublicationStateController::guardPublish()`): the
	 * update right on the item before the publish right, so a write the screen
	 * refuses for this user fails here with the same domain error.
	 *
	 * @param string $id          The publication id.
	 * @param object $publication The publication as read with RBAC.
	 *
	 * @return string|null The refusal code, or null.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectProperties::fromObject() is a pure read of the answer.
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-every-write-runs-the-existing-rbacd-path-as-the-granting-user-req-008
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function refusal(string $id, object $publication): ?string {
		if ($this->rights->mayUpdate(publication: $publication) === false) {
			return 'forbidden';
		}

		if ($this->rights->mayPublish() === false) {
			return 'not_a_publisher';
		}

		$stateRefusal = $this->stateRefusal(properties: ObjectProperties::fromObject(object: $publication));
		if ($stateRefusal === null && $this->publisher->documentCount(id: $id, publication: $publication) === 0) {
			return 'no_documents';
		}

		return $stateRefusal;
	}//end refusal()

	/**
	 * Why the publication's state refuses publishing: not approved, or an embargo holds; null when it may go.
	 *
	 * @param array<string, mixed> $properties The publication's properties.
	 *
	 * @return string|null The refusal code.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function stateRefusal(array $properties): ?string {
		if (trim((string)($properties['status'] ?? '')) !== 'approved') {
			return 'not_approved';
		}

		$veto = $this->publisher->embargoVeto(
			stored: $properties,
			record: $this->states->publishedRecord(publication: $properties),
			caller: null
		);
		if ($veto !== null) {
			return 'embargo_holds';
		}

		return null;
	}//end stateRefusal()
}//end class
