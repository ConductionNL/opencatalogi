<?php

/**
 * The SHACL check a DCAT feed runs on its datasets, as its config sets it.
 *
 * `config.validate` (default true) switches the check off for a feed.
 * `config.shapeUrl` adds a shapes document in Turtle, read through the
 * guarded client OpenRegister hands the run. A shape that cannot be read is
 * one error on the run, not a crash: the bundled shapes still apply.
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
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/specs/harvest-observability/spec.md#requirement-dcat-datasets-are-validated-before-they-are-harvested-req-hob-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use Throwable;

/**
 * Picks the validator for a run and sorts its datasets into items and errors.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
 */
final class DatasetShapeCheck {

	/**
	 * The values of `validate` that switch the check off.
	 *
	 * @var array<int, mixed>
	 */
	private const OFF = [false, 'false', 0, '0'];

	/**
	 * The config a DCAT fetcher adds to its schema for the check.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private const CONFIG_PROPERTIES = [
		'shapeUrl' => [
			'type' => 'string',
			'format' => 'uri',
			'title' => 'Extra SHACL shape',
			'description' => 'The address of a SHACL shape in Turtle the datasets must also meet.',
		],
		'validate' => [
			'type' => 'boolean',
			'default' => true,
			'title' => 'Validate datasets',
			'description' => 'Refuse a dataset that does not meet DCAT-AP-NL.',
		],
	];

	/**
	 * Constructor.
	 *
	 * @param ShaclValidator|null $validator The validator; null checks nothing (validation off), until forRead() picks one.
	 * @param HarvestRead|null    $read      The run refusals are recorded on.
	 */
	public function __construct(
		private readonly ?ShaclValidator $validator = null,
		private readonly ?HarvestRead $read = null,
	) {
	}//end __construct()

	/**
	 * The config a DCAT fetcher adds to its schema for the check.
	 *
	 * @return array<string, array<string, mixed>> The JSON schema properties.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	public function configProperties(): array {
		return self::CONFIG_PROPERTIES;
	}//end configProperties()

	/**
	 * The check for a run: off when the feed says `validate: false`, else the
	 * bundled shapes and the feed's `shapeUrl`.
	 *
	 * @param HarvestRead $read The run.
	 *
	 * @return self The check, bound to the run.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	public function forRead(HarvestRead $read): self {
		$validate = (($read->source->getConfig() ?? [])['validate'] ?? true);
		if (in_array($validate, self::OFF, true) === true) {
			return new self(validator: null, read: $read);
		}

		return new self(validator: $this->withFeedShape(validator: new ShaclValidator(), read: $read), read: $read);
	}//end forRead()

	/**
	 * The validator with the feed's `shapeUrl` added; a shape that cannot be
	 * read is one error on the run, and the validator is returned as it was.
	 *
	 * @param ShaclValidator $validator The validator over the bundled shapes.
	 * @param HarvestRead    $read      The run.
	 *
	 * @return ShaclValidator The validator.
	 */
	private function withFeedShape(ShaclValidator $validator, HarvestRead $read): ShaclValidator {
		$shapeUrl = $read->config(key: 'shapeUrl');
		if ($shapeUrl === '') {
			return $validator;
		}

		try {
			$turtle = (string) $read->page(url: $shapeUrl, accept: 'text/turtle')->getBody();
			return $validator->withShapes(turtle: $turtle, name: $shapeUrl);
		} catch (Throwable $e) {
			$this->shapeSkipped(read: $read, shapeUrl: $shapeUrl, e: $e);
			return $validator;
		}
	}//end withFeedShape()

	/**
	 * Record that the feed's own shape could not be read.
	 *
	 * @param HarvestRead $read     The harvest read.
	 * @param string      $shapeUrl The shape's url.
	 * @param Throwable   $e        Why it could not be read.
	 *
	 * @return void
	 */
	private function shapeSkipped(HarvestRead $read, string $shapeUrl, Throwable $e): void {
		$read->collected->skip(
			externalId: null,
			message: 'The shape at ' . $shapeUrl . ' could not be read, so only DCAT-AP-NL was checked: ' . $e->getMessage()
		);
	}//end shapeSkipped()

	/**
	 * What a dataset fails of the shapes; nothing when validation is off.
	 *
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index The dataset as an RDF index.
	 * @param string                                                         $focus The dataset's node in the index.
	 *
	 * @return array<int, string> One "<path>: <message>" per violation.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	public function violationsOf(array $index, string $focus): array {
		if ($this->validator === null) {
			return [];
		}

		return $this->validator->violations(index: $index, focus: $focus);
	}//end violationsOf()

	/**
	 * Record each violation of a dataset as an error on the run by its IRI.
	 *
	 * @param string             $externalId The dataset's IRI.
	 * @param array<int, string> $violations What it fails, from violationsOf().
	 *
	 * @return bool True when it is refused (it has violations), false when it may be harvested.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	public function refuses(string $externalId, array $violations): bool {
		foreach ($violations as $violation) {
			$this->read?->collected->skip(externalId: $externalId, message: $violation);
		}

		return $violations !== [];
	}//end refuses()
}//end class
