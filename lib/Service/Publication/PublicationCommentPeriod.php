<?php

/**
 * The comment period a reader sees on a publication.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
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
 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use DateTimeInterface;
use DomainException;
use OCA\OpenCatalogi\Contract\PublicationCommentPeriodInterface;
use OCP\IAppConfig;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Adds `commentPeriod` to a publication a reader already may read.
 *
 * Comment periods are admin-only objects, so the period is read without RBAC,
 * and only for a publication the caller has already been given. What is added
 * is `CommentPeriodService::publicView()`, which carries the reaction form only
 * while the period is open. Dates that cannot be read give
 * `commentPeriodError: "unreadable-dates"` instead of a state. A period that
 * cannot be looked up adds nothing.
 *
 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-the-publication-carries-its-comment-period-s-state-req-pdp-003
 */
class PublicationCommentPeriod implements PublicationCommentPeriodInterface {

	/**
	 * Constructor.
	 *
	 * @param CommentPeriodService $periods   The period states and public view.
	 * @param IAppConfig           $config    Holds the register and the comment period schema.
	 * @param ContainerInterface   $container Server container, for the consumed OR ObjectService.
	 * @param LoggerInterface      $logger    Logger.
	 */
	public function __construct(
		private readonly CommentPeriodService $periods,
		private readonly IAppConfig $config,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * The publication with its comment period, when it has one.
	 *
	 * @param array<string, mixed>   $publication The publication as answered to the reader.
	 * @param DateTimeInterface|null $now         The moment; defaults to now.
	 *
	 * @return array<string, mixed> The publication, with `commentPeriod` or `commentPeriodError` when it has a period.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/tasks.md#3.1
	 */
	public function addTo(array $publication, ?DateTimeInterface $now = null): array {
		$id = self::publicationId(publication: $publication);
		if ($id === '') {
			return $publication;
		}

		$period = $this->find(publicationId: $id);
		if ($period === null) {
			return $publication;
		}

		return $this->withPeriod(publication: $publication, reading: ['period' => $period, 'now' => $now]);

	}//end addTo()

	/**
	 * The publication with its comment period, or a marker when the period's dates cannot be read.
	 *
	 * @param array                                           $publication The publication.
	 * @param array{period: array, now: DateTimeInterface|null} $reading     The stored period and the clock, for tests.
	 *
	 * @return array The publication.
	 */
	private function withPeriod(array $publication, array $reading): array {
		try {
			$publication['commentPeriod'] = $this->periods->publicView(period: $reading['period'], now: $reading['now']);
		} catch (DomainException $e) {
			$publication['commentPeriodError'] = 'unreadable-dates';
		}

		return $publication;
	}//end withPeriod()

	/**
	 * The id of a rendered publication: its `id`, else `@self.id`.
	 *
	 * @param array<string, mixed> $publication The publication.
	 *
	 * @return string The id, or '' when it has none.
	 */
	private static function publicationId(array $publication): string {
		$id = ($publication['id'] ?? null);
		if (is_string($id) === false || $id === '') {
			$id = ($publication['@self']['id'] ?? null);
		}

		if (is_string($id) === false && is_int($id) === false) {
			return '';
		}

		return (string) $id;

	}//end publicationId()

	/**
	 * The search for the period of one publication, or null when the register or schema is not configured.
	 *
	 * @param string $publicationId The publication id.
	 *
	 * @return array<string, mixed>|null The query.
	 */
	private function periodQuery(string $publicationId): ?array {
		$register = trim($this->config->getValueString('opencatalogi', 'publication_register', ''));
		$schema = trim($this->config->getValueString('opencatalogi', 'comment_period_schema', ''));
		if ($register === '' || $schema === '') {
			return null;
		}

		return ['@self' => ['register' => $register, 'schema' => $schema], 'publication' => $publicationId, '_limit' => 1];

	}//end periodQuery()

	/**
	 * The period of a publication, as an array.
	 *
	 * @param string $publicationId The publication id.
	 *
	 * @return array<string, mixed>|null The period, or null when it has none or none could be read.
	 */
	private function find(string $publicationId): ?array {
		$query = $this->periodQuery(publicationId: $publicationId);
		if ($query === null) {
			return null;
		}

		try {
			$objectService = $this->container->get('OCA\OpenRegister\Service\ObjectService');
			// The period is admin-only; the publication it belongs to was read with the caller's rights.
			$result = $objectService->searchObjectsPaginated(query: $query, _rbac: false, _multitenancy: false);
		} catch (\Throwable $e) {
			$this->logger->warning('[PublicationCommentPeriod] The comment period could not be read: ' . $e->getMessage());

			return null;
		}

		return self::periodOf(result: $result, publicationId: $publicationId);

	}//end find()

	/**
	 * The first period of a search result, when it belongs to the publication.
	 *
	 * @param mixed  $result        The paginated search result.
	 * @param string $publicationId The publication's id.
	 *
	 * @return array<string, mixed>|null The period, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-the-publication-carries-its-comment-period-s-state-req-pdp-003
	 */
	private static function periodOf(mixed $result, string $publicationId): ?array {
		$first = self::serialised(row: (((array) ($result['results'] ?? []))[0] ?? null));
		if (is_array($first) === false || (string) ($first['publication'] ?? '') !== $publicationId) {
			return null;
		}

		return $first;

	}//end periodOf()

	/**
	 * What a search row serialises to, or the value itself when it cannot.
	 *
	 * @param mixed $row The row.
	 *
	 * @return mixed The serialised row, or the value as given.
	 */
	private static function serialised(mixed $row): mixed {
		if (is_object($row) === true && method_exists($row, 'jsonSerialize') === true) {
			return $row->jsonSerialize();
		}

		return $row;
	}//end serialised()
}//end class
