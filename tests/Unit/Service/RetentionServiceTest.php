<?php

/**
 * Unit tests for RetentionService.
 *
 * Covers: expiry computation (RET-003), per-catalog default application without
 * overwriting officer choices (RET-004), warning-window configuration and the
 * daily evaluation pass per action (review/depublish/archive) with idempotency
 * (RET-005), human-decision recording with mandatory rationale (RET-007), and
 * the CSV report rendering with UTF-8 BOM (RET-009).
 *
 * The OpenRegister ObjectService is consumed (ADR-022) and faked here via a
 * duck-typed double, so the suite stays offline and deterministic.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\RetentionService;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Duck-typed fake of the consumed OpenRegister ObjectService.
 */
class FakeObjectService {

	/** @var array<int, array<string, mixed>> */
	public array $objects = [];

	/** @var array<int, array<string, mixed>> */
	public array $saved = [];

	public function searchObjectsPaginated(array $query, bool $_rbac = true, bool $_multitenancy = true): array {
		return ['results' => $this->objects, 'facets' => []];
	}//end searchObjectsPaginated()

	/**
	 * The subjects find() answers, by id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public array $themes = [];

	/**
	 * The ids whose read fails.
	 *
	 * @var array<int, string>
	 */
	public array $unreadable = [];

	/**
	 * OpenRegister's ObjectService::find(): a subject, a stored object, or a bare id; a failing id throws.
	 *
	 * @param string $id The id.
	 * @param mixed $options The find options.
	 * @param bool $_rbac Whether RBAC applies.
	 * @param bool $_multitenancy Whether multitenancy applies.
	 *
	 * @return array<string, mixed> The object.
	 */
	public function find(string $id, mixed $options = null, bool $_rbac = true, bool $_multitenancy = true) {
		if (in_array($id, $this->unreadable, true) === true) {
			throw new \RuntimeException('theme store down');
		}

		if (isset($this->themes[$id]) === true) {
			return $this->themes[$id];
		}

		foreach ($this->objects as $object) {
			if ((string)($object['id'] ?? '') === $id) {
				return $object;
			}
		}

		return ['id' => $id];
	}//end find()

	public function saveObject(array $object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true, bool $_multitenancy = true) {
		$extend = $options->extend ?? [];
		$register = $options->target->register;
		$schema = $options->target->schema;
		$uuid = $options->uuid;
		$this->saved[] = $object;
		return $object;
	}//end saveObject()
}//end class

/**
 * @covers \OCA\OpenCatalogi\Service\RetentionService
 * @uses \OCA\OpenCatalogi\Service\RetentionRules
 * @uses \OCA\OpenCatalogi\Service\RetentionQueue
 * @uses \OCA\OpenCatalogi\Service\ReadsObjectProperties
 * @uses \OCA\OpenCatalogi\Service\BomCsv
 * @uses \OCA\OpenCatalogi\Service\RetentionReport
 * @uses \OCA\OpenCatalogi\Service\RetentionPolicyTable
 * @uses \OCA\OpenCatalogi\Service\RetentionRun
 * @uses \OCA\OpenCatalogi\Service\EdepotHandover
 * @uses \OCA\OpenCatalogi\Service\RetentionHotspotHold
 * @uses   \OCA\OpenCatalogi\Service\PublicationDates
 */
class RetentionServiceTest extends TestCase {

	private IAppConfig|MockObject $config;

	private ContainerInterface|MockObject $container;

	private IUserSession|MockObject $userSession;

	private LoggerInterface|MockObject $logger;

	private FakeObjectService $fake;

	private RetentionService $service;

	/** @var array<string, string> */
	private array $store = [];

	protected function setUp(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->fake = new FakeObjectService();

		$this->store = [
			'publication_register' => 'pub-reg',
			'publication_schema' => 'pub-sch',
		];

		$this->config->method('getValueString')
			->willReturnCallback(
				fn (string $app, string $key, string $default = '') => ($this->store[$key] ?? $default)
			);
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value): void {
					$this->store[$key] = $value;
				}
			);

		// Per-class resolution: the duck-typed ObjectService fake for OR's
		// ObjectService, the REAL shared DMN evaluator (sibling checkout, or
		// its signature-identical CI stub) for the decision-table seam.
		$this->container->method('get')->willReturnCallback(
			fn (string $class): object => match ($class) {
				'OCA\OpenRegister\Service\Dmn\DecisionTableEvaluator' => new \OCA\OpenRegister\Service\Dmn\DecisionTableEvaluator(),
				default => $this->fake,
			}
		);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('officer1');
		$this->userSession->method('getUser')->willReturn($user);

		$this->service = new RetentionService(
			$this->config,
			$this->container,
			$this->userSession,
			$this->logger
		);

	}//end setUp()

	public function testComputeExpiryAddsTerm(): void {
		$this->assertSame(
			'2027-06-11',
			substr((string)$this->service->computeExpiry('2026-06-11T00:00:00+00:00', 12), 0, 10)
		);
		$this->assertNull($this->service->computeExpiry(null, 12));
		$this->assertNull($this->service->computeExpiry('2026-06-11', 0));

	}//end testComputeExpiryAddsTerm()

	public function testWarningWindowDefaultsTo30(): void {
		$this->assertSame(30, $this->service->getWarningWindowDays());

	}//end testWarningWindowDefaultsTo30()

	public function testApplyDefaultsFillsEmptyButNeverOverwrites(): void {
		$this->store['retention_defaults'] = json_encode(
			[
				'vergunningen' => [
					'vergunningen' => ['termMonths' => 12, 'action' => 'depublish'],
				],
			]
		);

		// Empty retention fields -> default applied + expiry computed.
		$applied = $this->service->applyDefaults(
			['publicationDate' => '2026-06-11T00:00:00+00:00', 'retentionCategory' => 'vergunningen'],
			'vergunningen'
		);
		$this->assertSame(12, $applied['retentionTermMonths']);
		$this->assertSame('depublish', $applied['retentionAction']);
		$this->assertSame('2027-06-11', substr((string)$applied['retentionExpiresAt'], 0, 10));

		// Officer's value preserved.
		$kept = $this->service->applyDefaults(
			['publicationDate' => '2026-06-11T00:00:00+00:00', 'retentionCategory' => 'vergunningen', 'retentionTermMonths' => 60],
			'vergunningen'
		);
		$this->assertSame(60, $kept['retentionTermMonths']);

	}//end testApplyDefaultsFillsEmptyButNeverOverwrites()

	public function testApplyDefaultsResolvesSpecificCategoryThroughEvaluator(): void {
		$this->store['retention_defaults'] = json_encode(
			[
				'vergunningen' => [
					'vergunningen' => ['termMonths' => 12, 'action' => 'depublish'],
					'beschikkingen' => ['termMonths' => 24, 'action' => 'archive'],
					'_fallback' => ['termMonths' => 6, 'action' => 'review'],
				],
			]
		);

		// The specific category row wins over the trailing `-` fallback (FIRST).
		$applied = $this->service->applyDefaults(
			['publicationDate' => '2026-06-11T00:00:00+00:00', 'retentionCategory' => 'beschikkingen'],
			'vergunningen'
		);
		$this->assertSame(24, $applied['retentionTermMonths']);
		$this->assertSame('archive', $applied['retentionAction']);

		// An unconfigured category falls through to the `_fallback` row.
		$fellBack = $this->service->applyDefaults(
			['publicationDate' => '2026-06-11T00:00:00+00:00', 'retentionCategory' => 'onbekend'],
			'vergunningen'
		);
		$this->assertSame(6, $fellBack['retentionTermMonths']);
		$this->assertSame('review', $fellBack['retentionAction']);

		// An empty category also lands on the fallback, as before.
		$empty = $this->service->applyDefaults(
			['publicationDate' => '2026-06-11T00:00:00+00:00'],
			'vergunningen'
		);
		$this->assertSame(6, $empty['retentionTermMonths']);

	}//end testApplyDefaultsResolvesSpecificCategoryThroughEvaluator()

	public function testApplyDefaultsWithoutMatchingRuleLeavesPublicationUnchanged(): void {
		$this->store['retention_defaults'] = json_encode(
			[
				'vergunningen' => [
					'vergunningen' => ['termMonths' => 12, 'action' => 'depublish'],
				],
			]
		);

		// No row for the category, no `_fallback`: the evaluator's
		// no_rule_matched maps to "return unchanged", never an error.
		$publication = ['publicationDate' => '2026-06-11T00:00:00+00:00', 'retentionCategory' => 'onbekend'];
		$this->assertSame($publication, $this->service->applyDefaults($publication, 'vergunningen'));

	}//end testApplyDefaultsWithoutMatchingRuleLeavesPublicationUnchanged()

	/**
	 * A category whose name holds a double quote is escaped into its rule's
	 * cell and unescaped by the evaluator, so it still matches exactly and
	 * does not fall through to `_fallback` (retention-defaults-on-shared-decision-tables 3.5).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-retention-defaults-on-shared-decision-tables/tasks.md
	 */
	public function testACategoryWithADoubleQuoteStillMatchesThroughTheEvaluator(): void {
		$this->store['retention_defaults'] = json_encode(
			[
				'vergunningen' => [
					'zeg "nee"' => ['termMonths' => 18, 'action' => 'archive'],
					'x", "y' => ['termMonths' => 30, 'action' => 'archive'],
					'_fallback' => ['termMonths' => 6, 'action' => 'review'],
				],
			]
		);

		$applied = $this->service->applyDefaults(
			['publicationDate' => '2026-06-11T00:00:00+00:00', 'retentionCategory' => 'zeg "nee"'],
			'vergunningen'
		);
		$this->assertSame(18, $applied['retentionTermMonths']);
		$this->assertSame('archive', $applied['retentionAction']);

		// The same words without the quotes are another category.
		$other = $this->service->applyDefaults(
			['publicationDate' => '2026-06-11T00:00:00+00:00', 'retentionCategory' => 'zeg nee'],
			'vergunningen'
		);
		$this->assertSame(6, $other['retentionTermMonths']);

		// A quote cannot turn a category into a list of categories: `x", "y`
		// matches only itself, and `x` falls through to the fallback.
		$exact = $this->service->applyDefaults(
			['publicationDate' => '2026-06-11T00:00:00+00:00', 'retentionCategory' => 'x", "y'],
			'vergunningen'
		);
		$this->assertSame(30, $exact['retentionTermMonths']);
		$partial = $this->service->applyDefaults(
			['publicationDate' => '2026-06-11T00:00:00+00:00', 'retentionCategory' => 'x'],
			'vergunningen'
		);
		$this->assertSame(6, $partial['retentionTermMonths']);

	}//end testACategoryWithADoubleQuoteStillMatchesThroughTheEvaluator()

	public function testApplyDefaultsMatchesACategoryContainingAQuote(): void {
		$this->store['retention_defaults'] = json_encode(
			[
				'vergunningen' => [
					'zeg "nee"' => ['termMonths' => 3, 'action' => 'review'],
				],
			]
		);

		$applied = $this->service->applyDefaults(
			['publicationDate' => '2026-06-11T00:00:00+00:00', 'retentionCategory' => 'zeg "nee"'],
			'vergunningen'
		);
		$this->assertSame(3, $applied['retentionTermMonths']);

	}//end testApplyDefaultsMatchesACategoryContainingAQuote()

	public function testApplyDefaultsLogsWhenEvaluatorUnavailable(): void {
		// A container that refuses the evaluator: the guard logs and the
		// publication comes back unchanged — no app-local fallback matcher.
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $class): object {
				if ($class === 'OCA\OpenRegister\Service\Dmn\DecisionTableEvaluator') {
					throw new \RuntimeException('not installed');
				}

				return $this->fake;
			}
		);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('warning')
			->with($this->stringContains('DecisionTableEvaluator unavailable'));

		$service = new RetentionService($this->config, $container, $this->userSession, $logger);

		$this->store['retention_defaults'] = json_encode(
			['vergunningen' => ['_fallback' => ['termMonths' => 12, 'action' => 'depublish']]]
		);

		$publication = ['publicationDate' => '2026-06-11T00:00:00+00:00', 'retentionCategory' => 'vergunningen'];
		$this->assertSame($publication, $service->applyDefaults($publication, 'vergunningen'));

	}//end testApplyDefaultsLogsWhenEvaluatorUnavailable()

	public function testSetDefaultsRejectsInvalidAction(): void {
		$this->expectException(\RuntimeException::class);
		$this->service->setRetentionDefaults(['cat' => ['x' => ['action' => 'nope']]]);

	}//end testSetDefaultsRejectsInvalidAction()

	/**
	 * Seed config + a catalog object so applyDefaultsAtPublication can match a
	 * publication (register 11 / schema 12) to catalog "vergunningen".
	 *
	 * @return void
	 */
	private function seedPublicationTimeDefaults(): void {
		$this->store['publication_register'] = '11';
		$this->store['publication_schema'] = '12';
		$this->store['catalog_register'] = '1';
		$this->store['catalog_schema'] = '2';
		$this->store['retention_defaults'] = json_encode(
			[
				'vergunningen' => [
					'_fallback' => ['termMonths' => 12, 'action' => 'depublish'],
				],
			]
		);
		$this->fake->objects = [
			['id' => 'cat-1', 'slug' => 'vergunningen', 'registers' => [11], 'schemas' => [12]],
		];

	}//end seedPublicationTimeDefaults()

	public function testApplyDefaultsAtPublicationStampsANewlyPublishedObject(): void {
		$this->seedPublicationTimeDefaults();

		$saved = $this->service->applyDefaultsAtPublication(
			[
				'@self' => ['uuid' => 'pub-1', 'register' => '11', 'schema' => '12'],
				'title' => 'Kapvergunning',
				'publicationDate' => '2026-06-11T00:00:00+00:00',
			]
		);

		$this->assertNotNull($saved);
		$this->assertSame(12, $saved['retentionTermMonths']);
		$this->assertSame('depublish', $saved['retentionAction']);
		$this->assertSame('2027-06-11', substr((string)$saved['retentionExpiresAt'], 0, 10));
		$this->assertCount(1, $this->fake->saved);
		$this->assertSame('pub-1', $this->fake->saved[0]['id']);

	}//end testApplyDefaultsAtPublicationStampsANewlyPublishedObject()

	public function testApplyDefaultsAtPublicationPreservesOfficerValues(): void {
		$this->seedPublicationTimeDefaults();

		$saved = $this->service->applyDefaultsAtPublication(
			[
				'@self' => ['uuid' => 'pub-2', 'register' => '11', 'schema' => '12'],
				'publicationDate' => '2026-06-11T00:00:00+00:00',
				'retentionTermMonths' => 60,
			]
		);

		// The officer's 60 wins over the 12-month default (RET-004).
		$this->assertNotNull($saved);
		$this->assertSame(60, $saved['retentionTermMonths']);
		$this->assertSame('2031-06-11', substr((string)$saved['retentionExpiresAt'], 0, 10));

	}//end testApplyDefaultsAtPublicationPreservesOfficerValues()

	public function testApplyDefaultsAtPublicationIsIdempotentOnRepublish(): void {
		$this->seedPublicationTimeDefaults();

		$first = $this->service->applyDefaultsAtPublication(
			[
				'@self' => ['uuid' => 'pub-3', 'register' => '11', 'schema' => '12'],
				'publicationDate' => '2026-06-11T00:00:00+00:00',
			]
		);
		$this->assertNotNull($first);
		$this->assertCount(1, $this->fake->saved);

		// Re-publishing the already-stamped object changes nothing and saves nothing.
		$second = $this->service->applyDefaultsAtPublication(
			array_merge($first, ['@self' => ['uuid' => 'pub-3', 'register' => '11', 'schema' => '12']])
		);
		$this->assertNull($second);
		$this->assertCount(1, $this->fake->saved);

	}//end testApplyDefaultsAtPublicationIsIdempotentOnRepublish()

	public function testApplyDefaultsAtPublicationIgnoresOtherObjects(): void {
		$this->seedPublicationTimeDefaults();

		// Wrong register/schema: not a publication, never touched.
		$other = $this->service->applyDefaultsAtPublication(
			[
				'@self' => ['uuid' => 'x-1', 'register' => '99', 'schema' => '98'],
				'publicationDate' => '2026-06-11T00:00:00+00:00',
			]
		);
		$this->assertNull($other);

		// Publication without a publicationDate: not published yet, never touched.
		$draft = $this->service->applyDefaultsAtPublication(
			['@self' => ['uuid' => 'pub-4', 'register' => '11', 'schema' => '12'], 'title' => 'Draft']
		);
		$this->assertNull($draft);
		$this->assertCount(0, $this->fake->saved);

	}//end testApplyDefaultsAtPublicationIgnoresOtherObjects()

	public function testEvaluateDepublishesExpiredAndRecordsDecision(): void {
		$this->fake->objects = [
			[
				'id' => 'p1',
				'title' => 'Expired permit',
				'publicationDate' => '2025-01-01T00:00:00+00:00',
				'retentionExpiresAt' => '2025-06-01T00:00:00+00:00',
				'retentionAction' => 'depublish',
			],
		];

		$counts = $this->service->evaluate();

		$this->assertSame(1, $counts['depublished']);
		$this->assertCount(1, $this->fake->saved);
		$saved = $this->fake->saved[0];
		$this->assertArrayHasKey('depublicationDate', $saved);
		$this->assertArrayHasKey('retentionDecisionLog', $saved);
		$this->assertSame('auto-depublish', $saved['retentionDecisionLog'][0]['decision']);
		$this->assertSame('officer1', $saved['retentionDecisionLog'][0]['by']);

	}//end testEvaluateDepublishesExpiredAndRecordsDecision()

	public function testEvaluateArchivesExpiredViaLifecycle(): void {
		$this->fake->objects = [
			[
				'id' => 'p2',
				'publicationDate' => '2024-01-01T00:00:00+00:00',
				'retentionExpiresAt' => '2025-01-01T00:00:00+00:00',
				'retentionAction' => 'archive',
			],
		];

		$counts = $this->service->evaluate();
		$this->assertSame(1, $counts['archived']);
		$this->assertSame('archived', $this->fake->saved[0]['status']);
		$this->assertArrayHasKey('depublicationDate', $this->fake->saved[0]);

	}//end testEvaluateArchivesExpiredViaLifecycle()

	public function testEvaluateReviewActionNeverChangesVisibility(): void {
		$this->fake->objects = [
			[
				'id' => 'p3',
				'publicationDate' => '2024-01-01T00:00:00+00:00',
				'retentionExpiresAt' => '2025-01-01T00:00:00+00:00',
				'retentionAction' => 'review',
			],
		];

		$counts = $this->service->evaluate();
		$this->assertSame(1, $counts['reviewRequired']);
		// Only the idempotency stamp is written — no depublish/archive.
		$this->assertArrayNotHasKey('depublicationDate', $this->fake->saved[0]);
		$this->assertArrayNotHasKey('status', $this->fake->saved[0]);

	}//end testEvaluateReviewActionNeverChangesVisibility()

	/**
	 * A dry run plans every action the daily job would take, and saves nothing (REQ-IMC-002).
	 *
	 * @spec openspec/changes/archive/2026-11-20-integration-maintenance-commands/specs/maintenance-commands/spec.md
	 */
	public function testEvaluateDryRunPlansWithoutSaving(): void {
		$soon = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->format(\DateTimeInterface::ATOM);
		$this->fake->objects = [
			['id' => 'd1', 'title' => 'Permit', 'retentionExpiresAt' => '2025-01-01T00:00:00+00:00', 'retentionAction' => 'depublish'],
			['id' => 'd2', 'title' => 'Decision', 'retentionExpiresAt' => '2025-01-01T00:00:00+00:00', 'retentionAction' => 'archive'],
			['id' => 'd3', 'title' => 'Letter', 'retentionExpiresAt' => '2025-01-01T00:00:00+00:00', 'retentionAction' => 'review'],
			['id' => 'd4', 'title' => 'Report', 'retentionExpiresAt' => $soon, 'retentionAction' => 'archive'],
			['id' => 'd5', 'title' => 'No expiry'],
		];

		$result = $this->service->evaluate(dryRun: true);

		$this->assertSame([], $this->fake->saved, 'a dry run saves nothing');
		$this->assertSame(
			[
				'expiringSoon' => 1,
				'reviewRequired' => 1,
				'depublished' => 1,
				'archived' => 1,
				'planned' => [
					['id' => 'd1', 'title' => 'Permit', 'action' => 'depublished'],
					['id' => 'd2', 'title' => 'Decision', 'action' => 'archived'],
					['id' => 'd3', 'title' => 'Letter', 'action' => 'reviewRequired'],
					['id' => 'd4', 'title' => 'Report', 'action' => 'expiringSoon'],
				],
			],
			$result
		);

		// The same publications, applied, give the same counts and do save.
		$applied = $this->service->evaluate();
		$this->assertArrayNotHasKey('planned', $applied);
		$this->assertSame([1, 1, 1, 1], [$applied['expiringSoon'], $applied['reviewRequired'], $applied['depublished'], $applied['archived']]);
		$this->assertCount(4, $this->fake->saved);

	}//end testEvaluateDryRunPlansWithoutSaving()

	public function testEvaluateIsIdempotentForToday(): void {
		$today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
		$this->fake->objects = [
			[
				'id' => 'p4',
				'publicationDate' => '2024-01-01T00:00:00+00:00',
				'retentionExpiresAt' => '2025-01-01T00:00:00+00:00',
				'retentionAction' => 'depublish',
				'retentionLastEvaluatedAt' => $today,
			],
		];

		$counts = $this->service->evaluate();
		$this->assertSame(0, $counts['depublished']);
		$this->assertCount(0, $this->fake->saved);

	}//end testEvaluateIsIdempotentForToday()

	/**
	 * A publication under an archive hotspot is not depublished, and nothing is written to it (REQ-THA-003).
	 *
	 * @spec openspec/changes/archive/2026-11-25-theme-archive-hotspot/tasks.md#task-3.1
	 *
	 * @return void
	 */
	public function testAPublicationUnderAHotspotIsNotDepublished(): void {
		$this->fake->themes = [
			'theme-gewoon' => ['id' => 'theme-gewoon', 'title' => 'Parkeren'],
			'theme-hot' => ['id' => 'theme-hot', 'title' => 'Herindeling gemeente', 'archiveHotspot' => true],
		];
		$this->fake->objects = [
			[
				'id' => 'p9',
				'title' => 'Besluit herindeling',
				'retentionExpiresAt' => '2025-06-01T00:00:00+00:00',
				'retentionAction' => 'depublish',
				'themes' => ['theme-gewoon', 'theme-hot'],
			],
		];

		$planned = $this->service->evaluate(dryRun: true);
		$this->assertSame(
			expected: [['id' => 'p9', 'title' => 'Besluit herindeling', 'action' => 'heldByHotspot', 'subject' => 'Herindeling gemeente']],
			actual: $planned['planned']
		);

		$counts = $this->service->evaluate();
		$this->assertSame(expected: 1, actual: $counts['heldByHotspot']);
		$this->assertSame(expected: 0, actual: $counts['depublished']);
		$this->assertSame(expected: [], actual: $this->fake->saved);
	}//end testAPublicationUnderAHotspotIsNotDepublished()

	/**
	 * A publication whose subject cannot be read is held, not archived (REQ-THA-003).
	 *
	 * @spec openspec/changes/archive/2026-11-25-theme-archive-hotspot/tasks.md#task-3.1
	 *
	 * @return void
	 */
	public function testUnresolvableThemesHoldThePublication(): void {
		$this->fake->unreadable = ['theme-weg'];
		$this->fake->objects = [
			['id' => 'p10', 'retentionExpiresAt' => '2025-01-01T00:00:00+00:00', 'retentionAction' => 'archive', 'themes' => [['id' => 'theme-weg']]],
		];

		$counts = $this->service->evaluate();

		$this->assertSame(expected: 1, actual: $counts['heldUnresolved']);
		$this->assertSame(expected: 0, actual: $counts['archived']);
		$this->assertSame(expected: [], actual: $this->fake->saved);
	}//end testUnresolvableThemesHoldThePublication()

	/**
	 * The report says a publication under a hotspot is kept permanently, naming the subject (REQ-THA-003).
	 *
	 * @spec openspec/changes/archive/2026-11-25-theme-archive-hotspot/tasks.md#task-3.1
	 *
	 * @return void
	 */
	public function testTheReportNamesTheHotspot(): void {
		$this->fake->themes = ['theme-hot' => ['id' => 'theme-hot', 'title' => 'Herindeling gemeente', 'archiveHotspot' => true]];
		$this->fake->objects = [
			['id' => 'p11', 'title' => 'Besluit herindeling', 'themes' => ['theme-hot']],
			['id' => 'p12', 'title' => 'Besluit parkeren'],
		];

		$rows = $this->service->buildReport();

		$this->assertSame(expected: 'Kept permanently: archive hotspot Herindeling gemeente', actual: $rows[0]['actionTaken']);
		$this->assertSame(expected: 'pending', actual: $rows[1]['actionTaken']);
	}//end testTheReportNamesTheHotspot()

	/**
	 * When OpenRegister is gone by the time a row is enriched, the row is kept without a hotspot note.
	 *
	 * @return void
	 */
	public function testTheReportKeepsARowWhenTheObjectServiceIsGoneForTheHotspot(): void {
		$this->fake->themes = ['theme-hot' => ['id' => 'theme-hot', 'title' => 'Herindeling gemeente', 'archiveHotspot' => true]];
		$this->fake->objects = [
			['id' => 'p11', 'title' => 'Besluit herindeling', 'themes' => ['theme-hot']],
		];

		$service = $this->getMockBuilder(RetentionService::class)
			->setConstructorArgs([$this->config, $this->container, $this->userSession, $this->logger])
			->onlyMethods(['getObjectService'])
			->getMock();
		$service->expects($this->exactly(2))->method('getObjectService')->willReturnOnConsecutiveCalls($this->fake, null);

		$rows = $service->buildReport();

		$this->assertCount(expectedCount: 1, haystack: $rows);
		$this->assertSame(expected: 'pending', actual: $rows[0]['actionTaken']);
	}//end testTheReportKeepsARowWhenTheObjectServiceIsGoneForTheHotspot()

	public function testTheQueueSummaryCountsExpiringSoonAndReviewRequired(): void {
		$soon = gmdate('c', strtotime('+10 days'));
		$past = gmdate('c', strtotime('-2 days'));
		foreach (range(1, 5) as $i) {
			$this->fake->objects[] = ['id' => 'soon' . $i, 'retentionExpiresAt' => $soon, 'retentionAction' => 'depublish'];
		}

		foreach (range(1, 2) as $i) {
			$this->fake->objects[] = ['id' => 'review' . $i, 'retentionExpiresAt' => $past, 'retentionAction' => 'review'];
		}

		$this->assertSame(['expiringSoon' => 5, 'reviewRequired' => 2, 'archived' => 0], $this->service->getQueueSummary());
	}//end testTheQueueSummaryCountsExpiringSoonAndReviewRequired()

	public function testAnExtensionMovesTheTermPastTheWarningWindowAndLogsTheDecision(): void {
		$queue = new \OCA\OpenCatalogi\Service\RetentionQueue(now: new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$soon = gmdate('c', strtotime('+10 days'));
		$this->fake->objects = [['id' => 'p7', 'retentionExpiresAt' => $soon, 'retentionAction' => 'review']];
		$this->assertSame('expiringSoon', $queue->bucket(data: $this->fake->objects[0]));

		$result = $this->service->recordHumanDecision('p7', 'extend', 'Beroep loopt nog', 12);

		$this->assertSame('Beroep loopt nog', $result['retentionNote']);
		$this->assertGreaterThan(strtotime('+300 days'), strtotime((string)$result['retentionExpiresAt']));
		$this->assertSame('extend', $result['retentionDecisionLog'][0]['decision']);
		$this->assertSame('officer1', $result['retentionDecisionLog'][0]['by']);
		$this->assertSame('Beroep loopt nog', $result['retentionDecisionLog'][0]['note']);
		$this->assertNotSame('', $result['retentionDecisionLog'][0]['at']);
		$this->assertGreaterThan(strtotime('+' . $this->service->getWarningWindowDays() . ' days'), strtotime((string)$result['retentionExpiresAt']));
	}//end testAnExtensionMovesTheTermPastTheWarningWindowAndLogsTheDecision()

	public function testRecordHumanDecisionRequiresRationale(): void {
		$this->expectException(\RuntimeException::class);
		$this->service->recordHumanDecision('p1', 'extend', '   ', 12);

	}//end testRecordHumanDecisionRequiresRationale()

	public function testRecordHumanDecisionExtendMovesExpiry(): void {
		$this->fake->objects = [
			['id' => 'p5', 'retentionExpiresAt' => '2026-01-01T00:00:00+00:00'],
		];

		$result = $this->service->recordHumanDecision('p5', 'extend', 'legal hold', 12);
		$this->assertSame('2027-01-01', substr((string)$result['retentionExpiresAt'], 0, 10));
		$this->assertSame('legal hold', $result['retentionNote']);
		$this->assertSame('extend', $result['retentionDecisionLog'][0]['decision']);

	}//end testRecordHumanDecisionExtendMovesExpiry()

	public function testRenderReportCsvHasBomAndHeaders(): void {
		$csv = $this->service->renderReportCsv(
			[
				['id' => 'p1', 'title' => 'A', 'status' => 'archived', 'actionTaken' => 'auto-archive'],
			]
		);
		$this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
		$this->assertStringContainsString('retentionExpiresAt', $csv);
		$this->assertStringContainsString('auto-archive', $csv);

	}//end testRenderReportCsvHasBomAndHeaders()
}//end class
