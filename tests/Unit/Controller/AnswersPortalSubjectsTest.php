<?php

/**
 * Tests for the trait that runs a portal action as the asserted subject and maps its failures.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\PortalAssertionVerifierInterface;
use OCA\OpenCatalogi\Controller\AnswersPortalSubjects;
use OCA\OpenCatalogi\Exception\PortalInputException;
use OCA\OpenCatalogi\Exception\PortalNotFoundException;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * @covers \OCA\OpenCatalogi\Controller\AnswersPortalSubjects
 */
class AnswersPortalSubjectsTest extends TestCase {

	private IRequest|MockObject $request;

	private LoggerInterface|MockObject $logger;

	/**
	 * The header values the verifier was asked about.
	 *
	 * @var array<int, string|null>
	 */
	private array $asked = [];

	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getHeader')->willReturnCallback(
			static fn (string $name): string => ($name === PortalAssertionVerifierInterface::HEADER) ? 'signed-assertion' : ''
		);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * A controller-shaped user of the trait whose verifier answers the given subject.
	 *
	 * @param string|null $subject The verified subject, or none.
	 *
	 * @return object
	 */
	private function controller(?string $subject): object {
		$verifier = $this->createMock(PortalAssertionVerifierInterface::class);
		$verifier->method('subjectOf')->willReturnCallback(
			function (?string $header) use ($subject): ?string {
				$this->asked[] = $header;
				return $subject;
			}
		);

		return new class($verifier, $this->request, $this->logger) {
			use AnswersPortalSubjects;

			/**
			 * @param PortalAssertionVerifierInterface $verifier The verifier.
			 * @param IRequest $request The request.
			 * @param LoggerInterface $logger The logger.
			 */
			public function __construct(
				private PortalAssertionVerifierInterface $verifier,
				private IRequest $request,
				private LoggerInterface $logger,
			) {
			}

			/**
			 * @param callable $action The action.
			 * @param int $status The success status.
			 *
			 * @return JSONResponse
			 */
			public function run(callable $action, int $status = 200): JSONResponse {
				return $this->asSubject($action, $status);
			}

			/**
			 * @param string $name The parameter.
			 *
			 * @return string
			 */
			public function read(string $name): string {
				return $this->param($name);
			}
		};
	}//end controller()

	/**
	 * The action runs as the subject the portal header asserts and answers with the given status.
	 *
	 * @return void
	 */
	public function testTheActionRunsAsTheAssertedSubject(): void {
		$response = $this->controller(subject: 'bsn-123')->run(static fn (string $owner): array => ['owner' => $owner], 201);

		$this->assertSame(['signed-assertion'], $this->asked);
		$this->assertSame(201, $response->getStatus());
		$this->assertSame(['owner' => 'bsn-123'], $response->getData());
	}//end testTheActionRunsAsTheAssertedSubject()

	/**
	 * Without a verified subject the action never runs and the answer is 401.
	 *
	 * @return void
	 */
	public function testWithoutASubjectTheActionDoesNotRun(): void {
		$ran = false;
		$response = $this->controller(subject: null)->run(
			static function () use (&$ran): array {
				$ran = true;
				return [];
			}
		);

		$this->assertFalse($ran);
		$this->assertSame(401, $response->getStatus());
		$this->assertSame(['error' => 'unauthenticated'], $response->getData());
	}//end testWithoutASubjectTheActionDoesNotRun()

	/**
	 * Not found answers 404, invalid input 422 with its message, anything else 500 and is logged.
	 *
	 * @return void
	 */
	public function testFailuresAreMappedToTheirStatus(): void {
		$controller = $this->controller(subject: 'bsn-123');

		$notFound = $controller->run(static fn (): array => throw new PortalNotFoundException('gone'));
		$this->assertSame(404, $notFound->getStatus());
		$this->assertSame(['error' => 'not_found'], $notFound->getData());

		$invalid = $controller->run(static fn (): array => throw new PortalInputException('Name is required.'));
		$this->assertSame(422, $invalid->getStatus());
		$this->assertSame(['error' => 'invalid', 'message' => 'Name is required.'], $invalid->getData());

		$this->logger->expects($this->once())->method('error')
			->with('OpenCatalogi: portal action failed', ['reason' => 'store down']);
		$failed = $controller->run(static fn (): array => throw new \RuntimeException('store down'));
		$this->assertSame(500, $failed->getStatus());
		$this->assertSame(['error' => 'failed'], $failed->getData());
	}//end testFailuresAreMappedToTheirStatus()

	/**
	 * A string or number parameter is answered trimmed; anything else is empty.
	 *
	 * @return void
	 */
	public function testAParameterIsReadAsATrimmedString(): void {
		$params = ['name' => '  Fietsen  ', 'page' => 3, 'tags' => ['a'], 'flag' => true];
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $name, mixed $default = null): mixed => ($params[$name] ?? $default)
		);
		$controller = $this->controller(subject: 'bsn-123');

		$this->assertSame('Fietsen', $controller->read('name'));
		$this->assertSame('3', $controller->read('page'));
		$this->assertSame('', $controller->read('tags'));
		$this->assertSame('', $controller->read('flag'));
		$this->assertSame('', $controller->read('missing'));
	}//end testAParameterIsReadAsATrimmedString()
}//end class
