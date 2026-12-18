<?php

/**
 * DutchOnlyDates: which publication dates a schema declares only under the Dutch name.
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Repair;

use OCA\OpenCatalogi\Repair\DutchOnlyDates;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Repair\DutchOnlyDates
 * @uses   \OCA\OpenCatalogi\Service\PublicationDates
 */
final class DutchOnlyDatesTest extends TestCase {
	/**
	 * A schema with only the Dutch publication date names it; one with both names is left alone.
	 *
	 * @return void
	 */
	public function testADateDeclaredOnlyInDutchIsReported(): void {
		$schema = new class {
			public function getTitle(): string {
				return 'Vergaderstukken';
			}

			public function getProperties(): array {
				return ['publicatiedatum' => [], 'depublicationDate' => [], 'depublicatiedatum' => []];
			}
		};

		$this->assertSame(['publicationDate' => 'publicatiedatum'], (new DutchOnlyDates())->forSchema(schema: $schema));
	}

	/**
	 * A getter that refuses through __call reads as absent instead of failing the repair step.
	 *
	 * @return void
	 */
	public function testAGetterThatThrowsReadsAsAbsent(): void {
		$schema = new class {
			public function __call(string $name, array $arguments): mixed {
				throw new \BadFunctionCallException($name . ' is not available');
			}
		};

		$this->assertSame([], (new DutchOnlyDates())->forSchema(schema: $schema));
	}
}
