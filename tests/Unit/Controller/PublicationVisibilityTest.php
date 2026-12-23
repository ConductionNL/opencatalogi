<?php

/**
 * Tests for the answer about who may see and act on one publication.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\PublicationRightsInterface;
use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenCatalogi\Controller\PublicationGuard;
use OCA\OpenCatalogi\Controller\PublicationTransitions;
use OCA\OpenCatalogi\Controller\PublicationVisibility;
use OCA\OpenCatalogi\Service\Publication\PublishTransition;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Controller\PublicationVisibility
 * @uses \OCA\OpenCatalogi\Controller\PublicationGuard
 * @uses \OCA\OpenCatalogi\Service\Publication\SourceAbsence
 * @uses \OCA\OpenCatalogi\Controller\PublicationRefusals
 * @uses \OCA\OpenCatalogi\Controller\PublishMove
 * @uses \OCA\OpenCatalogi\Service\ReadsObjectProperties
 */
class PublicationVisibilityTest extends TestCase {

	/**
	 * The ids documentCount was asked for.
	 *
	 * @var array<int, string>
	 */
	private array $counted = [];

	/**
	 * The visibility answer over doubles with the given facts.
	 *
	 * @param array<string, mixed> $facts state, mayPublish, mayUpdate, mayLift, hotspot.
	 *
	 * @return PublicationVisibility
	 */
	private function visibility(array $facts): PublicationVisibility {
		$states = $this->createMock(PublicationStateServiceInterface::class);
		$states->method('stateOf')->willReturn($facts['state'] ?? PublicationStateServiceInterface::STATE_SCHEDULED);
		$registers = $this->createMock(PublicationTransitions::class);
		$registers->method('states')->willReturn($states);
		$registers->method('archiveHotspotOf')->willReturn($facts['hotspot'] ?? null);

		$rights = $this->createMock(PublicationRightsInterface::class);
		$rights->method('mayPublish')->willReturn($facts['mayPublish'] ?? true);
		$rights->method('mayUpdate')->willReturn($facts['mayUpdate'] ?? true);

		$publisher = $this->createMock(PublishTransition::class);
		$publisher->method('mayLiftEmbargo')->willReturn($facts['mayLift'] ?? true);
		$publisher->method('documentCount')->willReturnCallback(
			function (string $id): int {
				$this->counted[] = $id;
				return 4;
			}
		);

		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($this->createMock(IUser::class));
		$guard = new PublicationGuard($session, $rights, $registers, $this->createMock(IL10N::class));

		return new PublicationVisibility(registers: $registers, publisher: $publisher, rights: $rights, guard: $guard);
	}//end visibility()

	/**
	 * A publication as OpenRegister hands it over.
	 *
	 * @param array<string, mixed> $data The properties.
	 *
	 * @return object
	 */
	private static function publication(array $data): object {
		return new class($data) implements \JsonSerializable {

			/**
			 * @param array<string, mixed> $data The properties.
			 */
			public function __construct(private array $data) {
			}

			/**
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return $this->data;
			}
		};
	}//end publication()

	/**
	 * An editor who may publish a not yet public publication sees its state, rights, readers and document count.
	 *
	 * @return void
	 */
	public function testAnEditorSeesStateRightsReadersAndTheDocumentCount(): void {
		$answer = $this->visibility(facts: [])->answer('p1', self::publication(['audience' => 'signedIn', 'minimumAssurance' => 'high', 'unlisted' => true]))->getData();

		$this->assertSame(
			[
				'state' => 'scheduled',
				'canPublish' => true,
				'unlisted' => true,
				'canUpdate' => true,
				'canLiftEmbargo' => true,
				'audience' => 'signedIn',
				'minimumAssurance' => 'high',
				'documents' => 4,
			],
			$answer
		);
		$this->assertSame(['p1'], $this->counted);
	}//end testAnEditorSeesStateRightsReadersAndTheDocumentCount()

	/**
	 * Unknown reader settings fall back to public and substantial; an unlisted flag must be exactly true.
	 *
	 * @return void
	 */
	public function testReadersFallBackToPublicAndSubstantial(): void {
		$answer = $this->visibility(facts: [])->answer('p1', self::publication(['audience' => 'everyone', 'minimumAssurance' => 'low', 'unlisted' => 'yes']))->getData();

		$this->assertSame('public', $answer['audience']);
		$this->assertSame('substantial', $answer['minimumAssurance']);
		$this->assertFalse($answer['unlisted']);
	}//end testReadersFallBackToPublicAndSubstantial()

	/**
	 * No document count for a public or archived publication, nor for someone who may not publish.
	 *
	 * @return void
	 */
	public function testTheDocumentCountIsOnlyForAPublishThatCanStillHappen(): void {
		$this->assertArrayNotHasKey('documents', $this->visibility(facts: ['state' => 'public'])->answer('p1', self::publication([]))->getData());
		$this->assertArrayNotHasKey('documents', $this->visibility(facts: ['state' => 'archived'])->answer('p1', self::publication([]))->getData());
		$this->assertArrayNotHasKey('documents', $this->visibility(facts: ['mayPublish' => false])->answer('p1', self::publication([]))->getData());
		$this->assertSame([], $this->counted);
	}//end testTheDocumentCountIsOnlyForAPublishThatCanStillHappen()

	/**
	 * Lifting an embargo needs both the embargo right and the update right on the publication.
	 *
	 * @return void
	 */
	public function testLiftingAnEmbargoNeedsBothRights(): void {
		$this->assertFalse($this->visibility(facts: ['mayLift' => false])->answer('p1', self::publication([]))->getData()['canLiftEmbargo']);
		$this->assertFalse($this->visibility(facts: ['mayUpdate' => false])->answer('p1', self::publication([]))->getData()['canLiftEmbargo']);
	}//end testLiftingAnEmbargoNeedsBothRights()

	/**
	 * A harvested publication gone from its source, and one kept under an archive hotspot, say so.
	 *
	 * @return void
	 */
	public function testSourceAbsenceAndTheArchiveHotspotAreAnswered(): void {
		$answer = $this->visibility(facts: ['hotspot' => 'Watersnoodramp 1953'])
			->answer('p1', self::publication(['absentAtSource' => true, 'sourceAbsentSince' => '2026-12-01']))->getData();

		$this->assertSame('2026-12-01', $answer['sourceAbsence']['since']);
		$this->assertSame('Watersnoodramp 1953', $answer['archiveHotspot']);

		$plain = $this->visibility(facts: [])->answer('p2', self::publication([]))->getData();
		$this->assertArrayNotHasKey('sourceAbsence', $plain);
		$this->assertArrayNotHasKey('archiveHotspot', $plain);
	}//end testSourceAbsenceAndTheArchiveHotspotAreAnswered()
}//end class
