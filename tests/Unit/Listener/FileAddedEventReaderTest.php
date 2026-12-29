<?php

/**
 * Unit tests for FileAddedEventReader.
 *
 * @category Test
 * @package  Unit\Listener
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

namespace Unit\Listener;

use OCA\OpenCatalogi\Listener\FileAddedEventReader;
use OCA\OpenCatalogi\Listener\PublisherStampListener;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\TestCase;

/**
 * The reader accepts only OpenRegister's file-added event.
 */
class FileAddedEventReaderTest extends TestCase {
	/**
	 * An event that is not OpenRegister's file-added event is refused.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2d
	 *
	 * @return void
	 */
	public function testAnotherEventIsNotAFileAddedEvent(): void {
		$this->assertFalse(condition: (new FileAddedEventReader())->isFileAdded(event: new Event()));
	}//end testAnotherEventIsNotAFileAddedEvent()

	/**
	 * An OpenRegister file-added event with the methods the listeners read is accepted.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2d
	 *
	 * @return void
	 */
	public function testTheFileAddedEventIsRecognised(): void {
		$class = PublisherStampListener::FILE_ADDED_EVENT;
		if (class_exists(class: $class) === false) {
			$this->markTestSkipped(message: 'OpenRegister\'s FileAddedEvent is not on the autoload path.');
		}

		$event = new $class(objectUuid: 'pub-1', fileId: 42, data: []);

		$this->assertTrue(condition: (new FileAddedEventReader())->isFileAdded(event: $event));
		$this->assertTrue(condition: PublisherStampListener::isFileAddedEvent(event: $event));
	}//end testTheFileAddedEventIsRecognised()
}//end class
