<?php

/**
 * The public page and the officer page of a publication.
 *
 * A source system that creates a publication through OpenRegister gets both
 * pages back: `publicUrl`, where the public reads it, and `officerUrl`, where
 * an officer works on it in OpenCatalogi (publication-tells-its-source,
 * REQ-PTS-001).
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
 *
 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenCatalogi\Service\Portal\PublicationLinker;
use OCP\IAppConfig;
use OCP\IURLGenerator;

/**
 * Builds `publicUrl` and `officerUrl` for a publication.
 *
 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
 */
class PublicationLinks {

	/**
	 * The two properties, in the order they are written.
	 *
	 * @var array<int, string>
	 */
	public const PROPERTIES = ['publicUrl', 'officerUrl'];

	/**
	 * Placeholder catalogue slug of the officer page template (matches the route requirement).
	 *
	 * @var string
	 */
	private const SLUG_PLACEHOLDER = 'catalog-slug-placeholder';

	/**
	 * Placeholder publication id of the officer page template (matches the route requirement).
	 *
	 * @var string
	 */
	private const ID_PLACEHOLDER = 'publication-id-placeholder';

	/**
	 * Constructor.
	 *
	 * @param PublicationLinker  $linker   Builds the public page.
	 * @param CatalogSchemaSlugs $catalogs Finds the catalogue that lists the publication's schema.
	 * @param IURLGenerator      $urls     Builds the officer page.
	 * @param IAppConfig         $config   Holds the default catalogue.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	public function __construct(
		private readonly PublicationLinker $linker,
		private readonly CatalogSchemaSlugs $catalogs,
		private readonly IURLGenerator $urls,
		private readonly IAppConfig $config,
	) {
	}//end __construct()

	/**
	 * Both pages of a publication.
	 *
	 * `officerUrl` opens the publication in the first catalogue whose
	 * `schemas` include its schema. Without one it opens the publications of
	 * the default catalogue (`publication_url_catalog`), and it is empty when
	 * that is empty too. Without a uuid both are empty.
	 *
	 * @param string $uuid   The publication uuid.
	 * @param string $schema The publication's schema id.
	 *
	 * @return array{publicUrl: string, officerUrl: string} The two pages.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	public function for(string $uuid, string $schema): array {
		if ($uuid === '') {
			return ['publicUrl' => '', 'officerUrl' => ''];
		}

		return [
			'publicUrl'  => $this->linker->publicUrl(id: $uuid),
			'officerUrl' => $this->officerUrl(uuid: $uuid, schema: $schema),
		];
	}//end for()

	/**
	 * The officer page of a publication.
	 *
	 * @param string $uuid   The publication uuid.
	 * @param string $schema The publication's schema id.
	 *
	 * @return string The absolute link, or ''.
	 */
	private function officerUrl(string $uuid, string $schema): string {
		$slug = $this->catalogs->getCatalogSlugForSchema(schemaId: $schema);
		if ($slug !== null) {
			return $this->publicationPage(slug: $slug, uuid: $uuid);
		}

		$default = trim($this->config->getValueString('opencatalogi', 'publication_url_catalog', ''));
		if ($default === '') {
			return '';
		}

		return $this->urls->linkToRouteAbsolute('opencatalogi.ui.publicationsIndex', ['catalogSlug' => $default]);
	}//end officerUrl()

	/**
	 * The officer page of a publication in a catalogue.
	 *
	 * Nextcloud's router keeps a generated URL per route and parameter set, so a new
	 * uuid every create missed that cache and made the router load and parse all of
	 * this app's routes on an OpenRegister request. The page is generated once with
	 * fixed placeholders (a cache hit from then on) and the two path segments are put
	 * in. Only for values the router writes unchanged, the characters the route's
	 * requirement allows; any other value goes through the router as before.
	 *
	 * @param string $slug The catalogue slug.
	 * @param string $uuid The publication uuid.
	 *
	 * @return string The absolute link.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	private function publicationPage(string $slug, string $uuid): string {
		$route = 'opencatalogi.ui.publicationsPage';
		$plain = '/^[A-Za-z0-9-]+$/';
		if (preg_match($plain, $slug) !== 1 || preg_match($plain, $uuid) !== 1) {
			return $this->urls->linkToRouteAbsolute($route, ['catalogSlug' => $slug, 'id' => $uuid]);
		}

		$template = $this->urls->linkToRouteAbsolute($route, ['catalogSlug' => self::SLUG_PLACEHOLDER, 'id' => self::ID_PLACEHOLDER]);
		$tail = '/' . self::SLUG_PLACEHOLDER . '/' . self::ID_PLACEHOLDER;
		if (str_ends_with($template, $tail) === false) {
			return $this->urls->linkToRouteAbsolute($route, ['catalogSlug' => $slug, 'id' => $uuid]);
		}

		return substr($template, 0, -strlen($tail)) . '/' . $slug . '/' . $uuid;
	}//end publicationPage()
}//end class
