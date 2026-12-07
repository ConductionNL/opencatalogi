<?php

/**
 * Tests for SetupStatusStateListener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/first-time-setup/spec.md#requirement-setup-server-contract-endpoints-onb-005
 */

declare(strict_types=1);

namespace Unit\Listener;

use OCA\OpenCatalogi\Controller\Setup\SetupStatusReport;
use OCA\OpenCatalogi\Listener\SetupStatusStateListener;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The SPA page of a signed-in user carries the setup status the endpoint answers.
 */
final class SetupStatusStateListenerTest extends TestCase {

	/**
	 * A user session, signed in or not.
	 *
	 * @param bool $signedIn Whether a user is signed in.
	 *
	 * @return IUserSession
	 */
	private function session(bool $signedIn): IUserSession {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($signedIn === true ? $this->createMock(IUser::class) : null);
		return $session;
	}//end session()

	/**
	 * A container whose report answers the payload, or throws when it is null.
	 *
	 * @param array<string, mixed>|null $payload The report's payload, or null to fail.
	 *
	 * @return ContainerInterface
	 */
	private function container(?array $payload): ContainerInterface {
		$report = $this->createMock(SetupStatusReport::class);
		if ($payload === null) {
			$report->method('payload')->willThrowException(new RuntimeException('OpenRegister is not installed'));
		} else {
			$report->method('payload')->willReturn($payload);
		}

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(SetupStatusReport::class)->willReturn($report);
		return $container;
	}//end container()

	/**
	 * Run the listener for one page render and collect the lazy state it provided, resolved.
	 *
	 * @param string                    $app      The app whose page renders.
	 * @param bool                      $loggedIn Whether the page is a logged-in one.
	 * @param array<string, mixed>|null $payload  The report's payload, or null to fail.
	 *
	 * @return array<string, mixed> The provided state.
	 */
	private function provided(string $app, bool $loggedIn, ?array $payload): array {
		$provided     = [];
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideLazyInitialState')->willReturnCallback(
			static function (string $key, \Closure $data) use (&$provided): void {
				$provided[$key] = $data();
			}
		);
		$response = $this->createMock(TemplateResponse::class);
		$response->method('getApp')->willReturn($app);
		$response->method('getTemplateName')->willReturn('index');
		$event = $this->createMock(BeforeTemplateRenderedEvent::class);
		$event->method('isLoggedIn')->willReturn($loggedIn);
		$event->method('getResponse')->willReturn($response);

		$listener = new SetupStatusStateListener(
			$initialState,
			$this->session(signedIn: true),
			$this->container($payload),
			$this->createMock(LoggerInterface::class)
		);
		$listener->handle($event);
		return $provided;
	}//end provided()

	/**
	 * OpenCatalogi's page carries the endpoint's payload under setup_status.
	 *
	 * @return void
	 */
	public function testTheSpaPageCarriesTheStatus(): void {
		$payload = ['version' => 3, 'completed' => true, 'registersReady' => true, 'datasets' => [], 'steps' => ['welcome' => ['done' => true]]];
		$this->assertSame(['setup_status' => $payload], $this->provided(app: 'opencatalogi', loggedIn: true, payload: $payload));
	}//end testTheSpaPageCarriesTheStatus()

	/**
	 * Another app's page and a public page get nothing.
	 *
	 * @return void
	 */
	public function testOtherPagesGetNothing(): void {
		$this->assertSame([], $this->provided(app: 'files', loggedIn: true, payload: ['completed' => true]));
		$this->assertSame([], $this->provided(app: 'opencatalogi', loggedIn: false, payload: ['completed' => true]));
	}//end testOtherPagesGetNothing()

	/**
	 * A report that cannot be built carries null, so the shell asks the endpoint as before.
	 *
	 * @return void
	 */
	public function testAFailingReportCarriesNull(): void {
		$this->assertSame(['setup_status' => null], $this->provided(app: 'opencatalogi', loggedIn: true, payload: null));
	}//end testAFailingReportCarriesNull()

	/**
	 * With nobody signed in the status is null and the report is never built.
	 *
	 * @return void
	 */
	public function testNoUserCarriesNothing(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');
		$listener = new SetupStatusStateListener(
			$this->createMock(IInitialState::class),
			$this->session(signedIn: false),
			$container,
			$this->createMock(LoggerInterface::class)
		);
		$this->assertNull($listener->status());
	}//end testNoUserCarriesNothing()

	/**
	 * An unrelated event is ignored.
	 *
	 * @return void
	 */
	public function testAnotherEventIsIgnored(): void {
		$initialState = $this->createMock(IInitialState::class);
		$initialState->expects($this->never())->method('provideLazyInitialState');
		$listener = new SetupStatusStateListener(
			$initialState,
			$this->session(signedIn: true),
			$this->createMock(ContainerInterface::class),
			$this->createMock(LoggerInterface::class)
		);
		$listener->handle(new Event());
	}//end testAnotherEventIsIgnored()
}//end class
