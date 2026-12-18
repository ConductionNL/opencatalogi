<?php
/**
 * Embargo guard listener
 *
 * Runs the embargo guard on every update of a publication, so a save through
 * OpenCatalogi or OpenRegister's object API that would release a publication
 * under embargo early is refused before it is stored.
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
 * @spec openspec/changes/publication-schedule-guards/specs/publications/spec.md#requirement-an-embargo-refuses-every-write-that-would-release-the-record-early-req-psg-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenCatalogi\Service\Publication\EmbargoGuard;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IUserSession;

/**
 * Refuses an update that moves a publication's embargo earlier.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/publication-schedule-guards/specs/publications/spec.md#requirement-an-embargo-refuses-every-write-that-would-release-the-record-early-req-psg-001
 */
class EmbargoGuardListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param EmbargoGuard $guard       Decides whether the write releases the record early.
	 * @param IUserSession $userSession The writing user.
	 * @param IAppConfig   $config      Names the publication schema.
	 * @param IL10N        $l10n        Translates the refusal.
	 */
	public function __construct(
		private readonly EmbargoGuard $guard,
		private readonly IUserSession $userSession,
		private readonly IAppConfig $config,
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * Check a publication that is about to be updated.
	 *
	 * An update without the stored object carries no embargo to keep.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-1.1
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function handle(Event $event): void {
		if ($this->updatesAPublication(event: $event) === false) {
			return;
		}

		$refusal = $this->guard->check(
			old: ($event->getOldObject()->getObject() ?? []),
			new: ($event->getNewObject()->getObject() ?? []),
			caller: $this->userSession->getUser()
		);
		if ($refusal !== null) {
			$this->refuse(event: $event, refusal: $refusal);
		}
	}//end handle()

	/**
	 * Whether the event updates an existing object of the publication schema.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return bool True for an update of a stored publication.
	 *
	 * @psalm-assert-if-true ObjectUpdatingEvent $event
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function updatesAPublication(Event $event): bool {
		if ($event instanceof ObjectUpdatingEvent === false || $event->getOldObject() === null) {
			return false;
		}

		$schema = $this->config->getValueString('opencatalogi', 'publication_schema', '');

		return $schema !== '' && (string)$event->getNewObject()->getSchema() === $schema;
	}//end updatesAPublication()

	/**
	 * Refuse the update with the guard's refusal and a message naming the embargo date.
	 *
	 * @param ObjectUpdatingEvent  $event   The update.
	 * @param array<string, mixed> $refusal The guard's refusal.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function refuse(ObjectUpdatingEvent $event, array $refusal): void {
		$message = $this->l10n->t(
			'This publication is under embargo until %s. Only a user who may lift an embargo can move its publication date earlier.',
			[($refusal['embargoUntil'] ?? '?')]
		);
		$event->setErrors(array_merge($refusal, ['message' => $message]));
		$event->stopPropagation();
	}//end refuse()
}//end class
