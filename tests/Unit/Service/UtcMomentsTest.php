<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\OpenCatalogi\Service\UtcMoments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the UTC moment reader and writer (OAI-006).
 *
 * @covers \OCA\OpenCatalogi\Service\UtcMoments
 */
class UtcMomentsTest extends TestCase {

	/**
	 * Strict ISO 8601 moments of every accepted shape come back in UTC.
	 *
	 * @param string $input    What the caller sent.
	 * @param string $expected The moment in UTC, as ISO 8601.
	 *
	 * @return void
	 */
	#[DataProvider('acceptedMoments')]
	public function testStrictAcceptsIso8601MomentsAndReturnsThemInUtc(string $input, string $expected): void {
		$moment = (new UtcMoments())->strict(value: $input);

		$this->assertInstanceOf(DateTimeImmutable::class, $moment);
		$this->assertSame($expected, (new UtcMoments())->iso(moment: $moment));
	}//end testStrictAcceptsIso8601MomentsAndReturnsThemInUtc()

	/**
	 * The shapes strict() accepts.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function acceptedMoments(): array {
		return [
			'a date alone is midnight UTC' => ['2026-12-29', '2026-12-29T00:00:00Z'],
			'minutes without seconds' => ['2026-12-29T12:30Z', '2026-12-29T12:30:00Z'],
			'seconds with Z' => ['2026-12-29T12:30:45Z', '2026-12-29T12:30:45Z'],
			'an offset with a colon moves to UTC' => ['2026-12-29T12:00:00+01:00', '2026-12-29T11:00:00Z'],
			'an offset without a colon moves to UTC' => ['2026-12-29T12:00:00-0500', '2026-12-29T17:00:00Z'],
			'fractional seconds are cut off' => ['2026-12-29T12:00:00.750Z', '2026-12-29T12:00:00Z'],
			'surrounding whitespace is trimmed' => ['  2026-12-29T12:00:00Z  ', '2026-12-29T12:00:00Z'],
			'no offset reads as UTC' => ['2026-12-29T12:00:00', '2026-12-29T12:00:00Z'],
		];
	}//end acceptedMoments()

	/**
	 * Anything that is not a strict ISO 8601 moment gives null.
	 *
	 * @param mixed $input What the caller sent.
	 *
	 * @return void
	 */
	#[DataProvider('refusedMoments')]
	public function testStrictRefusesWhatIsNotAStrictMoment(mixed $input): void {
		$this->assertNull((new UtcMoments())->strict(value: $input));
	}//end testStrictRefusesWhatIsNotAStrictMoment()

	/**
	 * The values strict() refuses.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function refusedMoments(): array {
		return [
			'text' => ['yesterday'],
			'an empty string' => [''],
			'a number' => [20261229],
			'null' => [null],
			'an array' => [['2026-12-29']],
			'a day that does not exist' => ['2026-02-30'],
			'a month that does not exist' => ['2026-13-01'],
			'a date with a space instead of T' => ['2026-12-29 12:00:00'],
			'an hour that does not exist' => ['2026-12-29T25:00:00Z'],
		];
	}//end refusedMoments()

	/**
	 * A stored date is read as UTC, and an offset in it is applied.
	 *
	 * @return void
	 */
	public function testParseReadsStoredDatesAsUtc(): void {
		$parser = new UtcMoments();

		$naive = $parser->parse(value: '2026-12-29 12:00:00');
		$offset = $parser->parse(value: '2026-12-29T12:00:00+02:00');

		$this->assertSame('2026-12-29T12:00:00Z', $parser->iso(moment: $naive));
		$this->assertSame('2026-12-29T10:00:00Z', $parser->iso(moment: $offset));
		$this->assertSame('UTC', $offset->getTimezone()->getName());
	}//end testParseReadsStoredDatesAsUtc()

	/**
	 * Values that are not dates give null, without an exception.
	 *
	 * @return void
	 */
	public function testParseGivesNullForWhatIsNotADate(): void {
		$parser = new UtcMoments();

		$this->assertNull($parser->parse(value: null));
		$this->assertNull($parser->parse(value: 42));
		$this->assertNull($parser->parse(value: ''));
		$this->assertNull($parser->parse(value: "  \n"));
		$this->assertNull($parser->parse(value: 'not a date at all'));
	}//end testParseGivesNullForWhatIsNotADate()

	/**
	 * A moment in another zone is written back in UTC with a trailing Z.
	 *
	 * @return void
	 */
	public function testIsoWritesAnyMomentInUtc(): void {
		$amsterdam = new DateTimeImmutable('2026-12-29 12:00:00', new DateTimeZone('Europe/Amsterdam'));

		$this->assertSame('2026-12-29T11:00:00Z', (new UtcMoments())->iso(moment: $amsterdam));
	}//end testIsoWritesAnyMomentInUtc()
}//end class
