<?php

/**
 * Doubles of integriq's connection store and call service, shaped like the real ones.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Harvest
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
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-1.3
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

/**
 * integriq's ConnectionStore: findSourceBySlug(slug:) answers the source object, or null.
 */
final class IntegriqStoreDouble {

	/**
	 * The slugs asked, in order.
	 *
	 * @var array<int, string>
	 */
	public array $asked = [];

	/**
	 * Constructor.
	 *
	 * @param bool $known Whether every slug names a source.
	 */
	public function __construct(private readonly bool $known=true) {
	}//end __construct()

	/**
	 * The source a slug names.
	 *
	 * @param string $slug The slug.
	 *
	 * @return object|null The source, standing in for integriq's ObjectEntity.
	 */
	public function findSourceBySlug(string $slug): ?object {
		$this->asked[] = $slug;
		if ($this->known === false) {
			return null;
		}

		$source       = new \stdClass();
		$source->name = 'source:'.$slug;
		return $source;

	}//end findSourceBySlug()
}//end class

/**
 * integriq's CallService: call(source:, endpoint:, method:) answers the call log, whose object holds the response.
 */
final class IntegriqCallDouble {

	/**
	 * The calls asked.
	 *
	 * @var array<int, array<string, string>>
	 */
	public array $calls = [];

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $record The call log record the call answers with.
	 */
	public function __construct(private readonly array $record) {
	}//end __construct()

	/**
	 * The call, recorded, answered with a call log.
	 *
	 * @param object $source   The source object.
	 * @param string $endpoint The endpoint.
	 * @param string $method   The method.
	 *
	 * @return object The call log.
	 */
	public function call(object $source, string $endpoint='', string $method='GET'): object {
		$this->calls[] = ['source' => (string) $source->name, 'endpoint' => $endpoint, 'method' => $method];
		return new class($this->record) {
			/**
			 * Constructor.
			 *
			 * @param array<string, mixed> $record The record.
			 */
			public function __construct(private readonly array $record) {
			}//end __construct()

			/**
			 * The call log record, as integriq's ObjectEntity answers it.
			 *
			 * @return array<string, mixed>
			 */
			public function getObject(): array {
				return $this->record;
			}//end getObject()
		};

	}//end call()
}//end class
