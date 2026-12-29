<?php

/**
 * OpenCatalogi Hand Records To System repair step.
 *
 * Hands the depublication, inspection, comment-period, community and Woo-request
 * records an editor came to own back to the system identity, the owner these
 * records are written with since they are saved unowned.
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
 * @spec openspec/specs/publications/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Repair;

use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\Rbac\OwnedRecord;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Repair step: hand the records of the system-owned schemas to the system identity.
 *
 * Runs inside an OpenRegister system operation and uses OpenRegister's
 * release-to-system call, which writes one audit entry per record and leaves
 * a record the system already owns alone, so the step can run again. On an
 * OpenRegister without that call it does nothing and says so.
 *
 * @spec openspec/specs/publications/spec.md
 */
class HandRecordsToSystem implements IRepairStep {

	/**
	 * The schemas whose records the system owns, by their config key in the publication register.
	 */
	public const SCHEMA_KEYS = [
		'depublication_schema',
		'inspection_schema',
		'comment_period_schema',
		'service_status_schema',
		'woo_request_schema',
	];

	/**
	 * Records read per page.
	 */
	private const PAGE = 200;

	/**
	 * The OpenRegister services of the running step (`objects`, `registers`, `schemas`, `ownership`).
	 *
	 * @var array
	 */
	private array $services = [];

	/**
	 * Constructor.
	 *
	 * @param IAppManager        $appManager Whether OpenRegister is enabled.
	 * @param IAppConfig         $config     The configured register and schemas.
	 * @param ContainerInterface $container  Lazy OpenRegister lookups.
	 */
	public function __construct(
		private readonly IAppManager $appManager,
		private readonly IAppConfig $config,
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * Human-readable step name surfaced in occ and the admin UI.
	 *
	 * @return string The step name.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	public function getName(): string {
		return 'Hand depublication, inspection, comment-period, community and Woo-request records to the system';
	}//end getName()

	/**
	 * Hand every record of the system-owned schemas to the system.
	 *
	 * @param IOutput $output Upgrade output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	public function run(IOutput $output): void {
		$services = $this->openRegister(output: $output);
		if ($services === null) {
			return;
		}

		$register = $this->publicationRegister(output: $output);
		if ($register === null) {
			return;
		}

		$this->services = $services;
		$handed = (int)$services['objects']->runAsSystem(fn (): int => $this->handSchemas(register: $register, output: $output));

		$output->info(sprintf('Handed %d record(s) to the system.', $handed));
	}//end run()

	/**
	 * Hand the records of every configured schema to the system; a schema
	 * that fails is skipped with a warning.
	 *
	 * @param string  $register The register id.
	 * @param IOutput $output   The repair output.
	 *
	 * @return int The records handed.
	 */
	private function handSchemas(string $register, IOutput $output): int {
		$handed = 0;
		foreach (self::SCHEMA_KEYS as $key) {
			$schema = trim($this->config->getValueString('opencatalogi', $key, ''));
			if ($schema === '') {
				continue;
			}

			try {
				$handed += $this->handSchema(register: $register, schema: $schema);
			} catch (Throwable $e) {
				$output->warning($key . ': skipped, ' . $e->getMessage());
			}
		}

		return $handed;
	}//end handSchemas()

	/**
	 * The configured publication register, or null (said on the output) when
	 * none is configured.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return string|null The register id.
	 */
	private function publicationRegister(IOutput $output): ?string {
		$register = trim($this->config->getValueString('opencatalogi', 'publication_register', ''));
		if ($register === '') {
			$output->info('No publication register configured; no records to hand to the system');
			return null;
		}

		return $register;
	}//end publicationRegister()

	/**
	 * Hand one schema's records to the system, page by page.
	 *
	 * @param string $register The register id.
	 * @param string $schema   The schema id.
	 *
	 * @return int The records handed over.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function handSchema(string $register, string $schema): int {
		$registerEntity = $this->services['registers']->find($register);
		$schemaEntity   = $this->services['schemas']->find($schema);

		$handed = 0;
		$page   = 1;
		do {
			$rows = $this->pageOf(self: ['register' => $register, 'schema' => $schema], page: $page);
			foreach ($rows as $row) {
				$handed += $this->handRow(row: $row, tables: [$registerEntity, $schemaEntity]);
			}

			$page++;
			$fullPage = count($rows) === self::PAGE;
		} while ($fullPage === true);

		return $handed;
	}//end handSchema()

	/**
	 * One page of a schema's records, read without RBAC or multitenancy.
	 *
	 * @param array{register: string, schema: string} $self The register and schema.
	 * @param int                                      $page The page, from 1.
	 *
	 * @return array<int, mixed> The records on the page.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function pageOf(array $self, int $page): array {
		$result = $this->services['objects']->searchObjectsPaginated(
			['@self' => $self, '_limit' => self::PAGE, '_page' => $page],
			_rbac: false,
			_multitenancy: false
		);

		return ($result['results'] ?? []);
	}//end pageOf()

	/**
	 * Hand one record to the system when an owner other than the system holds it.
	 *
	 * @param mixed $row    The listed record.
	 * @param array $tables The register and schema entities.
	 *
	 * @return int 1 when the record changed hands, else 0.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function handRow(mixed $row, array $tables): int {
		$uuid = self::uuidOf(row: $row);
		if ($uuid === null) {
			return 0;
		}

		$object = $this->ownedObject(uuid: $uuid, tables: $tables);
		if ($object === null || in_array($object->getOwner(), [null, ''], true) === true) {
			return 0;
		}

		$record = new OwnedRecord(register: $tables[0], schema: $tables[1], object: $object);
		$outcome = $this->services['ownership']->releaseToSystem($record);

		return (int)(($outcome['changed'] ?? false) === true);
	}//end handRow()

	/**
	 * The stored object, read as the system without rendering or auditing.
	 *
	 * @param string $uuid   The object uuid.
	 * @param array  $tables The register and schema.
	 *
	 * @return object|null The object, or null when it does not exist.
	 */
	private function ownedObject(string $uuid, array $tables): ?object {
		return $this->services['objects']->find(
			id: $uuid,
			options: new ObjectFindOptions(register: $tables[0], schema: $tables[1], render: false, audit: false),
			_rbac: false,
			_multitenancy: false
		);
	}//end ownedObject()

	/**
	 * The uuid of a listed record, rendered or as an entity.
	 *
	 * @param mixed $row The listed record.
	 *
	 * @return string|null The uuid.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private static function uuidOf(mixed $row): ?string {
		if (is_object($row) === true && method_exists($row, 'getUuid') === true) {
			return $row->getUuid();
		}

		if (is_array($row) === true) {
			$uuid = ($row['@self']['id'] ?? $row['id'] ?? null);
			if (is_string($uuid) === true && $uuid !== '') {
				return $uuid;
			}
		}

		return null;
	}//end uuidOf()

	/**
	 * OpenRegister's object, ownership, register and schema services, from the container.
	 *
	 * @return array<string, object> The services by role.
	 *
	 * @throws Throwable When the container cannot resolve one of them.
	 */
	private function openRegisterServices(): array {
		return [
			'objects' => $this->container->get('OCA\OpenRegister\Service\ObjectService'),
			'ownership' => $this->container->get('OCA\OpenRegister\Service\Rbac\ObjectOwnershipServiceInterface'),
			'registers' => $this->container->get('OCA\OpenRegister\Db\RegisterMapper'),
			'schemas' => $this->container->get('OCA\OpenRegister\Db\SchemaMapper'),
		];
	}//end openRegisterServices()

	/**
	 * The OpenRegister services this step needs, or null when OpenRegister cannot hand records to the system.
	 *
	 * @param IOutput $output Upgrade output.
	 *
	 * @return array|null The services.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function openRegister(IOutput $output): ?array {
		if ($this->appManager->isEnabledForAnyone('openregister') === false) {
			$output->warning('OpenRegister is not enabled; no records were handed to the system');
			return null;
		}

		$services = $this->servicesOrWarn(output: $output);
		if ($services !== null && self::canHandToSystem(services: $services) === false) {
			$output->info('This OpenRegister cannot hand records to the system yet; nothing was changed');
			return null;
		}

		return $services;
	}//end openRegister()

	/**
	 * OpenRegister's object and ownership services, or null (with a warning) when they cannot be built.
	 *
	 * @param IOutput $output The repair step output.
	 *
	 * @return array<string, object>|null The services, or null.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function servicesOrWarn(IOutput $output): ?array {
		try {
			return $this->openRegisterServices();
		} catch (Throwable $e) {
			$output->warning('OpenRegister services unavailable; no records were handed to the system: ' . $e->getMessage());
			return null;
		}
	}//end servicesOrWarn()

	/**
	 * Whether this OpenRegister can release a record to the system and act as the system.
	 *
	 * @param array<string, object> $services OpenRegister's object and ownership services.
	 *
	 * @return bool True when every needed method and class exists.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function canHandToSystem(array $services): bool {
		return method_exists($services['ownership'], 'releaseToSystem') === true
			&& method_exists($services['objects'], 'runAsSystem') === true
			&& class_exists('OCA\OpenRegister\Service\Rbac\OwnedRecord') === true
			&& class_exists(ObjectFindOptions::class) === true;
	}//end canHandToSystem()
}//end class
