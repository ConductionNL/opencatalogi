<?php

/**
 * Unit tests for the publish blocks the redaction publish gate words.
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
 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
 */

declare(strict_types=1);

namespace Unit\Service\Redaction;

use OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter;
use OCA\OpenCatalogi\Service\Redaction\RedactionPublishGate;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionMethod;

/**
 * The wording and the order of the reasons that block a publish.
 *
 * @covers \OCA\OpenCatalogi\Service\Redaction\RedactionPublishGate
 * @uses \OCA\OpenCatalogi\Service\Redaction\RedactedCopyCheck
 */
class RedactionPublishGateMessagesTest extends TestCase {

	/**
	 * The gate over a pass-through translator.
	 *
	 * @return RedactionPublishGate
	 */
	private function gate(): RedactionPublishGate {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, mixed $parameters = []): string => vsprintf($text, (array)$parameters));

		return new RedactionPublishGate($this->createMock(BatchPublicationWriter::class), $this->createMock(ContainerInterface::class), $l10n);
	}//end gate()

	/**
	 * The message for four lists of blocks.
	 *
	 * @param array<int, array<int, string>> $blocks The unredacted, unchecked, unlogged and unsearchable names.
	 *
	 * @return string|null The message.
	 */
	private function message(array $blocks): ?string {
		return (new ReflectionMethod(RedactionPublishGate::class, 'blockedMessage'))->invoke($this->gate(), $blocks);
	}//end message()

	/**
	 * Each kind of block has its own wording, and the names are joined as that wording says.
	 *
	 * @return void
	 */
	public function testEachKindOfBlockHasItsOwnWording(): void {
		$this->assertSame('Publishing is blocked: these partly public documents have no verified redacted version: a, b', $this->message([['a', 'b'], [], [], []]));
		$this->assertSame('Publishing is blocked, redaction not checked by a person: a, b', $this->message([[], ['a', 'b'], [], []]));
		$this->assertSame(
			'Publishing is blocked: the redaction log of these partly public documents is missing, empty or has a passage without a ground: a, b',
			$this->message([[], [], ['a', 'b'], []])
		);
		$this->assertSame(
			'Publishing is blocked: the redacted file of these partly public documents cannot be released: a (x); b (y)',
			$this->message([[], [], [], ['a (x)', 'b (y)']])
		);
	}//end testEachKindOfBlockHasItsOwnWording()

	/**
	 * Nothing blocking gives no message, and the first kind of block wins.
	 *
	 * @return void
	 */
	public function testNothingBlockingGivesNoMessageAndTheFirstKindWins(): void {
		$this->assertNull($this->message([[], [], [], []]));
		$this->assertStringContainsString('no verified redacted version', (string)$this->message([['a'], ['b'], ['c'], ['d']]));
		$this->assertStringContainsString('not checked by a person', (string)$this->message([[], ['b'], ['c'], ['d']]));
		$this->assertStringContainsString('missing, empty or has a passage', (string)$this->message([[], [], ['c'], ['d']]));
	}//end testNothingBlockingGivesNoMessageAndTheFirstKindWins()
}//end class
