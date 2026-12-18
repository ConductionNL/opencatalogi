<?php

/**
 * Forgets the kept category schema slugs when a stored information category is written.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Listener
 * @package  OCA\OpenCatalogi\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenCatalogi\Service\Disclosure\StoredCategorySchemaSlugs;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Any create, update or delete of an object in the category schema may change which schemas a category names.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
 */
class StoredCategorySchemaSlugsListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param StoredCategorySchemaSlugs $slugs The kept slugs.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function __construct(
		private readonly StoredCategorySchemaSlugs $slugs,
	) {

	}//end __construct()

	/**
	 * Forget the kept slugs when the written object sits in the schema they were read from.
	 *
	 * @param Event $event The object event.
	 *
	 * @return void
	 *
	 * @psalm-suppress TypeDoesNotContainType OpenRegister events extend OCP Event.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function handle(Event $event): void {
		$object = null;
		if ($event instanceof ObjectCreatedEvent || $event instanceof ObjectDeletedEvent) {
			$object = $event->getObject();
		} else if ($event instanceof ObjectUpdatedEvent) {
			$object = $event->getNewObject();
		}

		if ($object === null) {
			return;
		}

		$this->slugs->forgetFor(schemaId: (string)$object->getSchema());

	}//end handle()
}//end class
