<?php

/**
 * The harvest conflicts of every source, with the publication each collides with.
 *
 * @category Service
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
 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * One row per conflict over every OpenCatalogi source.
 *
 * The conflicts are OpenRegister's own list (its sync-records route, which
 * lists only conflicts on objects the caller may update); this class only
 * joins them with the local publication. A source whose records cannot be
 * read is named in `failed` and does not empty the rest. Nothing is stored.
 *
 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
 */
class HarvestConflictList {

	/**
	 * The application the sources read are owned by.
	 */
	public const APPLICATION = 'opencatalogi';

	/**
	 * OpenRegister's source table.
	 */
	private const SOURCE_MAPPER = 'OCA\OpenRegister\Db\SourceMapper';

	/**
	 * OpenRegister's sync records route.
	 */
	private const RECORDS_CONTROLLER = 'OCA\OpenRegister\Controller\SyncRecordsController';

	/**
	 * OpenRegister's object service.
	 */
	private const OBJECT_SERVICE = 'OCA\OpenRegister\Service\ObjectService';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container  Resolves OpenRegister's services.
	 * @param IAppManager        $appManager Whether OpenRegister is installed.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IAppManager $appManager,
	) {
	}//end __construct()

	/**
	 * The conflict rows, a page of them, and the sources that failed.
	 *
	 * @param int $limit  The page size.
	 * @param int $offset The first row of the page.
	 *
	 * @return array{results: array<int, array<string, mixed>>, total: int, limit: int, offset: int, failed: array<int, array<string, mixed>>} The page.
	 *
	 * @throws RuntimeException When OpenRegister is not installed or the sources cannot be read.
	 *
	 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
	 */
	public function list(int $limit=50, int $offset=0): array {
		$rows   = [];
		$failed = [];
		foreach ($this->sources() as $source) {
			try {
				foreach ($this->records(source: $source) as $record) {
					$rows[] = $this->row(source: $source, record: $record);
				}
			} catch (Throwable $e) {
				$failed[] = ['sourceId' => (string) $source->getId(), 'feed' => (string) $source->getTitle(), 'error' => $e->getMessage()];
			}
		}

		$limit = max(1, $limit);

		return [
			'results' => array_slice($rows, max(0, $offset), $limit),
			'total'   => count($rows),
			'limit'   => $limit,
			'offset'  => max(0, $offset),
			'failed'  => $failed,
		];
	}//end list()

	/**
	 * The dataset title a record carries, else its external id.
	 *
	 * @param array<string, mixed> $record The sync record.
	 *
	 * @return string The title.
	 *
	 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
	 */
	public static function datasetTitle(array $record): string {
		$mapped = $record['mappedData'] ?? null;
		if (is_array($mapped) === true && is_string($mapped['title'] ?? null) === true && $mapped['title'] !== '') {
			return $mapped['title'];
		}

		$raw = $record['rawData'] ?? null;
		if (is_array($raw) === true) {
			foreach (['title', 'dct:title', 'http://purl.org/dc/terms/title'] as $key) {
				$value = $raw[$key] ?? null;
				if (is_array($value) === true) {
					$value = $value['@value'] ?? null;
				}

				if (is_string($value) === true && $value !== '') {
					return $value;
				}
			}
		}

		return (string) ($record['externalId'] ?? '');
	}//end datasetTitle()

	/**
	 * The route to a publication, or null when the catalogue slug or the uuid is unknown.
	 *
	 * @param string|null $slug The catalogue slug.
	 * @param string      $uuid The publication.
	 *
	 * @return array<string, mixed>|null The route.
	 *
	 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
	 */
	public static function route(?string $slug, string $uuid): ?array {
		if ($slug === null || $slug === '' || $uuid === '') {
			return null;
		}

		return ['name' => 'PublicationDetail', 'params' => ['catalogSlug' => $slug, 'id' => $uuid]];
	}//end route()

	/**
	 * One row: the conflict with its feed, dataset and publication.
	 *
	 * @param object               $source The source.
	 * @param array<string, mixed> $record The sync record.
	 *
	 * @return array<string, mixed> The row.
	 */
	private function row(object $source, array $record): array {
		$uuid    = (string) ($record['objectUuid'] ?? '');
		$local   = null;
		if ($uuid !== '') {
			$local = $this->object(id: $uuid);
		}

		$dataset = self::datasetTitle(record: $record);
		$config  = $source->getConfig();
		$catalog = null;
		if (is_array($config) === true) {
			$catalog = ($config['targetCatalog'] ?? null);
		}

		$feed = (string) $source->getTitle();
		if ($feed === '') {
			$feed = (string) $source->getId();
		}

		$title = $dataset;
		if (is_array($local) === true && is_string($local['title'] ?? null) === true && $local['title'] !== '') {
			$title = $local['title'];
		}

		$objectUuid = null;
		if ($uuid !== '') {
			$objectUuid = $uuid;
		}

		return [
			'key'        => (string) $source->getId() . ':' . (string) ($record['id'] ?? ''),
			'sourceId'   => (string) $source->getId(),
			'recordId'   => ($record['id'] ?? null),
			'feed'       => $feed,
			'title'      => $title,
			'dataset'    => $dataset,
			'reason'     => ($record['conflictReason'] ?? null),
			'since'      => ($record['updated'] ?? ($record['created'] ?? null)),
			'route'      => self::route(slug: $this->slug(catalog: $catalog), uuid: $uuid),
			'objectUuid' => $objectUuid,
		];
	}//end row()

	/**
	 * A catalogue's slug, or null when it cannot be read.
	 *
	 * @param mixed $catalog The catalogue id the source imports into.
	 *
	 * @return string|null The slug.
	 */
	private function slug(mixed $catalog): ?string {
		if (is_scalar($catalog) === false || (string) $catalog === '') {
			return null;
		}

		$object = $this->object(id: (string) $catalog);
		$slug   = ($object['slug'] ?? null);
		if (is_string($slug) === false) {
			return null;
		}

		return $slug;
	}//end slug()

	/**
	 * One object as an array, or null when it cannot be read.
	 *
	 * @param string $id The object id or uuid.
	 *
	 * @return array<string, mixed>|null The object.
	 */
	private function object(string $id): ?array {
		try {
			$object = $this->service(serviceId: self::OBJECT_SERVICE)->find(id: $id, _rbac: false, _multitenancy: false);
		} catch (Throwable) {
			return null;
		}

		if (is_object($object) === false) {
			return null;
		}

		return $object->jsonSerialize();
	}//end object()

	/**
	 * A source's conflicts, out of the records OpenRegister lists for this caller.
	 *
	 * @param object $source The source.
	 *
	 * @return array<int, array<string, mixed>> The sync records.
	 *
	 * @throws RuntimeException When the route answers with an error.
	 */
	private function records(object $source): array {
		$controller = $this->service(serviceId: self::RECORDS_CONTROLLER);
		$response       = $controller->index((int) $source->getId());
		if ($response->getStatus() >= 400) {
			throw new RuntimeException('HTTP ' . $response->getStatus());
		}

		$data = $response->getData();

		$records = [];
		if (is_array($data['results'] ?? null) === true) {
			$records = $data['results'];
		}

		return array_values(
			array_filter(
				$records,
				static fn (mixed $record): bool => is_array($record) === true && ($record['status'] ?? null) === 'conflict'
			)
		);
	}//end records()

	/**
	 * The sources this app owns.
	 *
	 * @return array<int, object> The sources.
	 *
	 * @throws RuntimeException When they cannot be read.
	 */
	private function sources(): array {
		try {
			$sources = $this->service(serviceId: self::SOURCE_MAPPER)->findAll(null, null, ['application' => self::APPLICATION]);
		} catch (Throwable $e) {
			throw new RuntimeException('The harvest sources could not be read: ' . $e->getMessage(), 0, $e);
		}

		return array_values(
			array_filter(
				$sources,
				static fn (mixed $source): bool => is_object($source) === true && $source->getApplication() === self::APPLICATION
			)
		);
	}//end sources()

	/**
	 * One of OpenRegister's services.
	 *
	 * @param string $serviceId The service.
	 *
	 * @return object The service.
	 *
	 * @throws RuntimeException When OpenRegister is not installed.
	 */
	private function service(string $serviceId): object {
		if (in_array('openregister', $this->appManager->getInstalledApps(), true) === false) {
			throw new RuntimeException('OpenRegister is not installed.');
		}

		return $this->container->get($serviceId);
	}//end service()
}//end class
