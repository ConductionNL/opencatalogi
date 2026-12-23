<?php

/**
 * Reads an OAI-PMH repository's records for OpenRegister's harvest.
 *
 * Asks `ListRecords` with the feed's `metadataPrefix` (default `oai_dc`) and
 * optional `set`, passes `from` from the checkpoint, and follows resumption
 * tokens to the end. Each record is keyed by its OAI identifier; its payload
 * holds the header and the metadata elements as lists of their text values.
 * A record whose header says `status="deleted"` is not an item: it is
 * reported in `errors` with the reason "deleted at the source".
 *
 * A run from a checkpoint reads what changed, so it is never complete; a full
 * read of every page is. Each run hands back the date of the repository's
 * first answer as the next checkpoint (day granularity, which every
 * repository accepts).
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
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-the-other-protocols-read-whole-sources-incrementally-req-hpp-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use DOMElement;
use DOMXPath;
use RuntimeException;

/**
 * The `opencatalogi.oai-pmh` source fetcher.
 *
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-the-other-protocols-read-whole-sources-incrementally-req-hpp-003
 */
class OaiPmhFetcher extends PagedBatchFetcher {

	/**
	 * The source type this fetcher serves.
	 */
	public const TYPE = 'opencatalogi.oai-pmh';

	/**
	 * The name forms list the type under.
	 */
	public const DISPLAY_NAME = 'OAI-PMH repository';

	/**
	 * The OAI-PMH 2.0 namespace.
	 */
	public const NS = 'http://www.openarchives.org/OAI/2.0/';

	/**
	 * The reason a deleted record is reported.
	 */
	public const DELETED = 'deleted at the source';

	/**
	 * What `sourceUrl` points at.
	 *
	 * @return string The description.
	 */
	protected function sourceUrlDescription(): string {
		return 'The base address of the OAI-PMH repository, without ?verb=.';
	}//end sourceUrlDescription()

	/**
	 * The metadata format and set a feed asks for.
	 *
	 * @return array<string, array<string, mixed>> The JSON schema properties.
	 */
	protected function extraConfigProperties(): array {
		return [
			'metadataPrefix' => [
				'type' => 'string',
				'title' => 'Metadata format',
				'description' => 'The metadataPrefix to ask for; oai_dc when left empty.',
			],
			'set' => [
				'type' => 'string',
				'title' => 'Set',
				'description' => 'The setSpec to harvest; the whole repository when left empty.',
			],
		];
	}//end extraConfigProperties()

	/**
	 * Read every page of the repository's records, keyed by OAI identifier.
	 *
	 * @param HarvestRead $read The run; its checkpoint is passed as `from`.
	 *
	 * @return bool Whether this was a full read.
	 *
	 * @throws RuntimeException When a page fails, or the repository never stops paging.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.3
	 */
	protected function readSource(HarvestRead $read): bool {
		$url = $read->sourceUrl() . '?' . http_build_query($this->firstQuery(read: $read));
		$day = null;
		for ($page = 0; $page < self::MAX_PAGES; $page++) {
			$xpath = $this->readXml(read: $read, url: $url);
			$day   = ($day ?? $this->responseDay(xpath: $xpath));
			$this->collectRecords(read: $read, xpath: $xpath);

			$token = $this->resumptionToken(xpath: $xpath);
			if ($token === null) {
				return $this->finished(read: $read, day: $day);
			}

			$url = $read->sourceUrl() . '?' . http_build_query(['verb' => 'ListRecords', 'resumptionToken' => $token]);
		}

		throw new RuntimeException('The repository still had resumption tokens after ' . self::MAX_PAGES . ' pages; the run stopped there.');
	}//end readSource()

	/**
	 * Record the response day as the checkpoint of a run that read every page.
	 *
	 * @param HarvestRead $read The harvest read.
	 * @param mixed       $day  The day the first response was made.
	 *
	 * @return bool Whether the read is full.
	 */
	private function finished(HarvestRead $read, mixed $day): bool {
		$read->collected->checkpoint = $day;

		return $read->isFull();
	}//end finished()

	/**
	 * The metadata format the feed asks for.
	 *
	 * @param HarvestRead $read The run.
	 *
	 * @return string The metadataPrefix, oai_dc by default.
	 */
	private function prefixOf(HarvestRead $read): string {
		return $read->config(key: 'metadataPrefix', default: 'oai_dc');
	}//end prefixOf()

	/**
	 * The query of the first ListRecords request: format, checkpoint as `from`, set.
	 *
	 * @param HarvestRead $read The run.
	 *
	 * @return array<string, string> The query.
	 */
	private function firstQuery(HarvestRead $read): array {
		$query = ['verb' => 'ListRecords', 'metadataPrefix' => $this->prefixOf(read: $read)];
		if ($read->isFull() === false) {
			$query['from'] = (string) $read->since;
		}

		$set = $read->config(key: 'set');
		if ($set !== '') {
			$query['set'] = $set;
		}

		return $query;
	}//end firstQuery()

	/**
	 * Read one page and parse it, refusing an OAI error other than "no records".
	 *
	 * @param HarvestRead $read The run.
	 * @param string      $url  The page.
	 *
	 * @return DOMXPath The page, with the `oai` prefix bound.
	 *
	 * @throws RuntimeException When the page fails, is not XML, or carries an OAI error.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.3
	 */
	private function readXml(HarvestRead $read, string $url): DOMXPath {
		$xpath = $read->xml(url: $url, what: 'OAI-PMH document');
		$xpath->registerNamespace('oai', self::NS);

		foreach ($xpath->query('/oai:OAI-PMH/oai:error') as $error) {
			if ($error instanceof DOMElement && $error->getAttribute('code') === 'noRecordsMatch') {
				continue;
			}

			throw new RuntimeException('The repository answered ' . $url . ' with an OAI-PMH error: ' . trim((string) $error->textContent));
		}

		return $xpath;
	}//end readXml()

	/**
	 * The day of the repository's answer, the next run's `from`.
	 *
	 * @param DOMXPath $xpath The page.
	 *
	 * @return string|null The day, as YYYY-MM-DD.
	 */
	private function responseDay(DOMXPath $xpath): ?string {
		$date = trim((string) $xpath->evaluate('string(/oai:OAI-PMH/oai:responseDate)'));
		if (preg_match('/^\d{4}-\d{2}-\d{2}/', $date, $match) !== 1) {
			return null;
		}

		return $match[0];
	}//end responseDay()

	/**
	 * The page's resumption token, or null on the last page.
	 *
	 * @param DOMXPath $xpath The page.
	 *
	 * @return string|null The token.
	 */
	private function resumptionToken(DOMXPath $xpath): ?string {
		$token = trim((string) $xpath->evaluate('string(/oai:OAI-PMH/oai:ListRecords/oai:resumptionToken)'));
		if ($token === '') {
			return null;
		}

		return $token;
	}//end resumptionToken()

	/**
	 * Add the page's records to the items, and its deleted ones to the errors.
	 *
	 * @param HarvestRead $read  The run.
	 * @param DOMXPath    $xpath The page.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.3
	 */
	private function collectRecords(HarvestRead $read, DOMXPath $xpath): void {
		$prefix = $this->prefixOf(read: $read);
		foreach ($xpath->query('/oai:OAI-PMH/oai:ListRecords/oai:record') as $record) {
			if ($record instanceof DOMElement === false) {
				continue;
			}

			$this->collectRecord(read: $read, page: ['xpath' => $xpath, 'record' => $record, 'prefix' => $prefix]);
		}
	}//end collectRecords()

	/**
	 * Add one record to the run, or skip it when it has no identifier or is deleted.
	 *
	 * @param HarvestRead                                                $read The run.
	 * @param array{xpath: DOMXPath, record: DOMElement, prefix: string} $page The page, the record and the metadata prefix.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.3
	 */
	private function collectRecord(HarvestRead $read, array $page): void {
		['xpath' => $xpath, 'record' => $record] = $page;
		$identifier = trim((string) $xpath->evaluate('string(oai:header/oai:identifier)', $record));
		if ($identifier === '') {
			$read->collected->skip(externalId: null, message: 'A record without an identifier was skipped.');
			return;
		}

		if ($xpath->evaluate('string(oai:header/@status)', $record) === 'deleted') {
			$read->collected->skip(externalId: $identifier, message: self::DELETED);
			return;
		}

		$read->collected->add(externalId: $identifier, item: ['identifier' => $identifier] + $this->recordItem(page: $page));
	}//end collectRecord()

	/**
	 * A record's datestamp, sets, metadata prefix and metadata.
	 *
	 * @param array{xpath: DOMXPath, record: DOMElement, prefix: string} $page The page, the record and the metadata prefix.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.3
	 */
	private function recordItem(array $page): array {
		['xpath' => $xpath, 'record' => $record] = $page;

		return [
			'datestamp' => trim((string) $xpath->evaluate('string(oai:header/oai:datestamp)', $record)),
			'setSpec' => $this->texts(nodes: $xpath->query('oai:header/oai:setSpec', $record)),
			'metadataPrefix' => $page['prefix'],
			'metadata' => $this->metadataOf(xpath: $xpath, record: $record),
		];
	}//end recordItem()

	/**
	 * A record's metadata elements, by local name, each as the list of its text values.
	 *
	 * @param DOMXPath $xpath  The page.
	 * @param mixed    $record The record element.
	 *
	 * @return array<string, list<string>> The metadata.
	 */
	private function metadataOf(DOMXPath $xpath, mixed $record): array {
		$root = $xpath->query('oai:metadata/*', $record)->item(0);
		if (($root instanceof DOMElement) === false) {
			return [];
		}

		$metadata = [];
		foreach ($root->childNodes as $child) {
			if ($child instanceof DOMElement) {
				$metadata[$child->localName][] = trim((string) $child->textContent);
			}
		}

		return $metadata;
	}//end metadataOf()

	/**
	 * The trimmed text of each node.
	 *
	 * @param iterable<mixed> $nodes The nodes.
	 *
	 * @return list<string> The texts.
	 */
	private function texts(iterable $nodes): array {
		$texts = [];
		foreach ($nodes as $node) {
			$texts[] = trim((string) $node->textContent);
		}

		return $texts;
	}//end texts()
}//end class
