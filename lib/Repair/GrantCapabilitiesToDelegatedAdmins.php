<?php

/**
 * OpenCatalogi repair step: grant the capability rights to the groups delegated the admin section.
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
 * @spec openspec/changes/archive/2026-11-25-woo-access-boundary-hardening/specs/woo-compliance/spec.md#requirement-capabilities-are-rights-granted-per-group-req-wab-004
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Repair;

use OCA\OpenCatalogi\Service\CapabilityRights;
use OCA\OpenCatalogi\Settings\OpenCatalogiAdmin;
use OCP\App\IAppManager;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;

/**
 * Nobody loses a capability on upgrade (REQ-WAB-004, task 4.4).
 *
 * Before this change a group with Nextcloud's delegated access to the
 * OpenCatalogi admin section could open inspections, depublish and the rest.
 * This step lists those groups under every capability verb in the `catalog`
 * schema's authorization block. Grants already there are kept; a block that
 * already holds every group is not written.
 */
class GrantCapabilitiesToDelegatedAdmins implements IRepairStep {

	/**
	 * Constructor.
	 *
	 * @param IAppManager        $appManager Tells whether OpenRegister is enabled.
	 * @param IDBConnection      $db         Reads Nextcloud's admin delegations.
	 * @param ContainerInterface $container  For OpenRegister's schema mapper.
	 */
	public function __construct(
		private readonly IAppManager $appManager,
		private readonly IDBConnection $db,
		private readonly ContainerInterface $container,
	) {

	}//end __construct()

	/**
	 * The step's name.
	 *
	 * @return string The name.
	 */
	public function getName(): string {
		return 'Grant the capability rights to the groups delegated the OpenCatalogi admin section';
	}//end getName()

	/**
	 * Add the delegated groups to every capability verb of the catalog schema.
	 *
	 * @param IOutput $output The output.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-access-boundary-hardening/specs/woo-compliance/spec.md#requirement-capabilities-are-rights-granted-per-group-req-wab-004
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function run(IOutput $output): void {
		if ($this->appManager->isEnabledForAnyone('openregister') === false) {
			$output->warning('OpenRegister is not enabled; the capability rights were not granted');
			return;
		}

		try {
			$this->grantAndReport(output: $output, mapper: $this->container->get('OCA\OpenRegister\Db\SchemaMapper'));
		} catch (\Throwable $e) {
			$output->warning('The capability rights could not be granted: '.$e->getMessage());
		}

	}//end run()

	/**
	 * Grant the capability rights to the delegated groups and report what was done.
	 *
	 * @param IOutput $output The repair output.
	 * @param object  $mapper OpenRegister's schema mapper.
	 *
	 * @return void
	 */
	private function grantAndReport(IOutput $output, object $mapper): void {
		$groups = $this->delegatedGroups();
		if ($groups === []) {
			$output->info('No group is delegated the OpenCatalogi admin section; no capability right granted');
			return;
		}

		$output->info($this->grant(groups: $groups, mapper: $mapper));
	}//end grantAndReport()

	/**
	 * Grant the delegated groups every capability right on the catalog schema, when they lack one.
	 *
	 * @param array<int, string> $groups The delegated groups.
	 * @param object             $mapper OpenRegister's schema mapper.
	 *
	 * @return string What was done, for the repair output.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/changes/archive/2026-11-25-woo-access-boundary-hardening/specs/woo-compliance/spec.md#requirement-capabilities-are-rights-granted-per-group-req-wab-004
	 */
	private function grant(array $groups, object $mapper): string {
		$schema = $mapper->find(CapabilityRights::CATALOG_SCHEMA);
		$before = self::authorizationOf(schema: $schema);
		$after = self::granted(authorization: $before, groups: $groups);
		if ($after === $before) {
			return 'The delegated groups already hold every capability right';
		}

		$schema->setAuthorization($after);
		$mapper->update($schema);
		return 'Capability rights granted to '.count($groups).' delegated group(s)';
	}//end grant()

	/**
	 * A schema's authorization block, an empty one when it has none.
	 *
	 * @param object $schema The schema entity.
	 *
	 * @return array<string, mixed> The authorization.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function authorizationOf(object $schema): array {
		$authorization = $schema->getAuthorization();
		if (is_array($authorization) === false) {
			return [];
		}

		return $authorization;
	}//end authorizationOf()

	/**
	 * The authorization block with the groups added under every capability verb.
	 *
	 * @param array             $authorization The block.
	 * @param array<int,string> $groups        The groups to add.
	 *
	 * @return array The block, other keys and existing grants untouched.
	 */
	public static function granted(array $authorization, array $groups): array {
		foreach (array_keys(CapabilityRights::VERBS) as $verb) {
			$current = $authorization[$verb] ?? [];
			if (is_array($current) === false) {
				$current = [];
			}

			$merged = self::withGroups(current: $current, groups: $groups);
			if ($merged !== $current || array_key_exists($verb, $authorization) === false) {
				$authorization[$verb] = $merged;
			}
		}

		return $authorization;

	}//end granted()

	/**
	 * A list of groups with each missing group appended, existing ones kept in place.
	 *
	 * @param array             $current The groups already granted.
	 * @param array<int,string> $groups  The groups to add.
	 *
	 * @return array The groups.
	 */
	private static function withGroups(array $current, array $groups): array {
		foreach ($groups as $group) {
			if (in_array($group, $current, true) === false) {
				$current[] = $group;
			}
		}

		return $current;
	}//end withGroups()

	/**
	 * The groups Nextcloud delegated the OpenCatalogi admin section to.
	 *
	 * @return array<int,string> The group ids.
	 */
	private function delegatedGroups(): array {
		$query = $this->db->getQueryBuilder();
		$query->select('group_id')
			->from('authorized_groups')
			->where($query->expr()->eq('class', $query->createNamedParameter(OpenCatalogiAdmin::class)));

		$result = $query->executeQuery();
		$groups = [];
		while (($row = $result->fetch()) !== false) {
			if (is_string($row['group_id'] ?? null) === true && $row['group_id'] !== '') {
				$groups[] = $row['group_id'];
			}
		}

		$result->closeCursor();

		return array_values(array_unique($groups));

	}//end delegatedGroups()
}//end class
