<?php

/**
 * Unit tests for RetentionHotspotHold.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use OCA\OpenCatalogi\Service\RetentionHotspotHold;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A hotspot subject holds a publication; an unreadable subject holds it as unresolved.
 */
#[CoversClass(RetentionHotspotHold::class)]
final class RetentionHotspotHoldTest extends TestCase {

	/**
	 * The hold over the given theme configuration.
	 *
	 * @param array<string, string> $settings The app settings.
	 *
	 * @return RetentionHotspotHold The hold.
	 */
	private function hold(array $settings = ['theme_register' => ' 4 ', 'theme_schema' => '11']): RetentionHotspotHold {
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($settings[$key] ?? $default)
		);

		return new RetentionHotspotHold(config: $config);
	}//end hold()

	/**
	 * An ObjectService double answering the given subjects by id.
	 *
	 * @param array<string, mixed> $subjects The answers by id; a Throwable is thrown.
	 *
	 * @return object The double.
	 */
	private function objects(array $subjects): object {
		return new class ($subjects) {
			/**
			 * The finds asked: id, register, schema.
			 *
			 * @var array<int, array<int, mixed>>
			 */
			public array $finds = [];

			/**
			 * @param array<string, mixed> $subjects The answers.
			 */
			public function __construct(private readonly array $subjects) {
			}

			/**
			 * OpenRegister's ObjectService::find().
			 *
			 * @param string            $id            The id.
			 * @param ObjectFindOptions $options       The scope.
			 * @param bool              $_rbac         Whether RBAC applies.
			 * @param bool              $_multitenancy Whether multitenancy applies.
			 *
			 * @return mixed The answer.
			 */
			public function find(string $id, ObjectFindOptions $options, bool $_rbac, bool $_multitenancy): mixed {
				$this->finds[] = [$id, $options->register, $options->schema, $_rbac];
				$answer = ($this->subjects[$id] ?? null);
				if ($answer instanceof \Throwable) {
					throw $answer;
				}

				return $answer;
			}
		};
	}//end objects()

	/**
	 * A subject named by an object with an id is read from the configured theme register and schema.
	 *
	 * @return void
	 */
	public function testASubjectObjectIsReadByItsIdAndAHotspotHolds(): void {
		$objects = $this->objects(['t-1' => ['title' => 'Rampen', 'archiveHotspot' => true]]);

		$hold = $this->hold()->holdOf(objectService: $objects, publication: ['themes' => [['id' => 't-1'], 't-1']]);

		$this->assertSame(['outcome' => RetentionHotspotHold::BY_HOTSPOT, 'subject' => 'Rampen'], $hold);
		$this->assertSame([['t-1', '4', '11', false]], $objects->finds);
	}//end testASubjectObjectIsReadByItsIdAndAHotspotHolds()

	/**
	 * A subject object named by its uuid is read too; an entity is read through its serialised properties.
	 *
	 * @return void
	 */
	public function testASubjectObjectNamedByItsUuidIsRead(): void {
		$entity = new class () implements \JsonSerializable {
			/**
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return ['archiveHotspot' => true];
			}
		};

		$hold = $this->hold()->holdOf(objectService: $this->objects(['t-2' => $entity]), publication: ['themes' => [['uuid' => 't-2']]]);

		$this->assertSame(['outcome' => RetentionHotspotHold::BY_HOTSPOT, 'subject' => 't-2'], $hold);
	}//end testASubjectObjectNamedByItsUuidIsRead()

	/**
	 * An empty or failing read holds the publication as unresolved; without a theme configuration the scope is unset.
	 *
	 * @return void
	 */
	public function testAnEmptyOrFailingReadIsUnresolved(): void {
		$objects = $this->objects(['t-3' => [], 't-4' => new \RuntimeException('gone')]);
		$hold = $this->hold(settings: []);

		$this->assertSame(['outcome' => RetentionHotspotHold::UNRESOLVED], $hold->holdOf(objectService: $objects, publication: ['themes' => ['t-3']]));
		$this->assertSame(['outcome' => RetentionHotspotHold::UNRESOLVED], $hold->holdOf(objectService: $objects, publication: ['themes' => ['t-4']]));
		$this->assertSame([['t-3', null, null, false], ['t-4', null, null, false]], $objects->finds);
	}//end testAnEmptyOrFailingReadIsUnresolved()

	/**
	 * A subject that is no hotspot holds nothing, and is read once per run.
	 *
	 * @return void
	 */
	public function testAPlainSubjectHoldsNothingAndIsReadOnce(): void {
		$objects = $this->objects(['t-5' => ['title' => 'Verkeer', 'archiveHotspot' => false]]);
		$hold = $this->hold();

		$this->assertNull($hold->holdOf(objectService: $objects, publication: ['themes' => ['t-5', ' ', 7]]));
		$this->assertNull($hold->holdOf(objectService: $objects, publication: ['themes' => [['id' => 't-5']]]));
		$this->assertCount(1, $objects->finds);
	}//end testAPlainSubjectHoldsNothingAndIsReadOnce()

	/**
	 * An unresolved subject stays unresolved when a plain subject follows it, and a later hotspot still holds.
	 *
	 * @return void
	 */
	public function testAnUnresolvedSubjectBeforeAPlainOneIsUnresolved(): void {
		$objects = $this->objects(['t-3' => [], 't-5' => ['title' => 'Verkeer', 'archiveHotspot' => false], 't-6' => ['title' => 'Dijken', 'archiveHotspot' => true]]);
		$hold = $this->hold(settings: []);

		$this->assertSame(['outcome' => RetentionHotspotHold::UNRESOLVED], $hold->holdOf(objectService: $objects, publication: ['themes' => ['t-3', 't-5']]));
		$this->assertSame(['outcome' => RetentionHotspotHold::BY_HOTSPOT, 'subject' => 'Dijken'], $hold->holdOf(objectService: $objects, publication: ['themes' => ['t-3', 't-6']]));
	}//end testAnUnresolvedSubjectBeforeAPlainOneIsUnresolved()
}//end class
