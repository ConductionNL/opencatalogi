<?php

/**
 * Edge cases of the changed-since read the endpoint test does not reach.
 *
 * A cursor whose moment is unreadable, a row without an update moment, a
 * register without a depublication schema and rows OpenRegister hands back
 * as entities or as something unreadable.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/oai-pmh-endpoint/specs/oai-pmh-endpoint/spec.md
 */

declare(strict_types=1);

namespace Unit\Service;

use DateTimeImmutable;
use JsonSerializable;
use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenCatalogi\Contract\DcatServiceInterface;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface;
use OCA\OpenCatalogi\Exception\MalformedChangesParameterException;
use OCA\OpenCatalogi\Service\CallerScope;
use OCA\OpenCatalogi\Service\CatalogScopeIds;
use OCA\OpenCatalogi\Service\ChangesService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for ChangesService's cursor, row and depublication edge cases.
 */
#[CoversClass(ChangesService::class)]
#[CoversClass(MalformedChangesParameterException::class)]
#[CoversClass(\OCA\OpenCatalogi\Service\UtcMoments::class)]
#[CoversClass(\OCA\OpenCatalogi\Service\ChangeRows::class)]
#[UsesClass(CallerScope::class)]
#[UsesClass(CatalogScopeIds::class)]
class ChangesServiceTest extends TestCase {

	/**
	 * The catalogue under test: register 1, schema 2.
	 *
	 * @var array<string, mixed>
	 */
	private const CATALOG = ['id' => 'cat-1', 'slug' => 'woo', 'registers' => [1], 'schemas' => [2]];

	/**
	 * The rows the publication search answers.
	 *
	 * @var array<int, mixed>
	 */
	private array $rows = [];

	/**
	 * The rows the DCAT mapping was handed.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private ?array $mapped = null;

	/**
	 * The queries the publication search was asked, in order.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $searched = [];

	/**
	 * The service over an OpenRegister without a depublication schema.
	 *
	 * @return ChangesService
	 */
	private function service(): ChangesService {
		$test = $this;
		$objectService = new class($test) {
			/**
			 * The test that holds the rows.
			 *
			 * @param ChangesServiceTest $test The test.
			 */
			public function __construct(private readonly ChangesServiceTest $test) {
			}

			/**
			 * OpenRegister's anonymous evaluation scope.
			 *
			 * @param callable $operation The read.
			 *
			 * @return mixed
			 */
			public function runAsAnonymous(callable $operation): mixed {
				return $operation();
			}

			/**
			 * The paginated search: the changed rows, never an archived one.
			 *
			 * @param array<string, mixed> $query The query.
			 * @param bool $_rbac Apply RBAC.
			 * @param bool $_multitenancy Apply multitenancy.
			 *
			 * @return array<string, mixed>
			 */
			public function searchObjectsPaginated(array $query = [], bool $_rbac = true, bool $_multitenancy = true, mixed ...$rest): array {
				$this->test->noteSearch(query: $query);
				if (isset($query['status']) === true) {
					return ['results' => []];
				}

				return ['results' => $this->test->rows()];
			}
		};

		$lookup = $this->createMock(OpenRegisterLookupInterface::class);
		$lookup->method('installedObjectService')->willReturn($objectService);
		$lookup->expects($this->any())->method('registerConfiguration')->willThrowException(new RuntimeException('no depublication schema'));

		$dcat = $this->createMock(DcatServiceInterface::class);
		$dcat->method('mapDatasets')->willReturnCallback(
			function (array $catalog, array $publications): array {
				$this->mapped = $publications;
				return array_map(static fn (array $row): string => (string)($row['@self']['uuid'] ?? ''), $publications);
			}
		);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('now')->willReturn(new DateTimeImmutable('2026-11-13T12:00:00Z'));

		return new ChangesService(
			openRegister: $lookup,
			catalogiService: $this->createMock(CatalogiServiceInterface::class),
			queryService: $this->createMock(PublicationQueryServiceInterface::class),
			dcat: $dcat,
			time: $time,
			urls: $this->createMock(IURLGenerator::class),
		);
	}

	/**
	 * The rows the search answers.
	 *
	 * @return array<int, mixed>
	 */
	public function rows(): array {
		return $this->rows;
	}

	/**
	 * Note a query the search was asked.
	 *
	 * @param array<string, mixed> $query The query.
	 *
	 * @return void
	 */
	public function noteSearch(array $query): void {
		$this->searched[] = $query;
	}

	/**
	 * A cursor the app could have issued, with the given payload.
	 *
	 * @param array<string, mixed> $payload The cursor payload.
	 *
	 * @return string
	 */
	private static function cursor(array $payload): string {
		return rtrim(strtr(base64_encode((string)json_encode($payload)), '+/', '-_'), '=');
	}

	/**
	 * A well-formed cursor whose moment is not ISO 8601 is refused as `cursor`.
	 *
	 * @return void
	 */
	public function testACursorWithAnUnreadableMomentIsRefused(): void {
		$cursor = self::cursor(['until' => 'yesterday', 'page' => 2]);

		try {
			$this->service()->changesSince(self::CATALOG, ['since' => new DateTimeImmutable('2026-11-01T00:00:00Z'), 'cursor' => $cursor]);
			$this->fail('An unreadable cursor moment was accepted.');
		} catch (MalformedChangesParameterException $e) {
			$this->assertSame('cursor', $e->getParameter());
			$this->assertSame('cursor cannot be read', $e->getMessage());
		}
	}

	/**
	 * A malformed `since` names `since`.
	 *
	 * @return void
	 */
	public function testAMalformedSinceNamesSince(): void {
		try {
			$this->service()->parseSince('13-11-2026');
			$this->fail('A non-ISO since was accepted.');
		} catch (MalformedChangesParameterException $e) {
			$this->assertSame('since', $e->getParameter());
		}
	}

	/**
	 * Entity rows are read through jsonSerialize; rows without an update
	 * moment or that cannot be read are left out, and without a depublication
	 * schema nothing is withdrawn.
	 *
	 * @return void
	 */
	public function testEntityRowsAreReadAndUndatedOrUnreadableRowsAreLeftOut(): void {
		$entity = new class implements JsonSerializable {
			/**
			 * The row as OpenRegister's entity serialises it.
			 *
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return ['@self' => ['uuid' => 'entity-1', 'updated' => '2026-11-05T10:00:00Z']];
			}
		};
		$this->rows = [
			$entity,
			['@self' => ['uuid' => 'undated']],
			'not-a-row',
			['@self' => ['uuid' => 'array-1', 'updated' => '2026-11-04T10:00:00Z']],
		];

		$answer = $this->service()->changesSince(self::CATALOG, ['since' => new DateTimeImmutable('2026-11-01T00:00:00Z')]);

		$this->assertSame(['array-1', 'entity-1'], $answer['changed']);
		$this->assertSame([], $answer['withdrawn']);
		$this->assertNull($answer['next']);
		$this->assertSame('2026-11-01T00:00:00Z', $answer['since']);
		$this->assertSame('2026-11-13T12:00:00Z', $answer['until']);
		$this->assertCount(2, (array)$this->mapped);
		// With nothing depublished no search is made for which ids are in the catalogue.
		$this->assertCount(2, $this->searched);
		$this->assertSame([], array_values(array_filter($this->searched, static fn (array $query): bool => ($query['_limit'] ?? null) === 0)));
	}

	/**
	 * Only archived rows that were once released and changed at or after the moment are reported, keyed by id.
	 *
	 * @spec openspec/changes/oai-pmh-endpoint/specs/oai-pmh-endpoint/spec.md#requirement-a-withdrawn-record-is-reported-not-shown-oai-007
	 */
	public function testOnlyArchivedRowsAtOrAfterTheMomentWithAnIdAreReportedAsArchived(): void {
		$archived = static fn (string $id, string $updated): array => [
			'@self'           => ['uuid' => $id, 'updated' => $updated],
			'status'          => 'archived',
			'firstReleasedAt' => '2026-01-01T00:00:00Z',
		];
		$rows = [
			$archived('kept', '2026-11-01T00:00:00Z'),
			$archived('at-the-moment', '2026-10-01T00:00:00Z'),
			$archived('too-old', '2026-09-30T23:59:59Z'),
			$archived('', '2026-11-01T00:00:00Z'),
			['@self' => ['uuid' => 'never-released', 'updated' => '2026-11-01T00:00:00Z'], 'status' => 'archived'],
		];

		$method = new \ReflectionMethod(ChangesService::class, 'archivedAfter');
		$found  = $method->invoke(null, $rows, new DateTimeImmutable('2026-10-01T00:00:00Z'));

		$this->assertSame(['kept', 'at-the-moment'], array_keys($found));
		$this->assertSame('2026-11-01T00:00:00+00:00', $found['kept']->format('c'));
	}//end testOnlyArchivedRowsAtOrAfterTheMomentWithAnIdAreReportedAsArchived()
}//end class
