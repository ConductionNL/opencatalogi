<?php

/**
 * OpenRegisterTasksTest
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\OpenRegisterTasks;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Creating a task answers its uuid, or refuses when OpenRegister answers none.
 */
#[CoversClass(OpenRegisterTasks::class)]
class OpenRegisterTasksTest extends TestCase {

	/**
	 * The tasks service over a manager whose create() answers the given value.
	 *
	 * @param mixed $answer What the manager's create() answers.
	 *
	 * @return OpenRegisterTasks The service.
	 */
	private function tasksAnswering(mixed $answer): OpenRegisterTasks {
		$manager = new class($answer) {
			/**
			 * @param mixed $answer The answer.
			 */
			public function __construct(private readonly mixed $answer) {
			}

			/**
			 * @param array<string, mixed> $data  The task.
			 * @param string               $actor The actor.
			 *
			 * @return mixed The answer.
			 */
			public function create(array $data, string $actor): mixed {
				return $this->answer;
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($manager);

		return new OpenRegisterTasks(container: $container, session: $this->createMock(IUserSession::class));
	}//end tasksAnswering()

	/**
	 * A task answered as an array gives its uuid.
	 *
	 * @return void
	 */
	public function testCreateAnswersTheTaskUuid(): void {
		$tasks = $this->tasksAnswering(answer: ['uuid' => 'task-1', 'title' => 'Review']);

		$this->assertSame('task-1', $tasks->create(data: ['title' => 'Review'], actor: 'admin'));
	}//end testCreateAnswersTheTaskUuid()

	/**
	 * A task answered as a serialisable object gives its uuid too.
	 *
	 * @return void
	 */
	public function testCreateReadsASerialisableTask(): void {
		$task = new class implements \JsonSerializable {
			/**
			 * @return array<string, string> The task.
			 */
			public function jsonSerialize(): array {
				return ['uuid' => 'task-2'];
			}
		};

		$this->assertSame('task-2', $this->tasksAnswering(answer: $task)->create(data: [], actor: 'admin'));
	}//end testCreateReadsASerialisableTask()

	/**
	 * A task without a uuid, or an answer that is no task, is refused.
	 *
	 * @return void
	 */
	public function testCreateRefusesATaskWithoutAUuid(): void {
		foreach ([['uuid' => ''], ['title' => 'Review'], 'task-3', null, new \stdClass()] as $answer) {
			try {
				$this->tasksAnswering(answer: $answer)->create(data: [], actor: 'admin');
				$this->fail('An answer without a uuid must be refused.');
			} catch (RuntimeException $e) {
				$this->assertSame('OpenRegister answered the task without a uuid.', $e->getMessage());
			}
		}
	}//end testCreateRefusesATaskWithoutAUuid()
}//end class
