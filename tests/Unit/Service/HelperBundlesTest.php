<?php

/**
 * Tests the helpers slice twenty-three of the maintainability change moved unit bodies into.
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
 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\ErrorReport\ErrorReportIntake;
use OCA\OpenCatalogi\Service\Publication\PublisherFileStamp;
use OCA\OpenCatalogi\Service\Publication\PublisherIdentity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * The new error report, its storing, and the publisher's RSIN kept on a publication.
 */
class HelperBundlesTest extends TestCase {

	/**
	 * Call a private static helper.
	 *
	 * @param string               $class  The class.
	 * @param string               $method The helper.
	 * @param array<string, mixed> $args   Its named arguments.
	 *
	 * @return mixed What it answers.
	 */
	private static function call(string $class, string $method, array $args): mixed {
		$helper = new ReflectionMethod($class, $method);
		return $helper->invokeArgs(null, $args);
	}

	/**
	 * A new report carries the publication, the accepting catalogue and its moderators, the trimmed text and status new.
	 *
	 * @return void
	 */
	public function testANewReportIsTrimmedAndNew(): void {
		$report = self::call(
			class: ErrorReportIntake::class,
			method: 'newReport',
			args: [
				'target' => ['catalog' => 'cat-1', 'moderators' => ['anne']],
				'posted' => ['publication' => 'pub-1', 'message' => "  Verkeerde bijlage \n"],
			]
		);

		$this->assertSame(expected: 'pub-1', actual: $report['publication']);
		$this->assertSame(expected: 'cat-1', actual: $report['catalog']);
		$this->assertSame(expected: ['anne'], actual: $report['moderators']);
		$this->assertSame(expected: 'Verkeerde bijlage', actual: $report['message']);
		$this->assertSame(expected: 'new', actual: $report['status']);
		$this->assertMatchesRegularExpression(pattern: '/^\d{4}-\d{2}-\d{2}T/', string: $report['createdAt']);
	}

	/**
	 * Storing a report saves it into the configured register and answers 201 with the stored id.
	 *
	 * @return void
	 */
	public function testAStoredReportAnswersItsReference(): void {
		$objects = new class {
			/**
			 * @var array<int, array<string, mixed>>
			 */
			public array $saved = [];

			/**
			 * Record the save.
			 *
			 * @param array<string, mixed> $object        The object.
			 * @param mixed                $options       The save options.
			 * @param bool                 $_rbac         Whether RBAC applies.
			 * @param bool                 $_multitenancy Whether multitenancy applies.
			 *
			 * @return array<string, mixed> The stored object.
			 */
			public function saveObject(array $object, mixed $options, bool $_rbac, bool $_multitenancy): array {
				$this->saved[] = ['object' => $object, 'target' => $options->target, 'rbac' => $_rbac];
				return ['@self' => ['id' => 'report-7']];
			}
		};
		$into = new ObjectFindTarget(register: 'r', schema: 's');

		$outcome = self::call(
			class: ErrorReportIntake::class,
			method: 'store',
			args: ['objects' => $objects, 'filing' => ['into' => $into, 'report' => ['message' => 'x']]]
		);

		$this->assertSame(expected: ['status' => 201, 'reference' => 'report-7'], actual: $outcome);
		$this->assertSame(expected: ['message' => 'x'], actual: $objects->saved[0]['object']);
		$this->assertSame(expected: $into, actual: $objects->saved[0]['target']);
		$this->assertFalse($objects->saved[0]['rbac']);
	}

	/**
	 * A stub object service holding one publication; it can refuse saves.
	 *
	 * @param array<string, mixed> $publication The stored publication.
	 * @param bool                 $refuse      Whether a save throws.
	 *
	 * @return object The stub.
	 */
	private static function objects(array $publication, bool $refuse=false): object {
		return new class ($publication, $refuse) {
			/**
			 * @var array<int, array<string, mixed>>
			 */
			public array $saved = [];

			/**
			 * Constructor.
			 *
			 * @param array<string, mixed> $publication The stored publication.
			 * @param bool                 $refuse      Whether a save throws.
			 */
			public function __construct(private array $publication, private bool $refuse) {
			}

			/**
			 * The stored publication.
			 *
			 * @param string $id            The id.
			 * @param mixed  $options       The find options.
			 * @param bool   $_rbac         Whether RBAC applies.
			 * @param bool   $_multitenancy Whether multitenancy applies.
			 *
			 * @return array<string, mixed> The publication.
			 */
			public function find(string $id, mixed $options, bool $_rbac, bool $_multitenancy): array {
				return $this->publication;
			}

			/**
			 * Record the save, or refuse it.
			 *
			 * @param array<string, mixed> $object        The object.
			 * @param mixed                $options       The save options.
			 * @param bool                 $_rbac         Whether RBAC applies.
			 * @param bool                 $_multitenancy Whether multitenancy applies.
			 *
			 * @return array<string, mixed> The stored object.
			 */
			public function saveObject(array $object, mixed $options, bool $_rbac, bool $_multitenancy): array {
				if ($this->refuse === true) {
					throw new RuntimeException('refused');
				}

				$this->saved[] = ['object' => $object, 'uuid' => $options->uuid];
				return $object;
			}
		};
	}

	/**
	 * Record an RSIN through the stamp.
	 *
	 * @param object $objects The stub object service.
	 *
	 * @return string|null What record() answers.
	 */
	private function record(object $objects): ?string {
		$stamp = new PublisherFileStamp(identity: $this->createMock(PublisherIdentity::class));
		return $stamp->record(
			objects: $objects,
			publicationId: 'pub-1',
			labels: ['rsin:002220647'],
			target: new ObjectFindTarget(register: 'r', schema: 's')
		);
	}

	/**
	 * A publication without the RSIN gets it, without its id or metadata; one that holds it is not saved again.
	 *
	 * @return void
	 */
	public function testTheRsinIsStoredOnceOnThePublication(): void {
		$bare = self::objects(publication: ['id' => 'pub-1', '@self' => ['id' => 'pub-1'], 'title' => 'T']);
		$this->assertSame(expected: '002220647', actual: $this->record(objects: $bare));
		$this->assertSame(
			expected: [['object' => ['title' => 'T', 'publisherRsin' => '002220647'], 'uuid' => 'pub-1']],
			actual: $bare->saved
		);

		$held = self::objects(publication: ['title' => 'T', 'publisherRsin' => '002220647']);
		$this->assertSame(expected: '002220647', actual: $this->record(objects: $held));
		$this->assertSame(expected: [], actual: $held->saved);
	}

	/**
	 * A missing publication and a refused save both answer null.
	 *
	 * @return void
	 */
	public function testAMissingPublicationOrARefusedSaveKeepsNoRsin(): void {
		$this->assertNull($this->record(objects: self::objects(publication: [])));
		$this->assertNull($this->record(objects: self::objects(publication: ['title' => 'T'], refuse: true)));
	}
}//end class
