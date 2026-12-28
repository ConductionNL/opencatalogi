<?php

/**
 * Stages an agent's withdrawal or archiving of publications as a task a publisher completes.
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

use OCA\OpenCatalogi\Contract\AgentWithdrawalCall;
use OCA\OpenCatalogi\Contract\AgentWithdrawalInterface;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Contract\PublicationRightsInterface;
use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use Throwable;

/**
 * Turns an agent's request to withdraw or archive into an OpenRegister approval task, one per publication.
 *
 * The decision of 25 Nov 2026 (Ruben): an agent never withdraws or archives a
 * publication itself; the request becomes a task for the publishers group, on
 * the publication, carrying the reason, and only a publisher completing it
 * takes the action. This class writes nothing about the publication. It reads
 * each one with RBAC as the person the agent acts for, so a publication that
 * person cannot see is `not_found`, one they may not change is `forbidden`, and
 * one that cannot take the action now (not public for a withdrawal, already
 * archived) is refused by name instead of queueing a task nobody can act on.
 *
 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
 */
class AgentWithdrawal implements AgentWithdrawalInterface {
	use ReadsPublicationRegister;

	/**
	 * The kind every staged task carries, with the action in its metadata.
	 *
	 * @var string
	 */
	public const KIND = 'approval';

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterLookupInterface      $openRegister OpenRegister's object service and the publication register and schema.
	 * @param PublicationRightsInterface       $rights       The update right on one publication.
	 * @param PublicationStateServiceInterface $states       The state a publication is in.
	 * @param OpenRegisterTasks                $tasks        OpenRegister's task manager, as the person the agent acts for.
	 *
	 * @spec exclude pure framework plumbing: constructor dependency injection.
	 */
	public function __construct(
		private readonly OpenRegisterLookupInterface $openRegister,
		private readonly PublicationRightsInterface $rights,
		private readonly PublicationStateServiceInterface $states,
		private readonly OpenRegisterTasks $tasks,
	) {
	}//end __construct()

	/**
	 * Stage one approval task per publication; every publication that cannot take the action is refused.
	 *
	 * @param AgentWithdrawalCall $call The action, the publication ids (at most MAX_ITEMS) and the reason.
	 *
	 * @return array{staged: list<array{id: string, task: string}>, refused: list<array{id: string, code: string}>}|array{error: string}
	 *         Per item; `error` when tasks are not available or the register is not configured.
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-every-write-runs-the-existing-rbacd-path-as-the-granting-user-req-008
	 */
	public function stage(AgentWithdrawalCall $call): array {
		$actor = $this->tasks->actor();
		if ($actor === null || in_array($call->action, [self::DEPUBLISH, self::ARCHIVE], true) === false) {
			return ['error' => 'tasks_unavailable'];
		}

		$options = $this->publicationOptions();
		if ($options === null) {
			return ['error' => 'not_configured'];
		}

		return $this->stageAll(call: $call, staging: ['actor' => $actor, 'options' => $options]);
	}//end stage()

	/**
	 * Stage a task per publication of the call and say which were staged and which refused.
	 *
	 * @param AgentWithdrawalCall                                $call    The action, the publication ids and the reason.
	 * @param array{actor: string, options: ObjectFindOptions} $staging The requester and the publication read options.
	 *
	 * @return array{staged: list<array{id: string, task: string}>, refused: list<array{id: string, code: string}>}
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
	 */
	private function stageAll(AgentWithdrawalCall $call, array $staging): array {
		$answer = ['staged' => [], 'refused' => []];
		foreach ($call->ids as $id) {
			$request = new AgentWithdrawalRequest(action: $call->action, id: $id, reason: $call->reason, actor: $staging['actor']);
			$staged  = $this->stageOne(request: $request, options: $staging['options']);
			if (isset($staged['task']) === true) {
				$answer['staged'][] = ['id' => $id, 'task' => $staged['task']];
				continue;
			}

			$answer['refused'][] = ['id' => $id, 'code' => $staged['code']];
		}

		return $answer;
	}//end stageAll()

	/**
	 * Stage the task for one publication, or say why not.
	 *
	 * @param AgentWithdrawalRequest $request The action, the publication id, the reason and the requester.
	 * @param ObjectFindOptions      $options The publication register and schema.
	 *
	 * @return array{task: string}|array{code: string} The task id, or `not_found`, `forbidden`, `not_public`,
	 *                                                 `already_archived`, `not_published` or `not_staged`.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectProperties::fromObject() is a pure read of the answer.
	 */
	private function stageOne(AgentWithdrawalRequest $request, ObjectFindOptions $options): array {
		$publication = $this->readPublication(id: $request->id, options: $options);
		if ($publication === null) {
			return ['code' => 'not_found'];
		}

		if ($this->rights->mayUpdate(publication: $publication) === false) {
			return ['code' => 'forbidden'];
		}

		return $this->stageFor(request: $request, publication: $publication);
	}//end stageOne()

	/**
	 * Stage the task for a publication the caller may update, unless its state refuses the action.
	 *
	 * @param AgentWithdrawalRequest $request     The action, the publication id, the reason and the requester.
	 * @param object                 $publication The publication as read with RBAC.
	 *
	 * @return array{task: string}|array{code: string} The task id, or the refusal code.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectProperties::fromObject() is a pure read of the answer.
	 */
	private function stageFor(AgentWithdrawalRequest $request, object $publication): array {
		$properties = ObjectProperties::fromObject(object: $publication);
		$refusal    = $this->stateRefusal(action: $request->action, properties: $properties);
		if ($refusal !== null) {
			return ['code' => $refusal];
		}

		try {
			$uuid = $this->tasks->create(data: $request->taskData(title: (string)($properties['title'] ?? '')), actor: $request->actor);
		} catch (Throwable) {
			return ['code' => 'not_staged'];
		}

		return ['task' => $uuid];
	}//end stageFor()

	/**
	 * Why the publication cannot take the action now, or null.
	 *
	 * @param string               $action     DEPUBLISH or ARCHIVE.
	 * @param array<string, mixed> $properties The publication's properties.
	 *
	 * @return string|null `not_public` for a withdrawal of a publication that is not public or scheduled,
	 *                     `already_archived` for an archived one, `not_published` for an archive of one that
	 *                     was never published (the lifecycle archives only from published), else null.
	 */
	private function stateRefusal(string $action, array $properties): ?string {
		$state  = $this->states->stateOf(publication: $properties);
		$public = [PublicationStateServiceInterface::STATE_PUBLIC, PublicationStateServiceInterface::STATE_SCHEDULED];
		if ($action === self::DEPUBLISH) {
			return $this->refusalWhenNotPublic(state: $state, public: $public);
		}

		if ($state === PublicationStateServiceInterface::STATE_ARCHIVED) {
			return 'already_archived';
		}

		// The lifecycle archives only from `published` (public, scheduled or withdrawn).
		if (in_array($state, [...$public, PublicationStateServiceInterface::STATE_WITHDRAWN], true) === false) {
			return 'not_published';
		}

		return null;
	}//end stateRefusal()

	/**
	 * Why a withdrawal is refused, or null: only a public or scheduled publication can be withdrawn.
	 *
	 * @param string             $state  The publication's state.
	 * @param array<int, string> $public The states that count as public.
	 *
	 * @return string|null `not_public`, else null.
	 */
	private function refusalWhenNotPublic(string $state, array $public): ?string {
		if (in_array($state, $public, true) === false) {
			return 'not_public';
		}

		return null;
	}//end refusalWhenNotPublic()
}//end class
