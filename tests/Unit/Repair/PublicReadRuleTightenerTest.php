<?php

/**
 * Unit tests for PublicReadRuleTightener: a date-only public read rule gets the published
 * condition, other rules and schemas are left alone, and a failing mapper or save is reported.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Repair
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
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-existing-publications-get-a-stored-state-on-upgrade-req-plc-007
 */

declare(strict_types=1);

namespace Unit\Repair;

use OCA\OpenCatalogi\Repair\PublicReadRuleTightener;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

#[CoversClass(PublicReadRuleTightener::class)]
class PublicReadRuleTightenerTest extends TestCase {

	/**
	 * Messages the output received, by level.
	 *
	 * @var array{info: list<string>, warning: list<string>}
	 */
	private array $messages = ['info' => [], 'warning' => []];

	/**
	 * A schema that keeps its authorization and its slug.
	 *
	 * @param string               $slug          The slug.
	 * @param array<string, mixed> $authorization The authorization.
	 *
	 * @return object The schema.
	 */
	private function schema(string $slug, array $authorization): object {
		return new class($slug, $authorization) {

			/**
			 * Constructor.
			 *
			 * @param string               $slug          The slug.
			 * @param array<string, mixed> $authorization The authorization.
			 */
			public function __construct(private string $slug, private array $authorization) {
			}

			/**
			 * The slug.
			 *
			 * @return string The slug.
			 */
			public function getSlug(): string {
				return $this->slug;
			}

			/**
			 * The id.
			 *
			 * @return int The id.
			 */
			public function getId(): int {
				return 12;
			}

			/**
			 * The authorization.
			 *
			 * @return array<string, mixed> The authorization.
			 */
			public function getAuthorization(): array {
				return $this->authorization;
			}

			/**
			 * Set the authorization.
			 *
			 * @param array<string, mixed> $authorization The authorization.
			 *
			 * @return void
			 */
			public function setAuthorization(array $authorization): void {
				$this->authorization = $authorization;
			}
		};
	}//end schema()

	/**
	 * A schema mapper that lists the given schemas and records what it saved.
	 *
	 * @param list<object>   $schemas The schemas it finds.
	 * @param \Throwable|null $failure Thrown by update() when set.
	 *
	 * @return object The mapper.
	 */
	private function mapper(array $schemas, ?\Throwable $failure=null): object {
		return new class($schemas, $failure) {

			/**
			 * The schemas it saved.
			 *
			 * @var list<object>
			 */
			public array $updated = [];

			/**
			 * Constructor.
			 *
			 * @param list<object>    $schemas The schemas.
			 * @param \Throwable|null $failure The failure.
			 */
			public function __construct(private array $schemas, private ?\Throwable $failure) {
			}

			/**
			 * All schemas.
			 *
			 * @return list<object> The schemas.
			 */
			public function findAll(): array {
				return $this->schemas;
			}

			/**
			 * Save a schema.
			 *
			 * @param object $schema The schema.
			 *
			 * @return object The schema.
			 */
			public function update(object $schema): object {
				if ($this->failure !== null) {
					throw $this->failure;
				}

				$this->updated[] = $schema;
				return $schema;
			}
		};
	}//end mapper()

	/**
	 * Run the tightener over a container that answers with the given mapper or failure.
	 *
	 * @param object|\Throwable $mapperOrFailure The mapper, or the failure the container throws.
	 *
	 * @return void
	 */
	private function runTightener(object $mapperOrFailure): void {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($mapperOrFailure): object {
				if ($mapperOrFailure instanceof \Throwable) {
					throw $mapperOrFailure;
				}

				return $mapperOrFailure;
			}
		);
		$output = $this->createMock(originalClassName: IOutput::class);
		$output->method('info')->willReturnCallback(function (string $message): void {
			$this->messages['info'][] = $message;
		});
		$output->method('warning')->willReturnCallback(function (string $message): void {
			$this->messages['warning'][] = $message;
		});

		(new PublicReadRuleTightener(container: $container))->requirePublished(output: $output);
	}//end runTightener()

	/**
	 * Only a public rule that matches on the date and names no status gets the condition, and only on a publication schema.
	 *
	 * @return void
	 */
	public function testADateOnlyPublicRuleGetsThePublishedCondition(): void {
		$dateOnly = ['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now']], 'crossOrganisation' => true];
		$named    = ['group' => 'public', 'match' => ['status' => 'published', 'publicationDate' => ['$lte' => '$now']]];
		$noDate   = ['group' => 'public', 'match' => ['catalog' => 'x']];
		$other    = ['group' => 'editors', 'match' => ['publicationDate' => ['$lte' => '$now']]];
		$rules    = [$dateOnly, $named, $noDate, $other, 'authenticated'];
		$schema   = $this->schema(slug: 'Publication', authorization: ['read' => $rules, 'update' => ['editors']]);
		$catalog  = $this->schema(slug: 'catalog', authorization: ['read' => [$dateOnly]]);
		$mapper   = $this->mapper(schemas: [$schema, $catalog]);
		$this->runTightener(mapperOrFailure: $mapper);

		$this->assertSame(expected: [$schema], actual: $mapper->updated);
		$this->assertSame(expected: [
				'read'   => [
					['group' => 'public', 'match' => ['status' => 'published', 'publicationDate' => ['$lte' => '$now']], 'crossOrganisation' => true],
					$named,
					$noDate,
					$other,
					'authenticated',
				],
				'update' => ['editors'],
			], actual: $schema->getAuthorization());
		$this->assertSame(expected: ['read' => [$dateOnly]], actual: $catalog->getAuthorization());
		$expected = ['BackfillPublicationLifecycleState: the public read rule of schema 12 now requires published.'];
		$this->assertSame(expected: $expected, actual: $this->messages['info']);
	}//end testADateOnlyPublicRuleGetsThePublishedCondition()

	/**
	 * A schema with no read rule, or one that is not a list, and an already tightened rule are not saved.
	 *
	 * @return void
	 */
	public function testSchemasThatNeedNothingAreNotSaved(): void {
		$tight  = ['group' => 'public', 'match' => ['status' => 'published', 'publicationDate' => ['$lte' => '$now']]];
		$mapper = $this->mapper(
			schemas: [
				$this->schema(slug: 'publication', authorization: ['update' => ['editors']]),
				$this->schema(slug: 'publication', authorization: ['read' => 'public']),
				$this->schema(slug: 'publication', authorization: ['read' => [$tight]]),
			]
		);
		$this->runTightener(mapperOrFailure: $mapper);

		$this->assertSame(expected: [], actual: $mapper->updated);
		$this->assertSame(expected: ['info' => [], 'warning' => []], actual: $this->messages);
	}//end testSchemasThatNeedNothingAreNotSaved()

	/**
	 * An unavailable schema mapper is reported and nothing is checked.
	 *
	 * @return void
	 */
	public function testAnUnavailableMapperIsReported(): void {
		$this->runTightener(mapperOrFailure: new \RuntimeException('mapper gone'));

		$expected = ['BackfillPublicationLifecycleState: schema mapper unavailable, read rule not checked: mapper gone'];
		$this->assertSame(expected: $expected, actual: $this->messages['warning']);
		$this->assertSame(expected: [], actual: $this->messages['info']);
	}//end testAnUnavailableMapperIsReported()

	/**
	 * A schema that cannot be saved is reported and the next one is still read.
	 *
	 * @return void
	 */
	public function testAFailedSaveIsReported(): void {
		$rule   = ['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now']]];
		$mapper = $this->mapper(
			schemas: [$this->schema(slug: 'publication', authorization: ['read' => [$rule]])],
			failure: new \RuntimeException('database locked')
		);
		$this->runTightener(mapperOrFailure: $mapper);

		$expected = ['BackfillPublicationLifecycleState: read rule of schema 12 not saved: database locked'];
		$this->assertSame(expected: $expected, actual: $this->messages['warning']);
		$this->assertSame(expected: [], actual: $this->messages['info']);
	}//end testAFailedSaveIsReported()
}//end class
