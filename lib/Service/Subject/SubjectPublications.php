<?php

/**
 * OpenCatalogi Subject Publications.
 *
 * The publications filed under a subject (a `theme` object), read as an
 * anonymous caller so a draft, scheduled, withdrawn or non-public publication is
 * never listed or counted, whoever calls the public route
 * (subjects-as-first-class-records, REQ-SUB-002, REQ-SUB-003).
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Subject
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
 * @spec openspec/changes/archive/2026-11-25-subjects-as-first-class-records/specs/subjects/spec.md#requirement-a-subject-lists-what-is-filed-under-it-req-sub-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Subject;

use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCP\AppFramework\Db\Entity;

/**
 * Lists and counts the public publications filed under a subject.
 *
 * @spec openspec/changes/archive/2026-11-25-subjects-as-first-class-records/specs/subjects/spec.md#requirement-a-subject-lists-what-is-filed-under-it-req-sub-003
 */
class SubjectPublications {

	/**
	 * The most publications one page lists.
	 */
	public const MAX_LIMIT = 100;

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterLookupInterface $registers Resolves the publication register pair and OpenRegister's ObjectService.
	 */
	public function __construct(
		private readonly OpenRegisterLookupInterface $registers,
	) {

	}//end __construct()

	/**
	 * The public publications filed under a subject, newest first, in the
	 * envelope of the public publications list.
	 *
	 * @param string $subjectId The subject's uuid.
	 * @param int    $limit     Rows per page, 1 to MAX_LIMIT.
	 * @param int    $page      The page, from 1.
	 *
	 * @return array{results: array<int, mixed>, total: int, limit: int, offset: int, page: int, pages: int}
	 *
	 * @throws \RuntimeException When OpenRegister is not installed.
	 *
	 * @spec openspec/changes/archive/2026-11-25-subjects-as-first-class-records/specs/subjects/spec.md#requirement-a-subject-lists-what-is-filed-under-it-req-sub-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function listPublic(string $subjectId, int $limit, int $page): array {
		$paging = [
			'_limit' => max(1, min(self::MAX_LIMIT, $limit)),
			'_page' => max(1, $page),
			'_order' => ['publicationDate' => 'DESC'],
		];

		return self::envelope(result: $this->publicSearch(subjectId: $subjectId, paging: $paging), paging: $paging);
	}//end listPublic()

	/**
	 * One page of a public search in the envelope of the public publications list.
	 *
	 * @param array<string, mixed> $result The search result: its rows and total.
	 * @param array<string, mixed> $paging The page asked for (`_limit`, `_page`), already clamped.
	 *
	 * @return array{results: array<int, mixed>, total: int, limit: int, offset: int, page: int, pages: int}
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function envelope(array $result, array $paging): array {
		$total = (int)($result['total'] ?? 0);
		return [
			'results' => self::serialised(rows: array_values(($result['results'] ?? []))),
			'total' => $total,
			'limit' => $paging['_limit'],
			'offset' => (($paging['_page'] - 1) * $paging['_limit']),
			'page' => $paging['_page'],
			'pages' => max(1, (int)ceil($total / $paging['_limit'])),
		];
	}//end envelope()

	/**
	 * The rows with every entity turned into its array form.
	 *
	 * @param array<int, mixed> $rows The listed rows.
	 *
	 * @return array<int, mixed> The rows.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function serialised(array $rows): array {
		foreach ($rows as $index => $row) {
			if ($row instanceof Entity) {
				$rows[$index] = $row->jsonSerialize();
			}
		}

		return $rows;
	}//end serialised()

	/**
	 * The number of public publications filed under a subject.
	 *
	 * @param string $subjectId The subject's uuid.
	 *
	 * @return int The count.
	 *
	 * @throws \RuntimeException When OpenRegister is not installed.
	 *
	 * @spec openspec/changes/archive/2026-11-25-subjects-as-first-class-records/specs/subjects/spec.md#requirement-the-featured-subjects-are-served-for-the-portal-req-sub-002
	 */
	public function countPublic(string $subjectId): int {
		$result = $this->publicSearch(subjectId: $subjectId, paging: ['_limit' => 1, '_page' => 1]);
		return (int)($result['total'] ?? 0);
	}//end countPublic()

	/**
	 * The search query for the publications filed under a subject.
	 *
	 * @param string               $subjectId The subject's uuid.
	 * @param array<string, mixed> $paging    Paging and order keys.
	 *
	 * @return array<string, mixed> The query.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function publicQuery(string $subjectId, array $paging): array {
		$pair = $this->registers->registerConfiguration(registerKey: 'publication_register', schemaKey: 'publication_schema');

		return array_merge(
			$paging,
			[
				'@self' => ['register' => $pair['register'], 'schema' => $pair['schema']],
				'themes' => $subjectId,
			]
		);
	}//end publicQuery()

	/**
	 * Run the search as an anonymous caller; anything but an array result lists nothing.
	 *
	 * @param object               $objectService OpenRegister's ObjectService, with runAsAnonymous.
	 * @param array<string, mixed> $query         The search query.
	 *
	 * @return array<string, mixed> OpenRegister's paginated search result.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function anonymously(object $objectService, array $query): array {
		$result = $objectService->runAsAnonymous(
			static fn (): array => $objectService->searchObjectsPaginated(query: $query, _rbac: true, _multitenancy: false)
		);

		if (is_array($result) === false) {
			return ['results' => [], 'total' => 0];
		}

		return $result;
	}//end anonymously()

	/**
	 * Search the publication schema for the subject as an anonymous caller.
	 *
	 * Fails closed: without OpenRegister's anonymous evaluation scope, or without
	 * a subject id, nothing is listed rather than what the session may see.
	 *
	 * @param string               $subjectId The subject's uuid.
	 * @param array<string, mixed> $paging    Paging and order keys.
	 *
	 * @return array<string, mixed> OpenRegister's paginated search result.
	 *
	 * @throws \RuntimeException When OpenRegister is not installed.
	 */
	private function publicSearch(string $subjectId, array $paging): array {
		$objectService = $this->registers->installedObjectService();
		if ($subjectId === '' || is_object($objectService) === false || method_exists($objectService, 'runAsAnonymous') === false) {
			return ['results' => [], 'total' => 0];
		}

		$query = $this->publicQuery(subjectId: $subjectId, paging: $paging);

		return self::anonymously(objectService: $objectService, query: $query);
	}//end publicSearch()
}//end class
