<?php

/**
 * Unit tests for MetadataSuggestionUploadListener's event guard.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Listener;

use OCA\OpenCatalogi\Contract\HermiqUploadSuggesterInterface;
use OCA\OpenCatalogi\Contract\MetadataSuggestionQueueInterface;
use OCA\OpenCatalogi\Listener\MetadataSuggestionUploadListener;
use OCP\EventDispatcher\Event;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Only OpenRegister's file-added event queues suggestions; an event that merely looks like it does not.
 */
class MetadataSuggestionUploadListenerTest extends TestCase {

	/**
	 * Another event carrying the same methods and a publication upload queues nothing.
	 *
	 * @return void
	 */
	public function testAnEventThatOnlyLooksLikeAFileAddedEventQueuesNothing(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($key === 'publication_register' ? '7' : $default)
		);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('editor');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$uploads = $this->createMock(HermiqUploadSuggesterInterface::class);
		$uploads->method('isAvailable')->willReturn(true);
		$queue = $this->createMock(MetadataSuggestionQueueInterface::class);
		$queue->expects($this->never())->method('queueHermiqForFile');

		$listener = new MetadataSuggestionUploadListener(
			config: $config,
			userSession: $session,
			uploads: $uploads,
			queue: $queue,
			logger: $this->createMock(LoggerInterface::class)
		);

		$listener->handle(new class extends Event {
			/**
			 * @return array<string, string> A publication in register 7.
			 */
			public function getData(): array {
				return ['register' => '7', 'schema' => '12'];
			}

			/**
			 * @return string The object.
			 */
			public function getObjectUuid(): string {
				return 'pub-1';
			}

			/**
			 * @return int The file.
			 */
			public function getFileId(): int {
				return 42;
			}
		});
	}//end testAnEventThatOnlyLooksLikeAFileAddedEventQueuesNothing()
}//end class
