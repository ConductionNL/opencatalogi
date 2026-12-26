<?php

/**
 * Reads a source registered in integriq, by its slug.
 *
 * The address, credentials and outbound containment of a source are
 * integriq's; this side only names it. The slug is resolved to integriq's source
 * object through its ConnectionStore, called through its CallService with a
 * GET on the source's base, and the answer is read from the call log
 * integriq returns: its status code and its response body.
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

use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * Slug to integriq source, called, to the body it answered.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-1.3
 */
final class IntegriqSourceReader {

	/**
	 * The reason a source slug cannot be read without integriq.
	 */
	public const NO_INTEGRIQ = 'integriq is not installed, so a source slug cannot be read';

	/**
	 * The services that find a registered source by slug, in order.
	 *
	 * @var array<int, string>
	 */
	public const SOURCE_STORES = [
		'OCA\Integriq\Service\ConnectionStore',
		'OCA\OpenConnector\Service\ConnectionStore',
	];

	/**
	 * The services that call a registered source, in order.
	 *
	 * @var array<int, string>
	 */
	public const CALL_SERVICES = [
		'OCA\Integriq\Service\CallService',
		'OCA\OpenConnector\Service\CallService',
	];

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves integriq's services when it is installed.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * The body the source answers a GET on its base with.
	 *
	 * @param string $slug The integriq source.
	 *
	 * @return string|array<mixed> The body, or the answer integriq already decoded.
	 *
	 * @throws RuntimeException When integriq is not installed, has no such source, or the source answers an error.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-1.3
	 */
	public function read(string $slug): string|array {
		$source = $this->service(candidates: self::SOURCE_STORES)->findSourceBySlug(slug: $slug);
		if ($source === null) {
			throw new RuntimeException('integriq has no source "' . $slug . '".');
		}

		$log = $this->service(candidates: self::CALL_SERVICES)->call(source: $source, endpoint: '', method: 'GET');

		return $this->bodyOf(log: $log, slug: $slug);
	}//end read()

	/**
	 * The response body of integriq's call log, refusing an error status.
	 *
	 * @param mixed  $log  The call log integriq returned.
	 * @param string $slug The source, for the refusal.
	 *
	 * @return string|array<mixed> The body.
	 *
	 * @throws RuntimeException When the source answered an error, or the log holds no body.
	 */
	private function bodyOf(mixed $log, string $slug): string|array {
		$record = self::recordOf(log: $log);
		$status = (int) ($record['statusCode'] ?? ($record['response']['statusCode'] ?? 0));
		if ($status >= 400) {
			throw new RuntimeException('integriq\'s source "' . $slug . '" answered with status ' . $status . '.');
		}

		$body = ($record['response']['body'] ?? null);
		if (is_string($body) === true || is_array($body) === true) {
			return $body;
		}

		throw new RuntimeException('integriq answered something the DCAT catalogue fetcher cannot read for source ' . $slug . '.');
	}//end bodyOf()

	/**
	 * The stored record of a call log, or an empty array when it carries none.
	 *
	 * @param mixed $log The call log.
	 *
	 * @return array<string, mixed> The record.
	 */
	private static function recordOf(mixed $log): array {
		if (is_object($log) === true && method_exists($log, 'getObject') === true) {
			return (array) $log->getObject();
		}

		return [];
	}//end recordOf()

	/**
	 * The first of the candidate services the container has.
	 *
	 * @param array<int, string> $candidates The service ids, in order.
	 *
	 * @return object The service.
	 *
	 * @throws RuntimeException When integriq is not installed.
	 */
	private function service(array $candidates): object {
		foreach ($candidates as $candidate) {
			try {
				return $this->container->get($candidate);
			} catch (Throwable) {
				continue;
			}
		}

		throw new RuntimeException(self::NO_INTEGRIQ);
	}//end service()
}//end class
