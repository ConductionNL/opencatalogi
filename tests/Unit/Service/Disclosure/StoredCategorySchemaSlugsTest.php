<?php

/**
 * Tests for StoredCategorySchemaSlugs and StoredCategorySchemaSlugsListener.
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Disclosure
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

namespace Unit\Service\Disclosure;

use OCA\OpenCatalogi\Listener\StoredCategorySchemaSlugsListener;
use OCA\OpenCatalogi\Service\Disclosure\StoredCategorySchemaSlugs;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The stored categories' schema slugs are kept until a write to the category schema forgets them.
 *
 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
 */
#[CoversClass(StoredCategorySchemaSlugs::class)]
#[CoversClass(StoredCategorySchemaSlugsListener::class)]
final class StoredCategorySchemaSlugsTest extends TestCase {

	/**
	 * The in-memory store behind the cache double.
	 *
	 * @var \ArrayObject<string, mixed>
	 */
	private \ArrayObject $store;

	/**
	 * The kept slugs over an in-memory distributed cache.
	 *
	 * @return StoredCategorySchemaSlugs
	 */
	private function slugs(): StoredCategorySchemaSlugs {
		$store = new \ArrayObject();
		$this->store = $store;
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(static fn (string $key): mixed => $store[$key] ?? null);
		$cache->method('set')->willReturnCallback(
			static function (string $key, mixed $value, int $ttl) use ($store): bool {
				$store[$key] = $value;
				return $ttl === StoredCategorySchemaSlugs::TTL;
			}
		);
		$cache->method('remove')->willReturnCallback(
			static function (string $key) use ($store): bool {
				unset($store[$key]);
				return true;
			}
		);
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->with('opencatalogi_categories')->willReturn($cache);

		return new StoredCategorySchemaSlugs($factory);
	}//end slugs()

	/**
	 * An object in the given schema.
	 *
	 * @param string $schemaId The schema id.
	 *
	 * @return ObjectEntity
	 */
	private function objectIn(string $schemaId): ObjectEntity {
		$object = $this->getMockBuilder(ObjectEntity::class)->disableOriginalConstructor()->addMethods(['getSchema'])->getMock();
		$object->method('getSchema')->willReturn($schemaId);

		return $object;
	}//end objectIn()

	/**
	 * Nothing kept answers null; a put is read back.
	 *
	 * @return void
	 */
	public function testAPutIsReadBack(): void {
		$slugs = $this->slugs();

		$this->assertNull($slugs->get());
		$slugs->put(schemaId: '42', slugs: ['tender', 'award']);
		$this->assertSame(['tender', 'award'], $slugs->get());
		$slugs->put(schemaId: '42', slugs: []);
		$this->assertSame([], $slugs->get());
	}//end testAPutIsReadBack()

	/**
	 * A write in another schema keeps the slugs; a write in the category schema forgets them.
	 *
	 * @return void
	 */
	public function testOnlyTheCategorySchemaForgets(): void {
		$slugs = $this->slugs();
		$slugs->put(schemaId: '42', slugs: ['tender']);

		$slugs->forgetFor(schemaId: '7');
		$this->assertSame(['tender'], $slugs->get());
		$slugs->forgetFor(schemaId: '42');
		$this->assertNull($slugs->get());
	}//end testOnlyTheCategorySchemaForgets()

	/**
	 * A malformed entry reads as nothing kept.
	 *
	 * @return void
	 */
	public function testAMalformedEntryIsNotAnAnswer(): void {
		$slugs = $this->slugs();
		$this->store['stored_category_schema_slugs'] = 'garbage';

		$this->assertNull($slugs->get());
	}//end testAMalformedEntryIsNotAnAnswer()

	/**
	 * The listener forgets on a create, update or delete in the category schema, and on nothing else.
	 *
	 * @return void
	 */
	public function testTheListenerForgetsOnEveryWriteToTheCategorySchema(): void {
		$slugs = $this->slugs();
		$listener = new StoredCategorySchemaSlugsListener($slugs);

		$events = [
			new ObjectCreatedEvent($this->objectIn('42')),
			new ObjectUpdatedEvent($this->objectIn('42'), $this->objectIn('42')),
			new ObjectDeletedEvent($this->objectIn('42')),
		];
		foreach ($events as $event) {
			$slugs->put(schemaId: '42', slugs: ['tender']);
			$listener->handle(new ObjectCreatedEvent($this->objectIn('7')));
			$listener->handle(new Event());
			$this->assertSame(['tender'], $slugs->get());
			$listener->handle($event);
			$this->assertNull($slugs->get(), get_class($event));
		}
	}//end testTheListenerForgetsOnEveryWriteToTheCategorySchema()
}//end class
