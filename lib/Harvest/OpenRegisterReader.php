<?php

/**
 * Reads what the harvest views need from OpenRegister.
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
 * OpenRegister's services, resolved on demand, for the harvest views.
 *
 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
 */
class OpenRegisterReader {

	/**
	 * The classes of the OpenRegister services this reader resolves.
	 */
	private const SERVICES = [
		'sources'  => 'OCA\OpenRegister\Db\SourceMapper',
		'records'  => 'OCA\OpenRegister\Controller\SyncRecordsController',
		'objects'  => 'OCA\OpenRegister\Service\ObjectService',
	];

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
	 * The sources of an application.
	 *
	 * @param string $application The application that owns them.
	 *
	 * @return array<int, object> The sources.
	 *
	 * @throws RuntimeException When they cannot be read.
	 *
	 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
	 */
	public function sourcesOf(string $application): array {
		try {
			$found = $this->service(name: 'sources')->findAll(null, null, ['application' => $application]);
		} catch (Throwable $e) {
			throw new RuntimeException('The harvest sources could not be read: ' . $e->getMessage(), 0, $e);
		}

		return array_values(array_filter($found, static fn (mixed $one): bool => is_object($one) === true && $one->getApplication() === $application));
	}//end sourcesOf()

	/**
	 * The records OpenRegister lists for the caller on a source.
	 *
	 * @param int $sourceId The source.
	 *
	 * @return array<int, mixed> The records.
	 *
	 * @throws RuntimeException When the route answers with an error.
	 *
	 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
	 */
	public function recordsOf(int $sourceId): array {
		$answer = $this->service(name: 'records')->index($sourceId);
		if ($answer->getStatus() >= 400) {
			throw new RuntimeException('HTTP ' . $answer->getStatus());
		}

		$list = ($answer->getData()['results'] ?? []);

		if (is_array($list) === false) {
			return [];
		}

		return array_values($list);
	}//end recordsOf()

	/**
	 * One object as an array, or null when it cannot be read.
	 *
	 * Read with access checks off: a conflict record is only listed for a publication the caller may
	 * update (OpenRegister's own filter), and the row shows nothing beyond that publication's title and
	 * the slug of the catalogue it belongs to, which are public by design.
	 *
	 * @param string $id The object id or uuid.
	 *
	 * @return array<string, mixed>|null The object.
	 *
	 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
	 */
	public function objectOf(string $id): ?array {
		try {
			$found = $this->service(name: 'objects')->find(id: $id, _rbac: false, _multitenancy: false);
		} catch (Throwable) {
			return null;
		}

		if (is_object($found) === false) {
			return null;
		}

		return $found->jsonSerialize();
	}//end objectOf()

	/**
	 * One of OpenRegister's services.
	 *
	 * @param string $name The key in SERVICES.
	 *
	 * @return object The service.
	 *
	 * @throws RuntimeException When OpenRegister is not installed.
	 */
	private function service(string $name): object {
		if (in_array('openregister', $this->appManager->getInstalledApps(), true) === false) {
			throw new RuntimeException('OpenRegister is not installed.');
		}

		return $this->container->get(self::SERVICES[$name]);
	}//end service()
}//end class
