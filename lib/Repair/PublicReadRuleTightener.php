<?php

/**
 * Makes the public read rule of the publication schemas require the published state (REQ-PLC-007).
 *
 * @category Repair
 * @package  OCA\OpenCatalogi\Repair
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
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-existing-publications-get-a-stored-state-on-upgrade-req-plc-007
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Repair;

use OCP\Migration\IOutput;
use Psr\Container\ContainerInterface;

/**
 * Adds `status: published` to every public date rule of a publication schema that lacks a status condition.
 *
 * Idempotent: a rule that already names a status, or names no publication date, is left as it is. The messages
 * carry the name of the repair step that calls it, so an administrator reads them as that step's output.
 *
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-existing-publications-get-a-stored-state-on-upgrade-req-plc-007
 */
class PublicReadRuleTightener {

	/**
	 * The slug of the publication schema in every register.
	 */
	private const PUBLICATION_SLUG = 'publication';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Reaches OpenRegister's schema mapper.
	 *
	 * @spec exclude pure framework plumbing: constructor dependency injection.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * Tighten the read rule of every publication schema and report the result.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-existing-publications-get-a-stored-state-on-upgrade-req-plc-007
	 */
	public function requirePublished(IOutput $output): void {
		try {
			$mapper  = $this->container->get('OCA\\OpenRegister\\Db\\SchemaMapper');
			$schemas = $mapper->findAll();
		} catch (\Throwable $e) {
			$output->warning('BackfillPublicationLifecycleState: schema mapper unavailable, read rule not checked: ' . $e->getMessage());
			return;
		}

		foreach ($schemas as $schema) {
			if (strtolower((string)$schema->getSlug()) !== self::PUBLICATION_SLUG) {
				continue;
			}

			$this->tightenReadRule(repair: ['mapper' => $mapper, 'output' => $output], schema: $schema);
		}

	}//end requirePublished()

	/**
	 * Make one publication schema's public read rule require the published state.
	 *
	 * @param array{mapper: object, output: IOutput} $repair OpenRegister's schema mapper and the repair output.
	 * @param object                                $schema The schema.
	 *
	 * @return void
	 */
	private function tightenReadRule(array $repair, object $schema): void {
		$authorization = $schema->getAuthorization();
		if (is_array($authorization) === false || is_array($authorization['read'] ?? null) === false) {
			return;
		}

		$read = self::withPublishedRequired(read: $authorization['read']);
		if ($read === $authorization['read']) {
			return;
		}

		$authorization['read'] = $read;
		$schema->setAuthorization($authorization);
		$this->saveReadRule(repair: $repair, schema: $schema);
	}//end tightenReadRule()

	/**
	 * Save a schema whose read rule was tightened and report the result.
	 *
	 * @param array{mapper: object, output: IOutput} $repair The schema mapper and the repair output
	 * @param object                                $schema The schema with its new authorization
	 *
	 * @return void
	 */
	private function saveReadRule(array $repair, object $schema): void {
		try {
			$repair['mapper']->update($schema);
			$repair['output']->info('BackfillPublicationLifecycleState: the public read rule of schema ' . $schema->getId() . ' now requires published.');
		} catch (\Throwable $e) {
			$repair['output']->warning('BackfillPublicationLifecycleState: read rule of schema ' . $schema->getId() . ' not saved: ' . $e->getMessage());
		}
	}//end saveReadRule()

	/**
	 * The read rules with `status: published` added to each public rule that matches on the publication date.
	 *
	 * @param array<int|string, mixed> $read The read rules.
	 *
	 * @return array<int|string, mixed> The rules.
	 */
	private static function withPublishedRequired(array $read): array {
		foreach ($read as $index => $rule) {
			if (is_array($rule) === false || ($rule['group'] ?? null) !== 'public' || is_array($rule['match'] ?? null) === false) {
				continue;
			}

			if (array_key_exists('publicationDate', $rule['match']) === false || array_key_exists('status', $rule['match']) === true) {
				continue;
			}

			$read[$index]['match'] = ['status' => 'published'] + $rule['match'];
		}

		return $read;
	}//end withPublishedRequired()
}//end class
