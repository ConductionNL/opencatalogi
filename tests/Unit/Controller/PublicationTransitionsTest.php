<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\DepublicationServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenCatalogi\Controller\PublicationFiles;
use OCA\OpenCatalogi\Controller\PublicationTransitions;
use OCA\OpenCatalogi\Controller\RegisterAccess;
use OCA\OpenCatalogi\Service\Publication\CompletenessSweepService;
use OCA\OpenCatalogi\Service\RetentionHotspotHold;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Unit tests for the publication transitions a controller hands to the services.
 *
 * @covers \OCA\OpenCatalogi\Controller\PublicationTransitions
 */
class PublicationTransitionsTest extends TestCase {

	/**
	 * @var PublicationStateServiceInterface&MockObject
	 */
	private $states;

	/**
	 * @var DepublicationServiceInterface&MockObject
	 */
	private $depublisher;

	/**
	 * @var ContainerInterface&MockObject
	 */
	private $container;

	/**
	 * @var RegisterAccess&MockObject
	 */
	private $registers;

	/**
	 * Build the transitions over mocked collaborators.
	 *
	 * @return PublicationTransitions
	 */
	private function transitions(): PublicationTransitions {
		$this->states = $this->createMock(PublicationStateServiceInterface::class);
		$this->depublisher = $this->createMock(DepublicationServiceInterface::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->registers = $this->createMock(RegisterAccess::class);

		return new PublicationTransitions($this->states, $this->depublisher, $this->container, $this->registers);
	}

	/**
	 * A withdrawal is handed to the depublisher with its reason, author and channels.
	 *
	 * @return void
	 */
	public function testDepublishForwardsTheWithdrawal(): void {
		$transitions = $this->transitions();
		$this->depublisher->expects($this->once())->method('depublish')
			->with(['id' => 'p1'], 'obsolete', 'alice', ['web'])
			->willReturn(['depublished' => true]);

		$result = $transitions->depublish(
			['publication' => ['id' => 'p1'], 'reason' => 'obsolete', 'depublishedBy' => 'alice', 'channels' => ['web']]
		);

		$this->assertSame(['depublished' => true], $result);
	}

	/**
	 * A document withdrawal carries no channels.
	 *
	 * @return void
	 */
	public function testDepublishDocumentForwardsTheWithdrawal(): void {
		$transitions = $this->transitions();
		$this->depublisher->expects($this->once())->method('depublishDocument')
			->with(['id' => 'p1'], 'wrong file', 'bob')
			->willReturn(['document' => 'withdrawn']);

		$result = $transitions->depublishDocument(
			['publication' => ['id' => 'p1'], 'reason' => 'wrong file', 'depublishedBy' => 'bob']
		);

		$this->assertSame(['document' => 'withdrawn'], $result);
	}

	/**
	 * Completeness is skipped when the sweep service is not available.
	 *
	 * @return void
	 */
	public function testReevaluateCompletenessIsSkippedWithoutTheSweepService(): void {
		$transitions = $this->transitions();
		$this->container->method('has')->with(CompletenessSweepService::class)->willReturn(false);
		$this->container->expects($this->never())->method('get');

		$this->assertSame('skipped', $transitions->reevaluateCompleteness('p1'));
	}

	/**
	 * Without a hotspot hold in the container there is no archive hotspot.
	 *
	 * @return void
	 */
	public function testArchiveHotspotIsNullWhenTheHoldCannotBeResolved(): void {
		$transitions = $this->transitions();
		$this->container->method('get')->willThrowException(new \RuntimeException('no such service'));

		$this->assertNull($transitions->archiveHotspotOf(['id' => 'p1']));
	}

	/**
	 * A hotspot hold names the subject that holds the publication back.
	 *
	 * @return void
	 */
	public function testArchiveHotspotNamesTheHoldingSubject(): void {
		$transitions = $this->transitions();
		$objects = new \stdClass();
		$hold = $this->createMock(RetentionHotspotHold::class);
		$hold->expects($this->once())->method('holdOf')->with($objects, ['id' => 'p1'])
			->willReturn(['outcome' => RetentionHotspotHold::BY_HOTSPOT, 'subject' => 'Hotspot A']);
		$this->container->method('get')->with(RetentionHotspotHold::class)->willReturn($hold);
		$this->registers->method('getObjectService')->willReturn($objects);

		$this->assertSame('Hotspot A', $transitions->archiveHotspotOf(['id' => 'p1']));
	}

	/**
	 * Any other outcome of the hold is no hotspot.
	 *
	 * @return void
	 */
	public function testArchiveHotspotIsNullForAnotherOutcome(): void {
		$transitions = $this->transitions();
		$hold = $this->createMock(RetentionHotspotHold::class);
		$hold->method('holdOf')->willReturn(['outcome' => 'free', 'subject' => 'ignored']);
		$this->container->method('get')->willReturn($hold);
		$this->registers->method('getObjectService')->willReturn(new \stdClass());

		$this->assertNull($transitions->archiveHotspotOf(['id' => 'p1']));
	}

	/**
	 * With the sweep service present, its answer for the publication is returned.
	 *
	 * @return void
	 */
	public function testReevaluateCompletenessAsksTheSweepService(): void {
		$transitions = $this->transitions();
		$sweep = $this->createMock(CompletenessSweepService::class);
		$sweep->expects($this->once())->method('reevaluate')->with('p1')->willReturn('complete');
		$this->container->method('has')->willReturn(true);
		$this->container->method('get')->with(CompletenessSweepService::class)->willReturn($sweep);

		$this->assertSame('complete', $transitions->reevaluateCompleteness('p1'));
	}

	/**
	 * The collaborators and the files helper are handed back as given.
	 *
	 * @return void
	 */
	public function testAccessorsReturnTheCollaborators(): void {
		$transitions = $this->transitions();

		$this->assertSame($this->states, $transitions->states());
		$this->assertSame($this->depublisher, $transitions->depublisher());
		$this->assertInstanceOf(PublicationFiles::class, $transitions->files());
		$this->assertSame('withdrawn-reason:', PublicationTransitions::WITHDRAWN_REASON_LABEL);
		$this->assertSame('withdrawn-by:', PublicationTransitions::WITHDRAWN_BY_LABEL);
		$this->assertSame(RetentionHotspotHold::BY_HOTSPOT, 'heldByHotspot');
	}
}
