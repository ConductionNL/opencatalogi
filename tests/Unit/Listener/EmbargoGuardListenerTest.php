<?php

/**
 * Unit tests for EmbargoGuardListener: only an update of a stored publication
 * is checked, and a refusal stops the update with the embargo date named.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
 */

declare(strict_types=1);

namespace Unit\Listener;

use OCA\OpenCatalogi\Listener\EmbargoGuardListener;
use OCA\OpenCatalogi\Service\Publication\EmbargoGuard;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Listener\EmbargoGuardListener
 */
final class EmbargoGuardListenerTest extends TestCase {

	private const PUBLICATION_SCHEMA = '12';

	/**
	 * A refused update of a stored publication stops, with the guard's refusal and the embargo date in the message.
	 *
	 * @return void
	 */
	public function testARefusedUpdateStopsWithTheEmbargoDateNamed(): void {
		$event = $this->update(schema: self::PUBLICATION_SCHEMA, withOld: true);

		$this->listener(refusal: ['embargoUntil' => '2027-01-01T00:00:00+00:00', 'reason' => 'embargo'])->handle($event);

		self::assertTrue(condition: $event->isPropagationStopped());
		self::assertSame(expected: 'embargo', actual: $event->getErrors()['reason']);
		self::assertStringContainsString(needle: 'under embargo until 2027-01-01T00:00:00+00:00', haystack: $event->getErrors()['message']);
	}//end testARefusedUpdateStopsWithTheEmbargoDateNamed()

	/**
	 * An update the guard allows goes on untouched.
	 *
	 * @return void
	 */
	public function testAnAllowedUpdateGoesOn(): void {
		$event = $this->update(schema: self::PUBLICATION_SCHEMA, withOld: true);

		$this->listener(refusal: null)->handle($event);

		self::assertFalse(condition: $event->isPropagationStopped());
		self::assertSame(expected: [], actual: $event->getErrors());
	}//end testAnAllowedUpdateGoesOn()

	/**
	 * A create, an update without the stored object, another schema and an unconfigured schema are never checked.
	 *
	 * @return void
	 */
	public function testOnlyAnUpdateOfAStoredPublicationIsChecked(): void {
		$events = [
			new ObjectCreatingEvent(object: $this->entity(schema: self::PUBLICATION_SCHEMA)),
			$this->update(schema: self::PUBLICATION_SCHEMA, withOld: false),
			$this->update(schema: '99', withOld: true),
		];
		foreach ($events as $event) {
			$this->listener(refusal: ['embargoUntil' => 'x'], checked: false)->handle($event);
			self::assertFalse(condition: $event->isPropagationStopped());
		}

		// An unconfigured schema matches nothing, not even an object without a schema.
		$event = $this->update(schema: '', withOld: true);
		$this->listener(refusal: ['embargoUntil' => 'x'], checked: false, schema: '')->handle($event);
		self::assertFalse(condition: $event->isPropagationStopped());
	}//end testOnlyAnUpdateOfAStoredPublicationIsChecked()

	/**
	 * The listener over a guard answering this refusal.
	 *
	 * @param array<string, mixed>|null $refusal The guard's answer.
	 * @param bool                      $checked Whether the guard must be asked.
	 * @param string                    $schema  The configured publication schema.
	 *
	 * @return EmbargoGuardListener The listener.
	 */
	private function listener(?array $refusal, bool $checked=true, string $schema=self::PUBLICATION_SCHEMA): EmbargoGuardListener {
		$guard = $this->createMock(originalClassName: EmbargoGuard::class);
		$asked = self::never();
		if ($checked === true) {
			$asked = self::once();
		}

		$guard->expects($asked)->method('check')->willReturn($refusal);

		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')->willReturn($schema);

		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));

		return new EmbargoGuardListener(
			guard: $guard,
			userSession: $this->createMock(originalClassName: IUserSession::class),
			config: $config,
			l10n: $l10n
		);
	}//end listener()

	/**
	 * An update of an object of this schema.
	 *
	 * @param string $schema  The object's schema.
	 * @param bool   $withOld Whether the stored object travels along.
	 *
	 * @return ObjectUpdatingEvent The event.
	 */
	private function update(string $schema, bool $withOld): ObjectUpdatingEvent {
		$old = null;
		if ($withOld === true) {
			$old = $this->entity(schema: $schema);
		}

		return new ObjectUpdatingEvent(newObject: $this->entity(schema: $schema), oldObject: $old);
	}//end update()

	/**
	 * An object of this schema.
	 *
	 * @param string $schema The schema.
	 *
	 * @return ObjectEntity The object.
	 */
	private function entity(string $schema): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setSchema($schema);
		$entity->setObject(['title' => 'A']);

		return $entity;
	}//end entity()
}//end class
