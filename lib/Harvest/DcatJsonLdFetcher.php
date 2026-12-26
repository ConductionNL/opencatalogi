<?php

/**
 * Reads a DCAT catalogue published as JSON-LD for OpenRegister's harvest.
 *
 * OpenRegister owns the harvest: the source, its flow, change detection and
 * tombstones. This fetcher only reads the document a feed points at and hands
 * back every dataset in it, keyed by its `@id`. It reads the whole document in
 * one request, so OpenRegister never asks it for a single dataset.
 *
 * A document that cannot be fetched or parsed gives `complete: false` and no
 * items, so OpenRegister flags no harvested publication as gone.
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
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/specs/harvest-feed-intake/spec.md#requirement-opencatalogi-registers-a-dcat-json-ld-fetcher-req-hfi-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use OCA\OpenRegister\Service\Sync\HarvestBatch;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The `opencatalogi.dcat-jsonld` source fetcher.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/specs/harvest-feed-intake/spec.md#requirement-opencatalogi-registers-a-dcat-json-ld-fetcher-req-hfi-001
 */
class DcatJsonLdFetcher extends PagedBatchFetcher {

	/**
	 * The source type this fetcher serves.
	 */
	public const TYPE = 'opencatalogi.dcat-jsonld';

	/**
	 * The name forms list the type under.
	 */
	public const DISPLAY_NAME = 'DCAT catalogue (JSON-LD)';

	/**
	 * The reason a source slug cannot be read without integriq.
	 */
	public const NO_INTEGRIQ = IntegriqSourceReader::NO_INTEGRIQ;

	/**
	 * The config properties this fetcher declares itself, before the shape-check ones.
	 */
	private const OWN_CONFIG_PROPERTIES = [
		'sourceUrl' => [
			'type' => 'string',
			'format' => 'uri',
			'title' => 'Source URL',
			'description' => 'The address of the DCAT catalogue in JSON-LD.',
		],
		'sourceSlug' => [
			'type' => 'string',
			'minLength' => 1,
			'title' => 'Source',
			'description' => 'An integriq source that answers with the DCAT catalogue.',
		],
		'targetCatalog' => [
			'type' => 'string',
			'format' => 'uuid',
			'title' => 'Catalogue',
			'description' => 'The catalogue the harvested datasets land in.',
		],
		'publishWithinDays' => self::PUBLISH_WITHIN_DAYS,
	];

	/**
	 * Reads a feed's integriq source by slug.
	 *
	 * @var IntegriqSourceReader
	 */
	private readonly IntegriqSourceReader $integriq;

	/**
	 * Writes a dataset in the compact form the mapping reads.
	 *
	 * @var RdfDatasetNodes
	 */
	private readonly RdfDatasetNodes $compact;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves integriq's source call when it is installed.
	 * @param LoggerInterface    $logger    Logger.
	 * @param DcatDatasetReader  $reader    Finds the datasets in a parsed document.
	 */
	public function __construct(
		ContainerInterface $container,
		LoggerInterface $logger,
		private readonly DcatDatasetReader $reader = new DcatDatasetReader(),
	) {
		parent::__construct(logger: $logger);
		$this->integriq = new IntegriqSourceReader(container: $container);
		$this->compact  = new RdfDatasetNodes();
	}//end __construct()

	/**
	 * What `sourceUrl` points at.
	 *
	 * @return string The description.
	 */
	protected function sourceUrlDescription(): string {
		return 'The address of the DCAT catalogue in JSON-LD.';
	}//end sourceUrlDescription()

	/**
	 * The config a feed carries: exactly one of `sourceUrl` and `sourceSlug`,
	 * and the catalogue its datasets land in.
	 *
	 * @return array<string, mixed> The JSON schema.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-1.1
	 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/tasks.md#task-1.2
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	public function getConfigSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				...self::OWN_CONFIG_PROPERTIES,
				...(new DatasetShapeCheck())->configProperties(),
			],
			'required' => ['targetCatalog'],
			'oneOf' => [
				['required' => ['sourceUrl']],
				['required' => ['sourceSlug']],
			],
		];
	}//end getConfigSchema()

	/**
	 * Read the feed's document and collect its datasets keyed by `@id`.
	 *
	 * The document is read in one request and always whole, so the run's
	 * checkpoint is not used. Each dataset is checked against the SHACL
	 * shapes first; a refused one is an error on the run, and the run is
	 * then incomplete, so OpenRegister tombstones nothing it did not see.
	 * A dataset is handed over with its compact form (`dct:title` as text)
	 * under its own keys, so a document in expanded JSON-LD (full IRIs,
	 * `@value` objects, as CKAN's DCAT plugin writes it) maps like a compact one.
	 *
	 * @param HarvestRead $read The run.
	 *
	 * @return bool Whether the reader found the whole catalogue.
	 *
	 * @throws RuntimeException When the document cannot be read or parsed.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-1.1
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-5.3
	 */
	protected function readSource(HarvestRead $read): bool {
		$document = $this->readDocument(read: $read);
		$batch    = $this->reader->batchOf(document: $document);
		$refused  = $this->collectDatasets(read: $read, parsed: ['document' => $document, 'batch' => $batch]);
		$this->skipErrors(read: $read, errors: $batch->errors);

		return ($batch->complete === true && $refused === false);
	}//end readSource()

	/**
	 * Collect every dataset of the batch that passes the shape check.
	 *
	 * @param HarvestRead $read The run.
	 * @param array{document: array<mixed>, batch: HarvestBatch} $parsed The parsed document and the batch read from it.
	 *
	 * @return bool True when at least one dataset was refused by the shape check.
	 */
	private function collectDatasets(HarvestRead $read, array $parsed): bool {
		['document' => $document, 'batch' => $batch] = $parsed;
		$check    = (new DatasetShapeCheck())->forRead(read: $read);
		$refused  = false;
		foreach ($batch->items as $externalId => $dataset) {
			[$index, $focus] = (new JsonLdNodeIndex())->indexOf(node: $dataset, context: ($document['@context'] ?? null));
			if ($check->refuses(externalId: (string) $externalId, violations: $check->violationsOf(index: $index, focus: $focus)) === true) {
				$refused = true;
				continue;
			}

			$item = array_merge($this->compact->compactNode(index: $index, subject: $focus), $dataset);
			$read->collected->add(externalId: (string) $externalId, item: $item);
		}

		return $refused;
	}//end collectDatasets()

	/**
	 * Record every dataset the batch could not read as skipped.
	 *
	 * @param HarvestRead                                            $read   The run.
	 * @param array<int, array{externalId: string, message: string}> $errors The batch's errors.
	 *
	 * @return void
	 */
	private function skipErrors(HarvestRead $read, array $errors): void {
		foreach ($errors as $error) {
			$read->collected->skip(externalId: $error['externalId'], message: $error['message']);
		}
	}//end skipErrors()

	/**
	 * Read and parse the document the feed names.
	 *
	 * @param HarvestRead $read The run.
	 *
	 * @return array<mixed> The parsed document.
	 *
	 * @throws RuntimeException When there is nothing to read, or it is not JSON.
	 */
	private function readDocument(HarvestRead $read): array {
		$body = $this->rawDocument(read: $read);
		if (is_array($body) === true) {
			return $body;
		}

		$decoded = json_decode($body, true);
		if (is_array($decoded) === false) {
			throw new RuntimeException('The source did not answer with a readable JSON-LD document.');
		}

		return $decoded;
	}//end readDocument()

	/**
	 * The document the feed names, as read: from its URL, else through
	 * integriq from its slug.
	 *
	 * @param HarvestRead $read The run.
	 *
	 * @return string|array<mixed> The body, or the answer integriq already decoded.
	 *
	 * @throws RuntimeException When the feed names neither.
	 */
	private function rawDocument(HarvestRead $read): string|array {
		if ($read->config(key: 'sourceUrl') !== '') {
			return (string) $read->page(url: $read->config(key: 'sourceUrl'), accept: 'application/ld+json, application/json')->getBody();
		}

		$slug = $read->config(key: 'sourceSlug');
		if ($slug !== '') {
			return $this->integriq->read(slug: $slug);
		}

		throw new RuntimeException('The feed names neither a source URL nor a source slug.');
	}//end rawDocument()
}//end class
