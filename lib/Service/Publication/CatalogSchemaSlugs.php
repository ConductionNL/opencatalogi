<?php

/**
 * Which catalogue lists a schema, kept across requests.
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
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenCatalogi\Service\CatalogiService;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IAppConfig;

/**
 * Which catalogue lists a schema, kept across requests.
 *
 * A publication create and update ask this for the officer link (REQ-PTS-001), and
 * answering it searches every catalogue. The answer per schema id is kept in the
 * distributed cache; CatalogCacheEventListener forgets them all on every catalogue
 * create, update or delete. The key carries the configured catalogue register and
 * schema, and the entry expires after TTL seconds as a backstop for a catalogue
 * write that raised no event.
 *
 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
 */
class CatalogSchemaSlugs {

	/**
	 * Seconds the answers are kept when no catalogue write forgets them first.
	 *
	 * @var integer
	 */
	public const TTL = 300;

	/**
	 * The distributed cache the answers live in.
	 *
	 * @var ICache
	 */
	private ICache $cache;

	/**
	 * Constructor.
	 *
	 * @param CatalogiService $catalogs     Finds the catalogue that lists a schema.
	 * @param ICacheFactory   $cacheFactory Gives the distributed cache.
	 * @param IAppConfig      $config       Holds the catalogue register and schema.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	public function __construct(
		private readonly CatalogiService $catalogs,
		ICacheFactory $cacheFactory,
		private readonly IAppConfig $config,
	) {
		$this->cache = $cacheFactory->createDistributed('opencatalogi_catalogs');

	}//end __construct()

	/**
	 * The slug of the first catalogue that lists the schema, or null when none does.
	 *
	 * @param string $schemaId The schema id.
	 *
	 * @return string|null The slug.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	public function getCatalogSlugForSchema(string $schemaId): ?string {
		if ($schemaId === '') {
			return null;
		}

		$key = $this->key();
		$known = $this->known(key: $key);

		// A stored null is an answer too: no catalogue lists the schema.
		if (array_key_exists($schemaId, $known) === true) {
			return $known[$schemaId];
		}

		$slug = $this->catalogs->getCatalogSlugForSchema(schemaId: $schemaId);
		$known[$schemaId] = $slug;
		$this->cache->set($key, $known, self::TTL);

		return $slug;

	}//end getCatalogSlugForSchema()

	/**
	 * The schema-to-slug answers cached so far; none when the cache holds no list.
	 *
	 * @param string $key The cache key.
	 *
	 * @return array<string, string|null> The answers by schema id.
	 */
	private function known(string $key): array {
		$known = $this->cache->get($key);
		if (is_array($known) === false) {
			return [];
		}

		return $known;
	}//end known()

	/**
	 * Forget every answer, so the next question searches the catalogues again.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	public function forget(): void {
		$this->cache->remove($this->key());

	}//end forget()

	/**
	 * Cache key for the configured catalogue register and schema.
	 *
	 * @return string The key.
	 */
	private function key(): string {
		return 'catalog_schema_slugs_' . $this->config->getValueString('opencatalogi', 'catalog_register', '')
			. '_' . $this->config->getValueString('opencatalogi', 'catalog_schema', '');

	}//end key()
}//end class
