<?php

/**
 * Reads a website's pages through its sitemap for OpenRegister's harvest.
 *
 * Reads the sitemap (or sitemap index) at `sourceUrl`, fetches every page it
 * lists through the guarded client, and takes from each page its first
 * schema.org JSON-LD block of the feed's types, keyed by the page's canonical
 * URL. A page without such a block is reported as skipped. A page that cannot
 * be read (an error status, or an address the outbound guard refuses) is
 * reported by its URL and makes the run incomplete, so OpenRegister tombstones
 * nothing on its account. A website is always read whole.
 *
 * @category Harvest
 * @package  OCA\OpenCatalogi\Harvest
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
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-a-website-or-cms-is-a-standing-harvest-source-req-hpp-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use DOMDocument;
use DOMXPath;
use RuntimeException;
use Throwable;

/**
 * The `opencatalogi.website-sitemap` source fetcher.
 *
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-a-website-or-cms-is-a-standing-harvest-source-req-hpp-002
 */
class WebsiteSitemapFetcher extends PagedBatchFetcher {

	/**
	 * The source type this fetcher serves.
	 */
	public const TYPE = 'opencatalogi.website-sitemap';

	/**
	 * The name forms list the type under.
	 */
	public const DISPLAY_NAME = 'Website (sitemap and schema.org JSON-LD)';

	/**
	 * The schema.org types a page is read for when the feed names none.
	 *
	 * @var array<int, string>
	 */
	public const DEFAULT_TYPES = ['Article', 'NewsArticle', 'WebPage', 'GovernmentService', 'DigitalDocument'];

	/**
	 * How deep sitemap indexes are followed.
	 */
	public const MAX_INDEX_DEPTH = 2;

	/**
	 * What `sourceUrl` points at.
	 *
	 * @return string The description.
	 */
	protected function sourceUrlDescription(): string {
		return 'The address of the website\'s sitemap.xml or sitemap index.';
	}//end sourceUrlDescription()

	/**
	 * The schema.org types a feed reads pages for.
	 *
	 * @return array<string, array<string, mixed>> The JSON schema properties.
	 */
	protected function extraConfigProperties(): array {
		return [
			'types' => [
				'type' => 'array',
				'items' => ['type' => 'string'],
				'title' => 'Page types',
				'description' => 'The schema.org types a page is read for; ' . implode(', ', self::DEFAULT_TYPES) . ' when left empty.',
			],
		];
	}//end extraConfigProperties()

	/**
	 * The schema.org types this run reads pages for.
	 *
	 * @param HarvestRead $read The run.
	 *
	 * @return array<int, string> The types, by their short name.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.5
	 */
	protected function typesOf(HarvestRead $read): array {
		$types = (($read->source->getConfig() ?? [])['types'] ?? null);
		if (is_array($types) === false) {
			return self::DEFAULT_TYPES;
		}

		$types = array_values(array_filter($types, static fn (mixed $type): bool => is_string($type) === true && trim($type) !== ''));
		if ($types === []) {
			return self::DEFAULT_TYPES;
		}

		return array_map(static fn (string $type): string => trim($type), $types);
	}//end typesOf()

	/**
	 * Read every page the sitemap lists, keyed by canonical URL.
	 *
	 * @param HarvestRead $read The run; a website is always read whole.
	 *
	 * @return bool Whether every page could be read.
	 *
	 * @throws RuntimeException When the sitemap itself cannot be read.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.5
	 */
	protected function readSource(HarvestRead $read): bool {
		$types    = $this->typesOf(read: $read);
		$complete = true;
		foreach ($this->pagesOf(read: $read, place: ['sitemap' => $read->sourceUrl(), 'depth' => 0]) as $pageUrl) {
			try {
				$this->readPage(read: $read, pageUrl: $pageUrl, types: $types);
			} catch (Throwable $e) {
				$read->collected->skip(externalId: $pageUrl, message: $e->getMessage());
				$complete = false;
			}
		}

		return $complete;
	}//end readSource()

	/**
	 * The page addresses a sitemap lists, following a sitemap index.
	 *
	 * @param HarvestRead $read    The run.
	 * @param array{sitemap: string, depth: int} $place The sitemap, and how many indexes deep it is.
	 *
	 * @return array<int, string> The page addresses, each once, at most MAX_PAGES.
	 *
	 * @throws RuntimeException When a sitemap cannot be read, or indexes nest too deep.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.5
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function pagesOf(HarvestRead $read, array $place): array {
		['sitemap' => $sitemap, 'depth' => $depth] = $place;
		$xpath = $read->xml(url: $sitemap, what: 'sitemap');
		$pages = $this->locations(xpath: $xpath, entry: 'url');

		$children = $this->locations(xpath: $xpath, entry: 'sitemap');
		if ($children !== [] && $depth >= self::MAX_INDEX_DEPTH) {
			throw new RuntimeException('The sitemap index ' . $sitemap . ' nests deeper than ' . self::MAX_INDEX_DEPTH . ' levels.');
		}

		foreach ($children as $child) {
			$pages = array_merge($pages, $this->pagesOf(read: $read, place: ['sitemap' => $child, 'depth' => ($depth + 1)]));
		}

		return array_slice(array_values(array_unique($pages)), 0, self::MAX_PAGES);
	}//end pagesOf()

	/**
	 * The `loc` of every `url` or `sitemap` entry, whatever namespace prefix the sitemap uses.
	 *
	 * @param DOMXPath $xpath The sitemap.
	 * @param string   $entry `url` or `sitemap`.
	 *
	 * @return array<int, string> The addresses.
	 */
	private function locations(DOMXPath $xpath, string $entry): array {
		$query = '/*/*[local-name()="' . $entry . '"]/*[local-name()="loc"]';
		$found = [];
		foreach ($xpath->query($query) as $loc) {
			$address = trim((string) $loc->textContent);
			if ($address !== '') {
				$found[] = $address;
			}
		}

		return $found;
	}//end locations()

	/**
	 * Read one page and collect its first JSON-LD node of the types, or report it skipped.
	 *
	 * @param HarvestRead        $read    The run.
	 * @param string             $pageUrl The page.
	 * @param array<int, string> $types   The schema.org types.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the page cannot be read.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.5
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function readPage(HarvestRead $read, string $pageUrl, array $types): void {
		$html = (string) $read->page(url: $pageUrl, accept: 'text/html, application/xhtml+xml')->getBody();

		$xpath = new DOMXPath(self::documentOf(html: $html, pageUrl: $pageUrl));
		$node  = (new SchemaOrgNodes())->first(xpath: $xpath, types: $types);
		if ($node === null) {
			$read->collected->skip(externalId: $pageUrl, message: 'Skipped: the page has no schema.org JSON-LD of type ' . implode(', ', $types) . '.');
			return;
		}

		$read->collected->add(externalId: $this->canonicalOf(xpath: $xpath, pageUrl: $pageUrl), item: $node);
	}//end readPage()

	/**
	 * A page's HTML as a document, without network access or libxml noise.
	 *
	 * @param string $html    The page's body.
	 * @param string $pageUrl The page, named in the refusal.
	 *
	 * @return DOMDocument The document.
	 *
	 * @throws RuntimeException When the body is empty or not readable HTML.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.5
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function documentOf(string $html, string $pageUrl): DOMDocument {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$loaded   = ($html !== '' && $document->loadHTML($html, (LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) === true);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		if ($loaded === false) {
			throw new RuntimeException('The page ' . $pageUrl . ' is not readable HTML.');
		}

		return $document;
	}//end documentOf()

	/**
	 * The page's canonical address, or the address it was read from.
	 *
	 * @param DOMXPath $xpath   The page.
	 * @param string   $pageUrl The address it was read from.
	 *
	 * @return string The address.
	 */
	private function canonicalOf(DOMXPath $xpath, string $pageUrl): string {
		$canonical = trim((string) $xpath->evaluate('string(//link[@rel="canonical"]/@href)'));
		if (preg_match('#^https?://#i', $canonical) !== 1) {
			return $pageUrl;
		}

		return $canonical;
	}//end canonicalOf()
}//end class
