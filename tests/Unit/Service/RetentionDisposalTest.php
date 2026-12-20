<?php

/**
 * Scenario test: a disposal is a recorded human decision (RET-006).
 *
 * An archived publication past its retention term is disposed of by an
 * officer. The decision (who, when, the legal basis from retentionCategory and
 * the mandatory rationale) is saved on the publication through OpenRegister,
 * whose audit trail records every save, before the publication is removed; the
 * retention report then lists the disposal with that decision record.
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
 *
 * @spec openspec/specs/publication-retention-lifecycle/spec.md#requirement-archived-state-semantics-ret-006
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\RetentionService;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * OpenRegister's ObjectService as the disposal sees it: finds, saves and deletes, each call logged in order.
 */
class DisposalObjectService {

	/**
	 * The stored publications, by id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public array $objects = [];

	/**
	 * Every call, in order: ['save', data] or ['delete', uuid].
	 *
	 * @var array<int, array{0: string, 1: mixed}>
	 */
	public array $calls = [];

	/**
	 * Find a stored publication.
	 *
	 * @param string $id The id.
	 *
	 * @return array<string, mixed> The publication.
	 */
	public function find(string $id): array {
		return $this->objects[$id];
	}//end find()

	/**
	 * Save a publication; the saved state is what OpenRegister keeps.
	 *
	 * @param array<string, mixed> $object The publication.
	 * @param ObjectSaveOptions $options The save options.
	 * @param bool $_rbac Whether RBAC applies.
	 * @param bool $_multitenancy Whether multitenancy applies.
	 *
	 * @return array<string, mixed> The saved publication.
	 */
	public function saveObject(array $object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true, bool $_multitenancy = true): array {
		$this->calls[] = ['save', $object];
		$this->objects[(string)$object['id']] = $object;

		return $object;
	}//end saveObject()

	/**
	 * Delete a publication.
	 *
	 * @param ObjectDeletion $deletion The deletion.
	 * @param bool $_rbac Whether RBAC applies.
	 * @param bool $_multitenancy Whether multitenancy applies.
	 *
	 * @return bool Removed.
	 */
	public function deleteObject(ObjectDeletion $deletion, bool $_rbac = true, bool $_multitenancy = true): bool {
		$this->calls[] = ['delete', $deletion->uuid];

		return true;
	}//end deleteObject()

	/**
	 * Every stored publication, as the report reads them.
	 *
	 * @param array<string, mixed> $query The query.
	 * @param bool $_rbac Whether RBAC applies.
	 * @param bool $_multitenancy Whether multitenancy applies.
	 *
	 * @return array{results: array<int, array<string, mixed>>}
	 */
	public function searchObjectsPaginated(array $query, bool $_rbac = true, bool $_multitenancy = true): array {
		return ['results' => array_values($this->objects)];
	}//end searchObjectsPaginated()
}//end class

/**
 * @covers \OCA\OpenCatalogi\Service\RetentionService
 * @uses \OCA\OpenCatalogi\Service\RetentionRules
 * @uses \OCA\OpenCatalogi\Service\RetentionReport
 * @uses \OCA\OpenCatalogi\Service\RetentionRun
 * @uses \OCA\OpenCatalogi\Service\RetentionQueue
 * @uses \OCA\OpenCatalogi\Service\RetentionPolicyTable
 * @uses \OCA\OpenCatalogi\Service\RetentionHotspotHold
 * @uses \OCA\OpenCatalogi\Service\EdepotHandover
 * @uses \OCA\OpenCatalogi\Service\ReadsObjectProperties
 */
class RetentionDisposalTest extends TestCase {

	private DisposalObjectService $store;

	private RetentionService $service;

	protected function setUp(): void {
		$this->store = new DisposalObjectService();
		$this->store->objects['p-old'] = [
			'id' => 'p-old',
			'title' => 'Besluit Oostpolder 2014',
			'status' => 'archived',
			'publicationDate' => '2014-03-01T00:00:00+00:00',
			'retentionCategory' => 'besluit-selectielijst-1.1',
			'retentionTermMonths' => 120,
			'retentionExpiresAt' => '2024-03-01T00:00:00+00:00',
		];

		$keys = ['publication_register' => 'pub-reg', 'publication_schema' => 'pub-sch'];
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = '') => ($keys[$key] ?? $default)
		);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($this->store);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('archivaris');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$this->service = new RetentionService($config, $container, $session, $this->createMock(LoggerInterface::class));

	}//end setUp()

	/**
	 * The decision (who, when, basis, rationale) is saved through OpenRegister before the publication is removed.
	 *
	 * @return void
	 */
	public function testTheDisposalDecisionIsSavedBeforeThePublicationIsRemoved(): void {
		$before = time();
		$this->service->recordHumanDecision('p-old', 'dispose', 'Bewaartermijn verstreken, geen lopend beroep');

		$this->assertSame(['save', 'delete'], array_column($this->store->calls, 0));
		$this->assertSame('p-old', $this->store->calls[1][1]);

		$entry = $this->store->calls[0][1]['retentionDecisionLog'][0];
		$this->assertSame('dispose', $entry['decision']);
		$this->assertSame('archivaris', $entry['by']);
		$this->assertSame('besluit-selectielijst-1.1', $entry['basis']);
		$this->assertSame('Bewaartermijn verstreken, geen lopend beroep', $entry['note']);
		$this->assertGreaterThanOrEqual($before - 1, strtotime($entry['at']));
		$this->assertLessThanOrEqual(time() + 1, strtotime($entry['at']));

	}//end testTheDisposalDecisionIsSavedBeforeThePublicationIsRemoved()

	/**
	 * Without a rationale nothing is saved and nothing is removed.
	 *
	 * @return void
	 */
	public function testADisposalWithoutARationaleNeitherSavesNorRemoves(): void {
		try {
			$this->service->recordHumanDecision('p-old', 'dispose', '  ');
			$this->fail('A disposal without a rationale was accepted');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('rationale', $e->getMessage());
		}

		$this->assertSame([], $this->store->calls);

	}//end testADisposalWithoutARationaleNeitherSavesNorRemoves()

	/**
	 * The retention report lists the disposal with its decision record.
	 *
	 * @return void
	 */
	public function testTheRetentionReportListsTheDisposalWithItsDecisionRecord(): void {
		$this->service->recordHumanDecision('p-old', 'dispose', 'Bewaartermijn verstreken');

		$rows = $this->service->buildReport();

		$this->assertCount(1, $rows);
		$this->assertSame('p-old', $rows[0]['id']);
		$this->assertSame('dispose', $rows[0]['actionTaken']);
		$this->assertSame('archivaris', $rows[0]['decisionBy']);
		$this->assertSame('Bewaartermijn verstreken', $rows[0]['decisionNote']);
		$this->assertSame('besluit-selectielijst-1.1', $rows[0]['retentionCategory']);
		$this->assertNotSame('', $rows[0]['decisionAt']);

	}//end testTheRetentionReportListsTheDisposalWithItsDecisionRecord()
}//end class
