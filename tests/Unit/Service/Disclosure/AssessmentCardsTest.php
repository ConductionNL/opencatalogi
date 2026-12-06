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
}//end class
