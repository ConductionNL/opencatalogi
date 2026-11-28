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
 * @spec openspec/changes/harvest-feed-intake/specs/harvest-feed-intake/spec.md#requirement-opencatalogi-registers-a-dcat-json-ld-fetcher-req-hfi-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * The `opencatalogi.dcat-jsonld` source fetcher.
 *
 * @spec openspec/changes/harvest-feed-intake/specs/harvest-feed-intake/spec.md#requirement-opencatalogi-registers-a-dcat-json-ld-fetcher-req-hfi-001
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
	public const NO_INTEGRIQ = 'integriq is not installed, so a source slug cannot be read';

	/**
	 * The integriq services that can read a registered source, in order.
	 *
	 * @var array<int, string>
	 */
	private const SOURCE_CALL_SERVICES = [
		'OCA\Integriq\Service\CallService',
		'OCA\OpenConnector\Service\CallService',
	];

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves integriq's source call when it is installed.
	 * @param LoggerInterface    $logger    Logger.
	 * @param DcatDatasetReader  $reader    Finds the datasets in a parsed document.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		LoggerInterface $logger,
		private readonly DcatDatasetReader $reader = new DcatDatasetReader(),
	) {
		parent::__construct(logger: $logger);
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
	 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-1.1
	 */
	public function getConfigSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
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
	 * checkpoint is not used.
	 *
	 * @param HarvestRead $read The run.
	 *
	 * @return bool Whether the reader found the whole catalogue.
	 *
	 * @throws RuntimeException When the document cannot be read or parsed.
	 *
	 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-1.1
	 */
	protected function readSource(HarvestRead $read): bool {
		$batch = $this->reader->batchOf(document: $this->readDocument(read: $read));
		foreach ($batch->items as $externalId => $dataset) {
			$read->collected->add(externalId: (string) $externalId, item: $dataset);
		}

		foreach ($batch->errors as $error) {
			$read->collected->skip(externalId: $error['externalId'], message: $error['message']);
		}

		return $batch->complete;
	}//end readSource()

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
			return $this->readSlug(slug: $slug);
		}

		throw new RuntimeException('The feed names neither a source URL nor a source slug.');
	}//end rawDocument()

	/**
	 * Read the document through integriq's registered source.
	 *
	 * @param string $slug The integriq source.
	 *
	 * @return string|array<mixed> The body, or the answer integriq already decoded.
	 *
	 * @throws RuntimeException When integriq is not installed or cannot read the source.
	 */
	private function readSlug(string $slug): string|array {
		$answer = $this->sourceCall()->call(source: $slug, endpoint: '', method: 'GET');

		if (is_object($answer) === true && method_exists($answer, 'getResponse') === true) {
			$answer = $answer->getResponse();
		}

		if (is_array($answer) === true && isset($answer['body']) === true && is_string($answer['body']) === true) {
			return $answer['body'];
		}

		if (is_string($answer) === true || is_array($answer) === true) {
			return $answer;
		}

		throw new RuntimeException('integriq answered something the DCAT catalogue fetcher cannot read for source ' . $slug . '.');
	}//end readSlug()

	/**
	 * Integriq's source call, or the reason there is none.
	 *
	 * @return object The call service.
	 *
	 * @throws RuntimeException When integriq is not installed.
	 */
	private function sourceCall(): object {
		foreach (self::SOURCE_CALL_SERVICES as $service) {
			try {
				return $this->container->get($service);
			} catch (Throwable) {
				continue;
			}
		}

		throw new RuntimeException(self::NO_INTEGRIQ);
	}//end sourceCall()
}//end class
