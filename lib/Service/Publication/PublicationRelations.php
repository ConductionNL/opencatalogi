<?php

/**
 * The relations a reader of a public publication may see, read from both sides.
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
 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-the-public-response-carries-the-relations-a-reader-may-see-req-prs-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface;
use OCP\IURLGenerator;
use Throwable;

/**
 * Builds `relations: [{type, label, direction, id, title, url}]` for one publication.
 *
 * The rows come from OpenRegister's `uses` (outgoing) and `used` (incoming)
 * lookups, which carry a `relation` block with the property, the direction
 * and the label for that direction. Only the four publication relation
 * properties count. A related publication is kept only when the public read
 * path would return it: inside the catalogue's registers and schemas, past
 * the read-rule guard, and published now for an anonymous caller. Anything
 * that fails gives no relations rather than a partial or unguarded list.
 *
 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-the-public-response-carries-the-relations-a-reader-may-see-req-prs-002
 */
final class PublicationRelations {

	/**
	 * How many related objects one direction reads.
	 */
	private const LIMIT = 100;

	/**
	 * Constructor.
	 *
	 * @param PublicationQueryServiceInterface $queryService The read-rule guard and the published predicate.
	 * @param IURLGenerator $urlGenerator Makes the absolute link to a related publication.
	 */
	public function __construct(
		private readonly PublicationQueryServiceInterface $queryService,
		private readonly IURLGenerator $urlGenerator,
	) {

	}//end __construct()

	/**
	 * The relations of a publication a reader may see, outgoing first.
	 *
	 * @param object $objectService OpenRegister's ObjectService, pinned to the publication's register and schema.
	 * @param string $publicationId The publication's uuid.
	 * @param array{registers: array<int, mixed>, schemas: array<int, mixed>, catalogSlug: string} $catalog The catalogue: its registers
	 *        and schemas, and the slug the links point into.
	 *
	 * @return array<int, array{type: string, label: mixed, direction: string, id: string, title: string, url: string}> The relations.
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-the-public-response-carries-the-relations-a-reader-may-see-req-prs-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing
	 */
	public function forPublication(object $objectService, string $publicationId, array $catalog): array {
		$rows = $this->relatedRows(objectService: $objectService, publicationId: $publicationId);

		$scope = $this->scopeOf(catalog: $catalog);
		$relations = [];
		foreach ($rows as $row) {
			$relation = $this->relationOf(row: $row, scope: $scope);
			if ($relation !== null && $relation['id'] !== $publicationId) {
				$relations[] = $relation;
			}
		}

		return $relations;
	}//end forPublication()

	/**
	 * The catalog scope a related publication must fall in, and whether the caller is anonymous.
	 *
	 * @param array<string, mixed> $catalog The catalog: registers, schemas and slug.
	 *
	 * @return array<string, mixed> The scope.
	 */
	private function scopeOf(array $catalog): array {
		return [
			'registers' => array_map('strval', $catalog['registers']),
			'schemas' => array_map('strval', $catalog['schemas']),
			'catalogSlug' => $catalog['catalogSlug'],
			'anonymous' => $this->queryService->isAnonymous(),
		];
	}//end scopeOf()

	/**
	 * The rows the publication points at, then the rows pointing at it, each
	 * after the read-rule guard; none when either lookup fails.
	 *
	 * @param object $objectService OpenRegister's ObjectService, pinned to the publication's register and schema.
	 * @param string $publicationId The publication's uuid.
	 *
	 * @return array<int, mixed> The rows, outgoing first.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function relatedRows(object $objectService, string $publicationId): array {
		try {
			$query = ['_limit' => self::LIMIT, '_offset' => 0];
			return array_merge(
				$this->guardedRows(result: $objectService->getObjectUses(objectId: $publicationId, query: $query, _rbac: true, _multitenancy: true)),
				$this->guardedRows(result: $objectService->getObjectUsedBy(objectId: $publicationId, query: $query, _rbac: true, _multitenancy: true))
			);
		} catch (Throwable $e) {
			return [];
		}
	}//end relatedRows()

	/**
	 * The rows of a lookup answer after the read-rule guard.
	 *
	 * @param mixed $result The lookup answer.
	 *
	 * @return array<int, mixed> The rows.
	 */
	private function guardedRows(mixed $result): array {
		if (is_array($result) === false) {
			return [];
		}

		$rows = ($this->queryService->applyReadRuleGuardToRows(result: $result)['results'] ?? []);
		if (is_array($rows) === false) {
			return [];
		}

		return array_values($rows);
	}//end guardedRows()

	/**
	 * One row as a relation, or null when the reader may not see it or it is not a publication relation.
	 *
	 * @param mixed $row The related object with its `relation` block.
	 * @param array{registers: array<int, string>, schemas: array<int, string>, catalogSlug: string, anonymous: bool} $scope The catalogue
	 *        scope, the catalogue the link points into, and whether the caller has no session.
	 *
	 * @return array{type: string, label: mixed, direction: string, id: string, title: string, url: string}|null The relation.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing
	 */
	private function relationOf(mixed $row, array $scope): ?array {
		$row = self::relationRow(row: $row);
		if ($row === null) {
			return null;
		}

		$self = (array)($row['@self'] ?? []);
		$id = (string)($self['id'] ?? $row['id'] ?? '');
		if ($this->isVisible(row: $row, id: $id, scope: $scope) === false) {
			return null;
		}

		return $this->relationEntry(row: $row, catalogSlug: $scope['catalogSlug']);
	}//end relationOf()

	/**
	 * The listed form of one visible relation.
	 *
	 * @param array  $row         The relation row, with the related object's id in `@self.id` or `id`.
	 * @param string $catalogSlug The catalogue the relation is read in.
	 *
	 * @return array The relation entry.
	 */
	private function relationEntry(array $row, string $catalogSlug): array {
		$self = (array)($row['@self'] ?? []);
		$id = (string)($self['id'] ?? $row['id'] ?? '');

		return [
			'type' => (string)$row['relation']['property'],
			'label' => ($row['relation']['displayLabel'] ?? null),
			'direction' => (string)($row['relation']['direction'] ?? ''),
			'id' => $id,
			'title' => (string)($row['title'] ?? $self['name'] ?? ''),
			'url' => $this->urlGenerator->getAbsoluteURL('/index.php/apps/opencatalogi/api/' . rawurlencode($catalogSlug) . '/' . rawurlencode($id)),
		];
	}//end relationEntry()

	/**
	 * A row as an array when it carries a publication relation, else null.
	 *
	 * @param mixed $row The related object with its `relation` block.
	 *
	 * @return array<string, mixed>|null The row.
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-the-public-response-carries-the-relations-a-reader-may-see-req-prs-002
	 */
	private static function relationRow(mixed $row): ?array {
		if (is_object($row) === true && method_exists($row, 'jsonSerialize') === true) {
			$row = $row->jsonSerialize();
		}

		$relation = null;
		if (is_array($row) === true) {
			$relation = ($row['relation'] ?? null);
		}

		if (self::isPublicRelation(relation: $relation) === false) {
			return null;
		}

		return $row;
	}//end relationRow()

	/**
	 * Whether a row's `relation` block names one of the relation properties a reader may see.
	 *
	 * @param mixed $relation The row's `relation` value.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-the-public-response-carries-the-relations-a-reader-may-see-req-prs-002
	 */
	private static function isPublicRelation(mixed $relation): bool {
		return is_array($relation) === true && in_array((string)($relation['property'] ?? ''), PublicationLinkRules::RELATION_PROPERTIES, true) === true;
	}//end isPublicRelation()

	/**
	 * Whether the reader may see a related row: it has an id, sits in the catalogue scope and, for an anonymous reader, is public.
	 *
	 * @param array<string, mixed> $row The related object.
	 * @param string $id The related object's id.
	 * @param array{registers: array<int, string>, schemas: array<int, string>, anonymous: bool} $scope The catalogue scope, and whether
	 *        the caller has no session.
	 *
	 * @return bool True when the relation may be shown.
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-the-public-response-carries-the-relations-a-reader-may-see-req-prs-002
	 */
	private function isVisible(array $row, string $id, array $scope): bool {
		return $id !== ''
			&& $this->inScope(self: (array)($row['@self'] ?? []), scope: $scope) === true
			&& ($scope['anonymous'] === false || $this->queryService->isObjectPublic(objectData: $row) === true);
	}//end isVisible()

	/**
	 * Whether a row's register and schema are in the catalogue scope.
	 *
	 * @param array<string, mixed> $self The row's `@self`.
	 * @param array{registers: array<int, string>, schemas: array<int, string>} $scope The catalogue scope.
	 *
	 * @return bool True inside the scope.
	 */
	private function inScope(array $self, array $scope): bool {
		$register = (string)($self['register'] ?? '');
		$schema = (string)($self['schema'] ?? '');

		return $register !== '' && $schema !== ''
			&& in_array($register, $scope['registers'], true) === true
			&& in_array($schema, $scope['schemas'], true) === true;
	}//end inScope()
}//end class
