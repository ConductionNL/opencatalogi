<?php

/**
 * AssessmentCards: one deck card per saved assessment, through the deck leaf.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Disclosure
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
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Disclosure;

use OCA\OpenCatalogi\Service\Disclosure\AssessmentCards;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The branches of link() that the WooService suite does not reach.
 */
final class AssessmentCardsTest extends TestCase {

	/**
	 * A deck leaf that records each call and answers a plain object without jsonSerialize().
	 *
	 * @return object The leaf.
	 */
	private function plainDeck(): object {
		return new class {
			/** @var array<int, array{uuid: string, register: int}> */
			public array $calls = [];

			/**
			 * Record the call.
			 *
			 * @param string               $objectUuid The object.
			 * @param int                  $registerId The register.
			 * @param array<string, mixed> $data       The card.
			 *
			 * @return object A link without its own serialisation.
			 */
			public function linkOrCreateCard(string $objectUuid, int $registerId, array $data): object {
				$this->calls[] = ['uuid' => $objectUuid, 'register' => $registerId];
				return new \stdClass();
			}
		};
	}

	/**
	 * A reference without an id is skipped, a link without its own
	 * serialisation names its object, and a register that is not numeric is 0.
	 *
	 * @return void
	 */
	public function testAReferenceWithoutAnIdIsSkippedAndAPlainLinkNamesItsObject(): void {
		$deck  = $this->plainDeck();
		$cards = new AssessmentCards(deck: $deck, logger: new NullLogger());

		$links = $cards->link(
			assessmentRefs: [['fileName' => 'zonder-id.pdf'], ['uuid' => 'obj-9', 'fileName' => 'b.pdf']],
			batchContext: ['boardId' => '7', 'register' => 'woo', 'caseReference' => 'WOO-1']
		);

		$this->assertSame(expected: [['objectUuid' => 'obj-9']], actual: $links);
		$this->assertSame(expected: [['uuid' => 'obj-9', 'register' => 0]], actual: $deck->calls);
	}

	/**
	 * A deck leaf that is available, or throws on the availability check, and whose card lookup throws.
	 *
	 * @param bool $availabilityThrows Whether isDeckAvailable() throws.
	 *
	 * @return object The leaf.
	 */
	private function failingDeck(bool $availabilityThrows): object {
		return new class ($availabilityThrows) {
			/** @var array<int, string> */
			public array $asked = [];

			/**
			 * @param bool $availabilityThrows Whether isDeckAvailable() throws.
			 */
			public function __construct(private readonly bool $availabilityThrows) {
			}

			/**
			 * @return bool
			 */
			public function isDeckAvailable(): bool {
				if ($this->availabilityThrows === true) {
					throw new \RuntimeException('deck app broken');
				}

				return true;
			}

			/**
			 * @param string $objectUuid The object.
			 *
			 * @return array<int, mixed>
			 */
			public function getCardsForObject(string $objectUuid): array {
				$this->asked[] = $objectUuid;
				throw new \RuntimeException('board gone');
			}
		};
	}

	/**
	 * Without a deck leaf, or with one whose check throws, Deck is unavailable and no card is moved.
	 *
	 * @return void
	 */
	public function testWithoutAWorkingDeckNothingIsAvailableOrMoved(): void {
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->never())->method('info');
		$this->assertFalse((new AssessmentCards(deck: null, logger: $logger))->available());

		$deck = $this->failingDeck(availabilityThrows: true);
		$cards = new AssessmentCards(deck: $deck, logger: $logger);
		$this->assertFalse($cards->available());
		$cards->moveToStack(assessmentId: 'a-1');
		$this->assertSame([], $deck->asked);
	}

	/**
	 * A card lookup that fails after an assessment changed is logged and skipped.
	 *
	 * @return void
	 */
	public function testAFailedCardMoveIsLogged(): void {
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('info')->with('[WooService] deck card move skipped for a-1: board gone');
		$deck = $this->failingDeck(availabilityThrows: false);

		(new AssessmentCards(deck: $deck, logger: $logger))->moveToStack(assessmentId: 'a-1');

		$this->assertSame(['a-1'], $deck->asked);
	}
}//end class
