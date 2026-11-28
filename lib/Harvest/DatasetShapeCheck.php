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
 * @spec openspec/changes/harvest-observability/specs/harvest-observability/spec.md#requirement-dcat-datasets-are-validated-before-they-are-harvested-req-hob-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use Throwable;

/**
 * Picks the validator for a run and sorts its datasets into items and errors.
 *
 * @spec openspec/changes/harvest-observability/tasks.md#task-1.2
 */
final class DatasetShapeCheck {

	/**
	 * Constructor.
	 *
	 * @param ShaclValidator|null $validator The validator; null checks nothing (validation off), until forRead() picks one.
	 */
	public function __construct(
		private readonly ?ShaclValidator $validator = null,
	) {
	}//end __construct()

	/**
	 * The config a DCAT fetcher adds to its schema for the check.
	 *
	 * @return array<string, array<string, mixed>> The JSON schema properties.
	 *
	 * @spec openspec/changes/harvest-observability/tasks.md#task-1.2
	 */
	public function configProperties(): array {
		return [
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
	}//end configProperties()

	/**
	 * The check for a run.
	 *
	 * @param HarvestRead $read The run.
	 *
	 * @return self The check.
	 *
	 * @spec openspec/changes/harvest-observability/tasks.md#task-1.2
	 */
	public function forRead(HarvestRead $read): self {
		$validate = (($read->source->getConfig() ?? [])['validate'] ?? true);
		if ($validate === false || $validate === 'false' || $validate === 0 || $validate === '0') {
			return new self(validator: null);
		}

		$validator = new ShaclValidator();
		$shapeUrl  = $read->config(key: 'shapeUrl');
		if ($shapeUrl === '') {
			return new self(validator: $validator);
		}

		try {
			$turtle    = (string) $read->page(url: $shapeUrl, accept: 'text/turtle')->getBody();
			$validator = $validator->withShapes(turtle: $turtle, name: $shapeUrl);
		} catch (Throwable $e) {
			$read->collected->skip(
				externalId: null,
				message: 'The shape at ' . $shapeUrl . ' could not be read, so only DCAT-AP-NL was checked: ' . $e->getMessage()
			);
		}

		return new self(validator: $validator);
	}//end forRead()

	/**
	 * What a dataset fails of the shapes; nothing when validation is off.
	 *
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index The dataset as an RDF index.
	 * @param string                                                         $focus The dataset's node in the index.
	 *
	 * @return array<int, string> One "<path>: <message>" per violation.
	 *
	 * @spec openspec/changes/harvest-observability/tasks.md#task-1.2
	 */
	public function violationsOf(array $index, string $focus): array {
		if ($this->validator === null) {
			return [];
		}

		return $this->validator->violations(index: $index, focus: $focus);
	}//end violationsOf()

	/**
	 * Add a dataset to the run when it met the shapes, else record each violation.
	 *
	 * @param HarvestRead          $read       The run.
	 * @param string               $externalId The dataset's IRI.
	 * @param array<string, mixed> $item       What the run hands OpenRegister.
	 * @param array<int, string>   $violations What the dataset fails, from violationsOf().
	 *
	 * @return bool True when it was added, false when it was refused.
	 *
	 * @spec openspec/changes/harvest-observability/tasks.md#task-1.2
	 */
	public function admit(HarvestRead $read, string $externalId, array $item, array $violations): bool {
		if ($violations === []) {
			$read->collected->add(externalId: $externalId, item: $item);
			return true;
		}

		foreach ($violations as $violation) {
			$read->collected->skip(externalId: $externalId, message: $violation);
		}

		return false;
	}//end admit()
}//end class
