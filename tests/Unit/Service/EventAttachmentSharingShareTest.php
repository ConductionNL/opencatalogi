<?php

/**
 * EventAttachmentSharing::share() for a frozen publication, an unreadable file service and a mix of files.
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
 * @spec openspec/specs/auto-publishing/spec.md
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\EventAttachmentSharing;
use OCA\OpenCatalogi\Service\EventService;
use OCA\OpenCatalogi\Service\Publication\FrozenRecord;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Files\Db\FileMapper;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * What share() answers for a frozen publication, an unreadable file service and a
 * mix of withdrawn, already shared and new files.
 *
 * @covers \OCA\OpenCatalogi\Service\EventAttachmentSharing
 * @uses \OCA\OpenCatalogi\Service\Publication\FrozenRecord
 */
final class EventAttachmentSharingShareTest extends TestCase {

	/**
	 * The paths the file service was asked to share, in order.
	 *
	 * @var array<int, string>
	 */
	private array $shared = [];

	/**
	 * The sharing over doubles.
	 *
	 * @param array<int, array<string, mixed>> $files     The files the mapper lists.
	 * @param array<int, object>               $withdrawn The windows the mapper reports, by file id.
	 * @param bool                             $broken    Whether reading the file service fails.
	 *
	 * @return EventAttachmentSharing
	 */
	private function sharing(array $files, array $withdrawn = [], bool $broken = false): EventAttachmentSharing {
		$fileService = $this->createMock(originalClassName: FileService::class);
		$fileService->method('createShareLink')->willReturnCallback(
			function (string $path): string {
				$this->shared[] = $path;
				return 'https://example.org/s/' . count($this->shared);
			}
		);

		$mapper = $this->createMock(originalClassName: FileMapper::class);
		$mapper->method('getFilesForObject')->willReturn($files);
		$mapper->method('findByFileIds')->willReturn($withdrawn);

		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('find')->willReturn(new ObjectEntity());

		$events = $this->createMock(originalClassName: EventService::class);
		if ($broken === true) {
			$events->method('getFileService')->willThrowException(new RuntimeException('boom'));
		}

		if ($broken === false) {
			$events->method('getFileService')->willReturn($fileService);
		}

		$events->method('getFileMapper')->willReturn($mapper);
		$events->method('getObjectService')->willReturn($objects);

		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('not resolvable'));

		return new EventAttachmentSharing($events, $container);
	}//end sharing()

	/**
	 * A publication record the way the object event carries it.
	 *
	 * @param array<string, mixed> $self Extra `@self` entries.
	 *
	 * @return array<string, mixed>
	 */
	private static function record(array $self = []): array {
		return ['@self' => $self + ['id' => 'obj-uuid', 'uuid' => 'obj-uuid']];
	}//end record()

	/**
	 * A frozen publication shares nothing and reports why.
	 *
	 * @return void
	 */
	public function testAFrozenPublicationSharesNothing(): void {
		$sharing = $this->sharing(files: [['fileid' => 5, 'name' => 'a.pdf', 'path' => 'a.pdf']]);

		$result = $sharing->share(objectData: self::record(self: ['frozen' => ['by' => 'alice', 'at' => '2026-12-01']]));

		$this->assertSame(expected: 0, actual: $result['published']);
		$this->assertSame(expected: 0, actual: $result['skipped']);
		$this->assertCount(expectedCount: 1, haystack: $result['errors']);
		$this->assertStringContainsString(needle: 'frozen by alice', haystack: $result['errors'][0]);
		$this->assertSame(expected: [], actual: $this->shared);
	}//end testAFrozenPublicationSharesNothing()

	/**
	 * A file service that cannot be read is one error naming the cause, and nothing is shared.
	 *
	 * @return void
	 */
	public function testAnUnreadableFileServiceIsOneNamedError(): void {
		$result = $this->sharing(files: [], broken: true)->share(objectData: self::record());

		$this->assertSame(expected: ['published' => 0, 'skipped' => 0, 'errors' => ['Failed to access file service: boom']], actual: $result);
	}//end testAnUnreadableFileServiceIsOneNamedError()

	/**
	 * A withdrawn file and an already shared one are skipped; a new one is shared and counted.
	 *
	 * @return void
	 */
	public function testWithdrawnAndSharedFilesAreSkippedAndNewOnesPublished(): void {
		$past = new class () {
			/**
			 * The end of the file's window: yesterday.
			 *
			 * @return \DateTime
			 */
			public function getDepublished(): \DateTime {
				return new \DateTime('-1 day');
			}
		};
		$sharing = $this->sharing(
			files: [
				['fileid' => 1, 'name' => 'withdrawn.pdf', 'path' => 'w.pdf'],
				['fileid' => 2, 'name' => 'shared.pdf', 'path' => 's.pdf', 'share_token' => 'tok'],
				['fileid' => 3, 'name' => 'new.pdf', 'path' => 'n.pdf'],
			],
			withdrawn: [1 => $past]
		);

		$result = $sharing->share(objectData: self::record());

		$this->assertSame(expected: ['published' => 1, 'skipped' => 2, 'errors' => []], actual: $result);
		$this->assertSame(expected: ['/OpenRegister/n.pdf'], actual: $this->shared);
	}//end testWithdrawnAndSharedFilesAreSkippedAndNewOnesPublished()
}//end class
