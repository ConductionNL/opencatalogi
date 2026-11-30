<?php

/**
 * One run of a harvest feed: what it reads, from when, through which client, into what.
 *
 * Holds the feed, the checkpoint OpenRegister stored, the guarded client it
 * handed over and the items collected so far, and reads pages through that
 * client, so a fetcher's steps pass one value instead of four.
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
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-opencatalogi-registers-one-fetcher-per-protocol-req-hpp-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use DOMDocument;
use DOMXPath;
use OCA\OpenRegister\Db\Source;
use OCA\OpenRegister\Service\Sync\HarvestHttpClient;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * The feed, checkpoint, guarded client and collected items of one run.
 *
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
 */
final class HarvestRead {

	/**
	 * How the harvester names itself to the sites it reads.
	 */
	public const USER_AGENT = 'OpenCatalogi-Harvest/1.0 (+https://www.opencatalogi.nl)';

	/**
	 * The checkpoint, or null for a full read.
	 *
	 * @var string|null
	 */
	public readonly ?string $since;

	/**
	 * The items and item errors so far.
	 *
	 * @var HarvestItems
	 */
	public readonly HarvestItems $collected;

	/**
	 * Constructor.
	 *
	 * @param Source            $source The feed.
	 * @param string|null       $since  The checkpoint OpenRegister stored; empty reads as none.
	 * @param HarvestHttpClient $http   The guarded client OpenRegister handed over.
	 */
	public function __construct(
		public readonly Source $source,
		?string $since,
		private readonly HarvestHttpClient $http,
	) {
		$checkpoint = null;
		if ($since !== null && trim($since) !== '') {
			$checkpoint = trim($since);
		}

		$this->since = $checkpoint;

		$this->collected = new HarvestItems();
	}//end __construct()

	/**
	 * Whether this run reads the whole source rather than what changed since a checkpoint.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function isFull(): bool {
		return $this->since === null;
	}//end isFull()

	/**
	 * The feed's `sourceUrl`, without a trailing slash.
	 *
	 * @return string The address.
	 *
	 * @throws RuntimeException When the feed names none.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function sourceUrl(): string {
		$url = $this->config(key: 'sourceUrl');
		if ($url === '') {
			throw new RuntimeException('The feed names no source URL.');
		}

		return rtrim($url, '/');
	}//end sourceUrl()

	/**
	 * One config value of the feed, or the default when it is not a non-empty string.
	 *
	 * @param string $key     The config key.
	 * @param string $default The default.
	 *
	 * @return string The value.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function config(string $key, string $default = ''): string {
		$value = (($this->source->getConfig() ?? [])[$key] ?? null);
		if (is_string($value) === false || trim($value) === '') {
			return $default;
		}

		return trim($value);
	}//end config()

	/**
	 * Read one page through the guarded client, naming the harvester: some
	 * sites (wordpress.org among them) refuse the bare `GuzzleHttp/7` agent
	 * the client sends otherwise, with a 403.
	 *
	 * @param string $url    The page.
	 * @param string $accept The media types asked for.
	 *
	 * @return ResponseInterface The answer.
	 *
	 * @throws RuntimeException When the source answers with an error status.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-3.1
	 */
	public function page(string $url, string $accept): ResponseInterface {
		$response = $this->http->get(url: $url, headers: ['Accept' => $accept, 'User-Agent' => self::USER_AGENT]);
		$status   = $response->getStatusCode();
		if ($status >= 400) {
			throw new RuntimeException('The source answered ' . $url . ' with status ' . $status . '.');
		}

		return $response;
	}//end page()

	/**
	 * Read one page and decode its JSON.
	 *
	 * @param string $url The page.
	 *
	 * @return array{0: array<mixed>, 1: ResponseInterface} The decoded body and the answer.
	 *
	 * @throws RuntimeException When the page fails or is not JSON.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function json(string $url): array {
		$response = $this->page(url: $url, accept: 'application/json');
		$decoded  = json_decode((string) $response->getBody(), true);
		if (is_array($decoded) === false) {
			throw new RuntimeException('The source did not answer ' . $url . ' with readable JSON.');
		}

		return [$decoded, $response];
	}//end json()

	/**
	 * Read one page and parse it as XML, never loading a network resource or a document type.
	 *
	 * @param string $url  The page.
	 * @param string $what What the page should be, for the refusal.
	 *
	 * @return DOMXPath The parsed page.
	 *
	 * @throws RuntimeException When the page fails, is not XML, or declares a document type.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function xml(string $url, string $what): DOMXPath {
		$body = (string) $this->page(url: $url, accept: 'application/xml, text/xml')->getBody();

		$document = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$loaded   = ($body !== '' && $document->loadXML($body, LIBXML_NONET) === true);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		if ($loaded === false || $document->doctype !== null) {
			throw new RuntimeException('The source did not answer ' . $url . ' with a readable ' . $what . '.');
		}

		return new DOMXPath($document);
	}//end xml()
}//end class
