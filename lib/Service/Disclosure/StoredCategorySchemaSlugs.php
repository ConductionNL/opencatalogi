<?php

/**
 * The schema slugs the stored information categories name, kept across requests.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Disclosure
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

namespace OCA\OpenCatalogi\Service\Disclosure;

use OCP\ICache;
use OCP\ICacheFactory;

/**
 * The schema slugs the stored information categories name, kept across requests.
 *
 * Every publication create asks WooCategoryRegistry::mayDeclare(), and answering
 * it searched the stored categories once per request. The answer is kept here in
 * the distributed cache together with the id of the category schema it was read
 * from; StoredCategorySchemaSlugsListener forgets it on every create, update or
 * delete of an object in that schema. The entry expires after TTL seconds as a
 * backstop for a category write that raised no event.
 *
 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
 */
class StoredCategorySchemaSlugs {

	/**
	 * Seconds the slugs are kept when no category write forgets them first.
	 *
	 * @var integer
	 */
	public const TTL = 300;

	/**
	 * The cache key of the one entry.
	 *
	 * @var string
	 */
	private const KEY = 'stored_category_schema_slugs';

	/**
	 * The distributed cache the entry lives in.
	 *
	 * @var ICache
	 */
	private ICache $cache;

	/**
	 * Constructor.
	 *
	 * @param ICacheFactory $cacheFactory Gives the distributed cache.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function __construct(ICacheFactory $cacheFactory) {
		$this->cache = $cacheFactory->createDistributed('opencatalogi_categories');

	}//end __construct()

	/**
	 * The kept slugs, or null when none are kept.
	 *
	 * @return array<int, string>|null The slugs.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function get(): ?array {
		$entry = $this->cache->get(self::KEY);
		if (is_array($entry) === false || is_array($entry['slugs'] ?? null) === false) {
			return null;
		}

		return array_values(array_filter($entry['slugs'], 'is_string'));

	}//end get()

	/**
	 * Keep the slugs read from the category schema with this id; without an id nothing is kept.
	 *
	 * @param string|null        $schemaId The id of the schema the categories were read from, null when the read failed.
	 * @param array<int, string> $slugs    The slugs.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function put(?string $schemaId, array $slugs): void {
		if ($schemaId === null) {
			return;
		}

		$this->cache->set(self::KEY, ['schemaId' => $schemaId, 'slugs' => array_values($slugs)], self::TTL);

	}//end put()

	/**
	 * Forget the kept slugs when they were read from this schema.
	 *
	 * @param string $schemaId The schema of the object that was written.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function forgetFor(string $schemaId): void {
		$entry = $this->cache->get(self::KEY);
		if (is_array($entry) === true && (string)($entry['schemaId'] ?? '') === $schemaId) {
			$this->cache->remove(self::KEY);
		}

	}//end forgetFor()
}//end class
