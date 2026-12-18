<?php

/**
 * DepublicationServiceTest
 *
 * A withdrawal freezes the publication with its internal reason, and a freeze
 * that fails leaves the withdrawal standing and says so (REQ-PWA-003).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\DepublicationService;
use OCA\OpenCatalogi\Service\Publication\NationalIndexService;
use OCA\OpenCatalogi\Service\Publication\PublicationFreezer;
use OCA\OpenRegister\Service\Object\ObjectStateRequest;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * @covers \OCA\OpenCatalogi\Service\Publication\DepublicationService
 * @covers \OCA\OpenCatalogi\Service\Publication\PublicationFreezer
 * @uses \OCA\OpenCatalogi\Service\Publication\FrozenRecord
 */
final class DepublicationServiceTest extends TestCase {

	/**
	 * The freeze calls the archive handler received.
	 *
	 * @var array<int, array{identifier: string, reason: ?string}>
	 */
	private array $freezes = [];

	/**
	 * A depublication service whose archive handler records each freeze, or throws.
	 *
	 * @param \Throwable|null $failure What the handler throws, null to freeze.
	 *
	 * @return DepublicationService The service.
	 */
	private function service(?\Throwable $failure = null): DepublicationService {
		$handler = new class($this->freezes, $failure) {
			/**
			 * Constructor.
			 *
			 * @param array<int, array<string, mixed>> $freezes The calls, by reference.
			 * @param \Throwable|null $failure What to throw.
			 */
			public function __construct(private array &$freezes, private readonly ?\Throwable $failure) {
			}

			/**
			 * Records the freeze, with ArchiveHandlerInterface::freeze()'s signature and answer.
			 *
			 * @param ObjectStateRequest $request The object and why.
			 * @param string|null $state The declaring state.
			 *
			 * @return array{uuid: string, frozen: array<string, mixed>} The marker.
			 */
			public function freeze(ObjectStateRequest $request, ?string $state = null): array {
				if ($this->failure !== null) {
					throw $this->failure;
				}

				$this->freezes[] = ['identifier' => $request->identifier, 'reason' => $request->reason];

				return ['uuid' => $request->identifier, 'frozen' => ['by' => 'editor', 'reason' => $request->reason]];
			}
		};

		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->with(PublicationFreezer::ARCHIVE_HANDLER)->willReturn($handler);

		$index = $this->getMockBuilder(className: NationalIndexService::class)
			->disableOriginalConstructor()
			->onlyMethods(['withdraw'])
			->getMock();
		$index->method('withdraw')->willReturn(['acknowledgedAt' => '2026-11-23T10:00:00+00:00', 'answer' => 'ok']);

		$logger = $this->createMock(originalClassName: LoggerInterface::class);

		return new DepublicationService(
			indexService: $index,
			logger: $logger,
			freezer: new PublicationFreezer(container: $container, logger: $logger)
		);
	}//end service()

	/**
	 * Withdrawing freezes the publication with the internal reason and reports it.
	 *
	 * @return void
	 */
	public function testWithdrawingFreezesThePublicationWithTheReason(): void {
		$depublication = $this->service()->depublish(
			publication: ['id' => 'pub-1'],
			reason: 'Verkeerde bijlage',
			depublishedBy: 'editor',
			channels: ['koop']
		);

		self::assertSame(expected: [['identifier' => 'pub-1', 'reason' => 'Verkeerde bijlage']], actual: $this->freezes);
		self::assertTrue(condition: $depublication['frozen']);
		self::assertArrayNotHasKey(key: 'frozenError', array: $depublication);
		self::assertSame(expected: 'Verkeerde bijlage', actual: $depublication['reason']);
		self::assertCount(expectedCount: 1, haystack: $depublication['withdrawals']);
	}//end testWithdrawingFreezesThePublicationWithTheReason()

	/**
	 * A freeze that throws keeps the withdrawal and answers frozen false with the error.
	 *
	 * @return void
	 */
	public function testAFailedFreezeKeepsTheWithdrawalAndSaysSo(): void {
		$depublication = $this->service(failure: new RuntimeException(message: 'No user logged in'))->depublish(
			publication: ['id' => 'pub-1'],
			reason: 'Verkeerde bijlage',
			depublishedBy: 'editor',
			channels: ['koop']
		);

		self::assertFalse(condition: $depublication['frozen']);
		self::assertSame(expected: 'No user logged in', actual: $depublication['frozenError']);
		self::assertSame(expected: 'pub-1', actual: $depublication['publication']);
		self::assertSame(expected: 'koop', actual: $depublication['withdrawals'][0]['channel']);
	}//end testAFailedFreezeKeepsTheWithdrawalAndSaysSo()

	/**
	 * One document coming down leaves the publication unfrozen and the depublication without the key.
	 *
	 * @return void
	 */
	public function testADocumentWithdrawalDoesNotFreezeThePublication(): void {
		$depublication = $this->service()->depublishDocument(
			publication: ['id' => 'pub-1'],
			reason: 'Naam niet weggelakt',
			depublishedBy: 'editor'
		);

		self::assertSame(expected: [], actual: $this->freezes);
		self::assertArrayNotHasKey(key: 'frozen', array: $depublication);
		self::assertSame(expected: [], actual: $depublication['withdrawals']);
		self::assertSame(expected: 'Naam niet weggelakt', actual: $depublication['reason']);
	}//end testADocumentWithdrawalDoesNotFreezeThePublication()

	/**
	 * Without a freezer, as on an instance whose container does not wire one, nothing is frozen and the key is absent.
	 *
	 * @return void
	 */
	public function testWithoutAFreezerNothingIsFrozen(): void {
		$index = $this->getMockBuilder(className: NationalIndexService::class)
			->disableOriginalConstructor()
			->onlyMethods(['withdraw'])
			->getMock();

		$depublication = (new DepublicationService(indexService: $index, logger: $this->createMock(originalClassName: LoggerInterface::class)))
			->depublish(publication: ['id' => 'pub-1'], reason: 'Verkeerde bijlage', depublishedBy: 'editor', channels: []);

		self::assertArrayNotHasKey(key: 'frozen', array: $depublication);
	}//end testWithoutAFreezerNothingIsFrozen()

	/**
	 * A frozen publication refuses a document write in the frozen words; one that is not frozen does not.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.3
	 */
	public function testADocumentWriteOnAFrozenPublicationIsRefused(): void {
		$service = $this->service();

		self::assertSame(
			expected: 'Cannot write to this object: it was frozen by editor on 2026-11-20T10:00:00+00:00. Unfreeze it before changing it.',
			actual: $service->documentWriteRefusal(publication: ['@self' => ['frozen' => ['by' => 'editor', 'at' => '2026-11-20T10:00:00+00:00']]])
		);
		self::assertNull(actual: $service->documentWriteRefusal(publication: ['id' => 'pub-1']));
	}//end testADocumentWriteOnAFrozenPublicationIsRefused()

	/**
	 * Without a reason nothing is frozen: the refusal comes first.
	 *
	 * @return void
	 */
	public function testNoReasonFreezesNothing(): void {
		try {
			$this->service()->depublish(publication: ['id' => 'pub-1'], reason: ' ', depublishedBy: 'editor', channels: []);
			self::fail(message: 'A depublication without a reason was accepted.');
		} catch (\DomainException) {
			self::assertSame(expected: [], actual: $this->freezes);
		}
	}//end testNoReasonFreezesNothing()

	/**
	 * Without a freezer, publishing again cannot lift the withdrawal's freeze and says why.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-a-withdrawn-publication-can-be-published-again-req-ppw-003
	 */
	public function testWithoutAFreezerTheWithdrawalFreezeIsNotLifted(): void {
		$index = $this->getMockBuilder(className: NationalIndexService::class)
			->disableOriginalConstructor()
			->onlyMethods(['withdraw'])
			->getMock();

		$answer = (new DepublicationService(indexService: $index, logger: $this->createMock(originalClassName: LoggerInterface::class)))
			->liftWithdrawalFreeze(publication: ['@self' => ['id' => 'pub-1', 'frozen' => ['at' => 'x']]], reason: 'Annex corrected');

		self::assertSame(
			expected: ['unfrozen' => false, 'unfrozenError' => 'No freezer is wired to lift the withdrawal\'s freeze.'],
			actual: $answer
		);
	}//end testWithoutAFreezerTheWithdrawalFreezeIsNotLifted()
}//end class
