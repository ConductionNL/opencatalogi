<?php

/**
 * Ready publications
 *
 * The publications in the stored state `approved` that the caller may read, so
 * a calling system can reconcile its own state against exactly the set that is
 * ready to publish (publication-lifecycle-on-or REQ-PLC-005). Read through
 * OpenRegister's object service with RBAC on: the caller's own read rights
 * decide what is listed.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-caller-lists-exactly-the-publications-ready-to-publish-req-plc-005
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCP\AppFramework\Db\Entity;

/**
 * Lists the approved publications a caller may read.
 *
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-caller-lists-exactly-the-publications-ready-to-publish-req-plc-005
 */
class ReadyPublicationsService {

	/**
	 * The most approved publications one answer lists.
	 *
	 * @var int
	 */
	public const LIMIT = 1000;

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterLookupInterface $openRegister The object service and the publication register and schema.
	 */
	public function __construct(
		private readonly OpenRegisterLookupInterface $openRegister,
	) {
	}//end __construct()

	/**
	 * The approved publications, optionally since a moment of approval, for one case reference and for one source identifier.
	 *
	 * @param DateTimeImmutable|null $since            Only publications approved at or after it.
	 * @param string|null            $caseReference    Only publications carrying exactly this case reference.
	 * @param string|null            $sourceIdentifier `<system>:<identifier>`: only publications carrying that
	 *                                                 entry in `sourceIdentifiers`, public or not.
	 *
	 * @return array{results: list<array<string, mixed>>, total: int, since: string|null}
	 *
	 * @throws InvalidArgumentException When `sourceIdentifier` is given and is not `<system>:<identifier>`.
	 * @throws \RuntimeException         When the publication register is not configured or OpenRegister is unavailable.
	 *
	 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-caller-lists-exactly-the-publications-ready-to-publish-req-plc-005
	 * @spec openspec/changes/publication-relations-place-and-source-ids/tasks.md#task-2.3
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SourceIdentifierFilter::parse() is a pure function over the parameter.
	 */
	public function ready(?DateTimeImmutable $since = null, ?string $caseReference = null, ?string $sourceIdentifier = null): array {
		$pair = self::pairOf(sourceIdentifier: $sourceIdentifier);
		$page = $this->openRegister->objectService()->searchObjectsPaginated(query: $this->query(caseReference: $caseReference, pair: $pair), _rbac: true);
		$filter = ['since' => $since, 'caseReference' => $caseReference, 'pair' => $pair];
		$publications = array_map(static fn (mixed $row): array => self::asArray(row: $row), (array)($page['results'] ?? []));
		$ready = array_filter($publications, static fn (array $publication): bool => self::selected(publication: $publication, filter: $filter));
		$results = array_values(array_map(static fn (array $publication): array => self::shown(publication: $publication), $ready));

		return [
			'results' => $results,
			'total' => count($results),
			'since' => $since?->format(DATE_ATOM),
		];
	}//end ready()

	/**
	 * Whether a publication is ready and carries the asked source identifier.
	 *
	 * @param array<string, mixed> $publication The publication.
	 * @param array<string, mixed> $filter      The `since`, `caseReference` and `pair` of the request.
	 *
	 * @return bool True when it is listed.
	 */
	private static function selected(array $publication, array $filter): bool {
		return self::isReady(publication: $publication, filter: $filter) === true
			&& self::carries(publication: $publication, pair: $filter['pair']) === true;
	}//end selected()

	/**
	 * The parsed source identifier filter, or null when none was asked.
	 *
	 * @param string|null $sourceIdentifier The `<system>:<identifier>` value, or none.
	 *
	 * @return array{system: string, identifier: string}|null The pair.
	 *
	 * @throws InvalidArgumentException When the value is given and is not `<system>:<identifier>`.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SourceIdentifierFilter::parse() is a pure function over the parameter.
	 */
	private static function pairOf(?string $sourceIdentifier): ?array {
		if (trim((string)$sourceIdentifier) === '') {
			return null;
		}

		$pair = SourceIdentifierFilter::parse(value: (string)$sourceIdentifier);
		if ($pair === null) {
			throw new InvalidArgumentException('sourceIdentifier is not <system>:<identifier>');
		}

		return $pair;
	}//end pairOf()

	/**
	 * The query for the approved publications, with the case reference and the source identifier when asked.
	 *
	 * @param string|null                                    $caseReference The case reference, or none.
	 * @param array{system: string, identifier: string}|null $pair          The parsed source identifier, or none.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws \RuntimeException When the publication register is not configured.
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/tasks.md#task-2.3
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SourceIdentifierFilter::forInternalQuery() is a pure function over the query.
	 */
	private function query(?string $caseReference, ?array $pair): array {
		$configuration = $this->openRegister->registerConfiguration(registerKey: 'publication_register', schemaKey: 'publication_schema');
		$query = [
			'@self' => ['register' => $configuration['register'], 'schema' => $configuration['schema']],
			'status' => 'approved',
			'_limit' => self::LIMIT,
		];
		if ($caseReference !== null && $caseReference !== '') {
			$query['caseReference'] = $caseReference;
		}

		if ($pair !== null) {
			$query = SourceIdentifierFilter::forInternalQuery(query: $query, pair: $pair);
		}

		return $query;
	}//end query()

	/**
	 * Whether a row carries the asked source identifier; true when none is asked.
	 *
	 * @param array<string, mixed>                           $publication The publication.
	 * @param array{system: string, identifier: string}|null $pair        The parsed source identifier, or none.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/tasks.md#task-2.3
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SourceIdentifierFilter::holds() is a pure function over the row.
	 */
	private static function carries(array $publication, ?array $pair): bool {
		return $pair === null || SourceIdentifierFilter::holds(publication: $publication, pair: $pair) === true;
	}//end carries()

	/**
	 * Whether a row is approved, approved at or after `since`, and carries the asked case reference.
	 *
	 * The query already asks for these; the check is repeated so a backend that
	 * ignores a filter can never widen the answer.
	 *
	 * @param array<string, mixed>                                            $publication The publication.
	 * @param array{since: DateTimeImmutable|null, caseReference: string|null} $filter      The moment and the case reference, or none.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function isReady(array $publication, array $filter): bool {
		['since' => $since, 'caseReference' => $caseReference] = $filter;
		if (($publication['status'] ?? null) !== 'approved' || self::otherCase(publication: $publication, caseReference: $caseReference) === true) {
			return false;
		}

		if ($since === null) {
			return true;
		}

		$approvedAt = self::moment(value: ($publication['approvedAt'] ?? null));

		return $approvedAt !== null && $approvedAt >= $since;
	}//end isReady()

	/**
	 * Whether a case reference is asked for and the publication belongs to another one.
	 *
	 * @param array<string, mixed> $publication   The publication.
	 * @param string|null          $caseReference The case reference asked for, or none.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function otherCase(array $publication, ?string $caseReference): bool {
		return $caseReference !== null && $caseReference !== '' && ($publication['caseReference'] ?? null) !== $caseReference;
	}//end otherCase()

	/**
	 * One listed publication: id, title, catalog, case reference, moment of approval and last update.
	 *
	 * @param array<string, mixed> $publication The publication.
	 *
	 * @return array<string, mixed>
	 */
	private static function shown(array $publication): array {
		$self = (array)($publication['@self'] ?? []);

		return [
			'id' => (string)($publication['id'] ?? ($self['id'] ?? ($self['uuid'] ?? ''))),
			'title' => ($publication['title'] ?? null),
			'catalog' => ($publication['catalog'] ?? null),
			'caseReference' => ($publication['caseReference'] ?? null),
			'approvedAt' => ($publication['approvedAt'] ?? null),
			'updated' => ($self['updated'] ?? ($publication['updated'] ?? null)),
		];
	}//end shown()

	/**
	 * A row as an array: an entity serialised, an array as it is.
	 *
	 * @param mixed $row The row.
	 *
	 * @return array<string, mixed>
	 */
	private static function asArray(mixed $row): array {
		if ($row instanceof Entity) {
			$row = $row->jsonSerialize();
		}

		if (is_array($row) === false) {
			return [];
		}

		return $row;
	}//end asArray()

	/**
	 * A date-time, or null when it does not read as one.
	 *
	 * @param mixed $value The value.
	 *
	 * @return DateTimeImmutable|null
	 */
	private static function moment(mixed $value): ?DateTimeImmutable {
		if (is_string($value) === false || trim($value) === '') {
			return null;
		}

		try {
			return new DateTimeImmutable($value);
		} catch (\Exception $e) {
			return null;
		}
	}//end moment()
}//end class
