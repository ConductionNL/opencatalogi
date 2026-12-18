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
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
 */

declare(strict_types=1);

namespace Unit\Service;

use DateTimeImmutable;
use OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor;
use OCA\OpenCatalogi\Service\Publication\InspectionService;
use OCA\OpenCatalogi\Service\Publication\PublisherFileStamp;
use OCA\OpenCatalogi\Service\Publication\PublisherIdentity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCP\Files\File;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * A new inspection, a verified redacted copy, and the publisher's RSIN kept on a publication.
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
	 * A new inspection carries its record, type, documents, window and opener, and a fresh 32-hex token.
	 *
	 * @return void
	 */
	public function testANewInspectionCarriesItsWindowAndAFreshToken(): void {
		$args = [
			'opening' => [
				'record' => ['id' => 'rec-1'],
				'recordType' => ['recordType' => 'bestemmingsplan'],
				'documents' => ['doc-1'],
				'openedBy' => 'anne',
			],
			'window' => [
				'startsAt' => new DateTimeImmutable('2026-12-01T09:00:00+00:00'),
				'end' => new DateTimeImmutable('2027-01-12T09:00:00+00:00'),
				'termDays' => 42,
			],
		];
		$first = self::call(class: InspectionService::class, method: 'newInspection', args: $args);
		$second = self::call(class: InspectionService::class, method: 'newInspection', args: $args);

		$this->assertSame(expected: 'rec-1', actual: $first['record']);
		$this->assertSame(expected: 'bestemmingsplan', actual: $first['recordType']);
		$this->assertSame(expected: ['doc-1'], actual: $first['documents']);
		$this->assertSame(expected: '2026-12-01T09:00:00+00:00', actual: $first['startDate']);
		$this->assertSame(expected: '2027-01-12T09:00:00+00:00', actual: $first['endDate']);
		$this->assertSame(expected: 42, actual: $first['termDays']);
		$this->assertSame(expected: 'anne', actual: $first['openedBy']);
		$this->assertMatchesRegularExpression(pattern: '/^[0-9a-f]{32}$/', string: $first['token']);
		$this->assertNotSame(expected: $first['token'], actual: $second['token']);
	}

	/**
	 * A verified copy names the redacted file, its hash and the engine's verdict, with nothing left to log.
	 *
	 * @return void
	 */
	public function testAVerifiedCopyCarriesItsFileHashAndVerdict(): void {
		$redacted = $this->createMock(originalClassName: File::class);
		$redacted->method('getId')->willReturn(42);

		$fields = self::call(
			class: DocumentRedactor::class,
			method: 'verified',
			args: ['redacted' => $redacted, 'accepted' => ['hash' => 'abc', 'verification' => ['verdict' => 'clean']]]
		);

		$this->assertSame(expected: '42', actual: $fields['anonymizedDocument']);
		$this->assertSame(expected: 'abc', actual: $fields['anonymizedDocumentHash']);
		$this->assertSame(expected: DocumentRedactor::VERIFIED, actual: $fields['redactionStatus']);
		$this->assertSame(expected: ['verdict' => 'clean'], actual: $fields['redactionVerification']);
		$this->assertSame(expected: '', actual: $fields['redactionMessage']);
		$this->assertSame(expected: [], actual: $fields['redactionLog']);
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
		$stamp = new PublisherFileStamp(identity: $this->createMock(originalClassName: PublisherIdentity::class));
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
		$this->assertNull(actual: $this->record(objects: self::objects(publication: [])));
		$this->assertNull(actual: $this->record(objects: self::objects(publication: ['title' => 'T'], refuse: true)));
	}
}//end class
