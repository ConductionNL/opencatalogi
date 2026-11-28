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

use DOMDocument;
use DOMElement;
use DOMXPath;
use OCA\OpenRegister\Db\Source;
use OCA\OpenRegister\Service\Sync\HarvestBatch;
use OCA\OpenRegister\Service\Sync\HarvestHttpClient;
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
	 * The source type.
	 *
	 * @return string The type.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.3
	 */
	public function getType(): string {
		return self::TYPE;
	}//end getType()

	/**
	 * The name forms show for the type.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.3
	 */
	public function getDisplayName(): string {
		return self::DISPLAY_NAME;
	}//end getDisplayName()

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
	 * @param Source            $source The feed.
	 * @param string|null       $since  The checkpoint, passed as `from`.
	 * @param HarvestHttpClient $http   The guarded client.
	 *
	 * @return HarvestBatch The records; complete only on a full read of every page.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.3
	 */
	public function gatherItems(Source $source, ?string $since, HarvestHttpClient $http): HarvestBatch {
		$since      = $this->checkpointOf(since: $since);
		$items      = [];
		$errors     = [];
		$checkpoint = null;
		try {
			$base   = $this->sourceUrl(source: $source);
			$prefix = $this->configString(source: $source, key: 'metadataPrefix', default: 'oai_dc');
			$url    = $base . '?' . http_build_query($this->firstQuery(source: $source, prefix: $prefix, since: $since));
			for ($page = 0; $page < self::MAX_PAGES; $page++) {
				$xpath       = $this->readXml(http: $http, url: $url);
				$checkpoint  = ($checkpoint ?? $this->responseDay(xpath: $xpath));
				$this->collectRecords(xpath: $xpath, prefix: $prefix, items: $items, errors: $errors);

				$token = $this->resumptionToken(xpath: $xpath);
				if ($token === null) {
					return new HarvestBatch(items: $items, complete: ($since === null), checkpoint: $checkpoint, errors: $errors);
				}

				$url = $base . '?' . http_build_query(['verb' => 'ListRecords', 'resumptionToken' => $token]);
			}

			throw new RuntimeException('The repository still had resumption tokens after ' . self::MAX_PAGES . ' pages; the run stopped there.');
		} catch (RuntimeException $e) {
			return $this->stoppedBatch(items: $items, errors: $errors, e: $e);
		}
	}//end gatherItems()

	/**
	 * The checkpoint as `from`, or null for a full read.
	 *
	 * @param string|null $since The stored checkpoint.
	 *
	 * @return string|null The checkpoint.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.3
	 */
	private function checkpointOf(?string $since): ?string {
		if ($since === null || trim($since) === '') {
			return null;
		}

		return trim($since);
	}//end checkpointOf()

	/**
	 * The query of the first ListRecords request.
	 *
	 * @param Source      $source The feed.
	 * @param string      $prefix The metadata format.
	 * @param string|null $since  The checkpoint.
	 *
	 * @return array<string, string> The query.
	 */
	private function firstQuery(Source $source, string $prefix, ?string $since): array {
		$query = ['verb' => 'ListRecords', 'metadataPrefix' => $prefix];
		if ($since !== null) {
			$query['from'] = $since;
		}

		$set = $this->configString(source: $source, key: 'set');
		if ($set !== '') {
			$query['set'] = $set;
		}

		return $query;
	}//end firstQuery()

	/**
	 * Read one page and parse it, refusing an OAI error other than "no records".
	 *
	 * @param HarvestHttpClient $http The guarded client.
	 * @param string            $url  The page.
	 *
	 * @return DOMXPath The page, with the `oai` prefix bound.
	 *
	 * @throws RuntimeException When the page fails, is not XML, or carries an OAI error.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.3
	 */
	private function readXml(HarvestHttpClient $http, string $url): DOMXPath {
		$body = (string) $this->readPage(http: $http, url: $url, accept: 'text/xml, application/xml')->getBody();

		$document = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$loaded   = ($body !== '' && $document->loadXML($body, LIBXML_NONET) === true);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		if ($loaded === false || $document->doctype !== null) {
			throw new RuntimeException('The repository did not answer ' . $url . ' with a readable OAI-PMH document.');
		}

		$xpath = new DOMXPath($document);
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
	 * @param DOMXPath                                             $xpath  The page.
	 * @param string                                               $prefix The metadata format.
	 * @param array<string, array<string, mixed>>                  $items  The items so far.
	 * @param list<array{externalId: string|null, message: string}> $errors The errors so far.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.3
	 */
	private function collectRecords(DOMXPath $xpath, string $prefix, array &$items, array &$errors): void {
		foreach ($xpath->query('/oai:OAI-PMH/oai:ListRecords/oai:record') as $record) {
			$identifier = trim((string) $xpath->evaluate('string(oai:header/oai:identifier)', $record));
			if ($identifier === '') {
				$errors[] = ['externalId' => null, 'message' => 'A record without an identifier was skipped.'];
				continue;
			}

			if ($xpath->evaluate('string(oai:header/@status)', $record) === 'deleted') {
				$errors[] = ['externalId' => $identifier, 'message' => self::DELETED];
				continue;
			}

			$items[$identifier] = [
				'identifier' => $identifier,
				'datestamp' => trim((string) $xpath->evaluate('string(oai:header/oai:datestamp)', $record)),
				'setSpec' => $this->texts(nodes: $xpath->query('oai:header/oai:setSpec', $record)),
				'metadataPrefix' => $prefix,
				'metadata' => $this->metadataOf(xpath: $xpath, record: $record),
			];
		}
	}//end collectRecords()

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
