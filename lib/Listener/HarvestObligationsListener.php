<?php

/**
 * Answers the obligation overview for the harvest source.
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
 * @spec openspec/changes/woo-obligation-overview/specs/woo-compliance/spec.md#requirement-harvested-items-count-as-a-source-req-woo-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenCatalogi\Event\ObligationsRequestedEvent;
use OCA\OpenCatalogi\Service\Harvest\HarvestObligations;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * When the overview asks the `harvest` source, answer with the obligations of
 * the harvested items. A failure is left to the overview, which shows the
 * source as unread with its reason.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/woo-obligation-overview/specs/woo-compliance/spec.md#requirement-harvested-items-count-as-a-source-req-woo-002
 */
class HarvestObligationsListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param HarvestObligations $obligations Reads the harvested items' obligations.
	 */
	public function __construct(
		private readonly HarvestObligations $obligations,
	) {
	}//end __construct()

	/**
	 * Answer for the harvest source, and for no other.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-obligation-overview/tasks.md#task-1.2
	 */
	public function handle(Event $event): void {
		if (($event instanceof ObligationsRequestedEvent) === false || $event->getAppId() !== HarvestObligations::SOURCE) {
			return;
		}

		$event->setObligations($this->obligations->read());
	}//end handle()
}//end class
