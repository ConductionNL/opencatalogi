<?php

/**
 * OpenCatalogi Subject Search.
 *
 * The subjects (`theme` objects) a public search term matches, shaped as
 * search results of their own type, each with the count of its public
 * publications (subjects-as-first-class-records, REQ-SUB-004). The caller runs
 * it inside the anonymous scope of the public search, so only what an
 * anonymous reader may see is matched.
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
 * @spec openspec/changes/archive/2026-11-25-subjects-as-first-class-records/specs/subjects/spec.md#requirement-public-search-returns-subjects-as-their-own-result-type-req-sub-004
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Subject;

use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCP\AppFramework\Db\Entity;

/**
 * Finds the subjects a search term matches.
 *
 * @spec openspec/changes/archive/2026-11-25-subjects-as-first-class-records/specs/subjects/spec.md#requirement-public-search-returns-subjects-as-their-own-result-type-req-sub-004
 */
class SubjectSearch {

	/**
	 * The `resultType` of a subject result.
	 *
	 * @var string
	 */
	public const RESULT_TYPE = 'subject';

	/**
	 * The most subjects one search answers with.
	 *
	 * @var int
	 */
	public const LIMIT = 20;

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterLookupInterface $registers    Resolves the theme register and schema.
	 * @param SubjectPublications         $publications Counts the public publications under a subject.
	 */
	public function __construct(
		private readonly OpenRegisterLookupInterface $registers,
		private readonly SubjectPublications $publications,
	) {

	}//end __construct()

	/**
	 * The subjects matching a search term, as subject results.
	 *
	 * An empty term, a theme register or schema that is not configured, or an
	 * object service without the search method answers no subjects.
	 *
	 * @param object $objectService OpenRegister's ObjectService.
	 * @param string $term          The search term.
	 *
	 * @return array<int, array<string, mixed>> The subject results: resultType, id, slug, title,
	 *                                          summary, image, publicationCount and url.
	 *
	 * @spec openspec/changes/archive/2026-11-25-subjects-as-first-class-records/specs/subjects/spec.md#requirement-public-search-returns-subjects-as-their-own-result-type-req-sub-004
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function search(object $objectService, string $term): array {
		$term = trim($term);
		if ($term === '' || method_exists($objectService, 'searchObjectsPaginated') === false) {
			return [];
		}

		$pair = $this->themePair();
		if ($pair === null) {
			return [];
		}

		return $this->subjectsOf(rows: self::listed(objectService: $objectService, pair: $pair, term: $term));
	}//end search()

	/**
	 * The theme rows OpenRegister lists for a term, under the caller's rights.
	 *
	 * @param object               $objectService OpenRegister's ObjectService.
	 * @param array<string, mixed> $pair          The configured theme register and schema.
	 * @param string               $term          The search term.
	 *
	 * @return iterable<mixed> The listed rows.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function listed(object $objectService, array $pair, string $term): iterable {
		$result = $objectService->searchObjectsPaginated(
			query: self::queryOf(pair: $pair, term: $term),
			_rbac: true,
			_multitenancy: false
		);

		return ($result['results'] ?? []);
	}//end listed()

	/**
	 * The paginated-search query for a term in the theme register and schema.
	 *
	 * @param array<string, mixed> $pair The configured theme register and schema.
	 * @param string               $term The search term.
	 *
	 * @return array<string, mixed> The query.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function queryOf(array $pair, string $term): array {
		return [
			'@self' => ['register' => $pair['register'], 'schema' => $pair['schema']],
			'_search' => $term,
			'_limit' => self::LIMIT,
		];
	}//end queryOf()

	/**
	 * The listed rows that read as subjects.
	 *
	 * @param iterable<mixed> $rows The listed rows.
	 *
	 * @return array<int, array<string, mixed>> The subjects.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function subjectsOf(iterable $rows): array {
		$subjects = [];
		foreach ($rows as $row) {
			$subject = $this->subjectResult(row: $row);
			if ($subject !== null) {
				$subjects[] = $subject;
			}
		}

		return $subjects;
	}//end subjectsOf()

	/**
	 * A theme row as a subject result, or null when it carries no id.
	 *
	 * @param mixed $row An OpenRegister row: an entity or an array.
	 *
	 * @return array<string, mixed>|null The subject result.
	 */
	private function subjectResult(mixed $row): ?array {
		$row = self::asArray(row: $row);
		if ($row === null) {
			return null;
		}

		$subjectId = (string)($row['@self']['id'] ?? ($row['id'] ?? ''));
		if ($subjectId === '') {
			return null;
		}

		return $this->subjectEntry(row: $row, subjectId: $subjectId);
	}//end subjectResult()

	/**
	 * A listed row as an array, or null when it is neither an entity nor an array.
	 *
	 * @param mixed $row An OpenRegister row: an entity or an array.
	 *
	 * @return array<string, mixed>|null The row.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function asArray(mixed $row): ?array {
		if ($row instanceof Entity) {
			$row = $row->jsonSerialize();
		}

		if (is_array($row) === false) {
			return null;
		}

		return $row;
	}//end asArray()

	/**
	 * The configured theme register and schema, or null when either is missing.
	 *
	 * @return array<string, mixed>|null The pair.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function themePair(): ?array {
		$pair = $this->registers->registerConfiguration(registerKey: 'theme_register', schemaKey: 'theme_schema');

		if (empty($pair['register']) === true || empty($pair['schema']) === true) {
			return null;
		}

		return $pair;
	}//end themePair()

	/**
	 * The subject result for a theme row with its id.
	 *
	 * @param array<string, mixed> $row       The theme row.
	 * @param string               $subjectId The row's id.
	 *
	 * @return array<string, mixed> The subject result.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function subjectEntry(array $row, string $subjectId): array {
		return [
			'resultType' => self::RESULT_TYPE,
			'id' => $subjectId,
			'slug' => ($row['slug'] ?? null),
			'title' => ($row['title'] ?? null),
			'summary' => ($row['summary'] ?? null),
			'image' => ($row['image'] ?? null),
			'publicationCount' => $this->publications->countPublic(subjectId: $subjectId),
			'url' => '/index.php/apps/opencatalogi/api/themes/'.rawurlencode($subjectId),
		];
	}//end subjectEntry()
}//end class
