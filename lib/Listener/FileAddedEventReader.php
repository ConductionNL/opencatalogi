<?php

/**
 * OpenCatalogi File Added Event Reader.
 *
 * Tells whether an event is OpenRegister's file-added event and carries the
 * methods the file listeners read.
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
 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2d
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCP\EventDispatcher\Event;

/**
 * Recognises OpenRegister's file-added event without importing it, because
 * OpenRegister may be absent.
 */
final class FileAddedEventReader {
	/**
	 * Whether the event is OpenRegister's file-added event, with the methods the file listeners read.
	 *
	 * Asking for the methods keeps a renamed or reshaped event from being read as one.
	 *
	 * @param Event $event The event.
	 *
	 * @return bool True when it can be read as one.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2d
	 */
	public function isFileAdded(Event $event): bool {
		return is_a($event, PublisherStampListener::FILE_ADDED_EVENT) === true
			&& method_exists($event, 'getData') === true
			&& method_exists($event, 'getObjectUuid') === true
			&& method_exists($event, 'getFileId') === true;
	}//end isFileAdded()
}//end class
