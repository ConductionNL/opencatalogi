<?php

/**
 * Tests for WalkthroughStateListener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Listener;

use OCA\OpenCatalogi\Listener\WalkthroughStateListener;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Tests for WalkthroughStateListener.
 */
final class WalkthroughStateListenerTest extends TestCase {

	/**
	 * A config holding these stored values, keyed as the AppHost preferences endpoint stores them.
	 *
	 * @param array<string, string> $stored Stored value per key.
	 *
	 * @return IConfig The config.
	 */
	private function config(array $stored): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserKeys')->willReturnCallback(
			static function (string $uid, string $app) use ($stored): array {
				if ($app === 'opencatalogi' && $uid === 'redacteur') {
					return array_keys($stored);
				}

				return [];
			}
		);
		$config->method('getUserValue')->willReturnCallback(
			static fn (string $uid, string $app, string $key, mixed $default=''): string => ($app === 'opencatalogi' && $uid === 'redacteur') ? ($stored[$key] ?? '') : ''
		);
		return $config;
	}//end config()

	/**
	 * A session for this user, or none.
	 *
	 * @param bool $signedIn Whether someone is signed in.
	 *
	 * @return IUserSession The session.
	 */
	private function session(bool $signedIn): IUserSession {
		$session = $this->createMock(IUserSession::class);
		if ($signedIn === false) {
			$session->method('getUser')->willReturn(null);
			return $session;
		}

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('redacteur');
		$session->method('getUser')->willReturn($user);
		return $session;
	}//end session()

	/**
	 * Run the listener for one page render and collect the lazy state it provided, resolved.
	 *
	 * @param string $app      The app whose page renders.
	 * @param bool   $loggedIn Whether the page is a logged-in one.
	 * @param array<string, string> $stored Stored preference values.
	 *
	 * @return array<string, mixed> The provided state.
	 */
	private function provided(string $app, bool $loggedIn, array $stored): array {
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

		(new WalkthroughStateListener($initialState, $this->config($stored), $this->session(signedIn: true)))->handle($event);
		return $provided;
	}//end provided()

	/**
	 * OpenCatalogi's page carries both preferences; unset is null.
	 *
	 * @return void
	 */
	public function testTheSpaPageCarriesThePreferences(): void {
		$provided = $this->provided(app: 'opencatalogi', loggedIn: true, stored: ['pref_walkthroughseenversion' => '2']);
		$this->assertSame(expected: ['seen' => '2', 'progress' => null], actual: $provided['walkthrough_preferences']);
		$this->assertSame(expected: '{"values":{"walkthroughseenversion":"2"}}', actual: json_encode($provided['user_preferences']));
	}//end testTheSpaPageCarriesThePreferences()

	/**
	 * Another app's page and a public page get nothing.
	 *
	 * @return void
	 */
	public function testOtherPagesGetNothing(): void {
		$this->assertSame([], $this->provided(app: 'files', loggedIn: true, stored: []));
		$this->assertSame([], $this->provided(app: 'opencatalogi', loggedIn: false, stored: []));
	}//end testOtherPagesGetNothing()

	/**
	 * An unrelated event is ignored.
	 *
	 * @return void
	 */
	public function testAnotherEventIsIgnored(): void {
		$initialState = $this->createMock(IInitialState::class);
		$initialState->expects($this->never())->method('provideLazyInitialState');
		(new WalkthroughStateListener($initialState, $this->config([]), $this->session(signedIn: true)))->handle(new Event());
	}//end testAnotherEventIsIgnored()

	/**
	 * With nobody signed in the page carries nothing, so the shell asks as before.
	 *
	 * @return void
	 */
	public function testNoUserCarriesNothing(): void {
		$listener = new WalkthroughStateListener($this->createMock(IInitialState::class), $this->config([]), $this->session(signedIn: false));
		$this->assertNull($listener->preferences());
	}//end testNoUserCarriesNothing()

	/**
	 * The values are read under the AppHost preferences endpoint's stored key spelling.
	 *
	 * @return void
	 */
	public function testTheValuesAreReadUnderTheEndpointsStoredKeys(): void {
		$stored   = ['pref_walkthroughseenversion' => '1', 'pref_walkthroughseenversion-progress' => '{"tour":"main","step":4}'];
		$listener = new WalkthroughStateListener($this->createMock(IInitialState::class), $this->config($stored), $this->session(signedIn: true));
		$this->assertSame(['seen' => '1', 'progress' => '{"tour":"main","step":4}'], $listener->preferences());
	}//end testTheValuesAreReadUnderTheEndpointsStoredKeys()

	/**
	 * Every stored `pref_` value is carried under its stored key; other keys and empty values are not.
	 *
	 * @return void
	 */
	public function testThePageCarriesEveryStoredPreference(): void {
		$stored   = ['pref_columnspublications' => '{"columns":["title"]}', 'pref_cnsavedviewmenu' => '[]', 'pref_emptied' => '', 'other' => 'x'];
		$listener = new WalkthroughStateListener(
			initialState: $this->createMock(originalClassName: IInitialState::class),
			config: $this->config(stored: $stored),
			userSession: $this->session(signedIn: true)
		);
		$this->assertSame(
			expected: '{"values":{"columnspublications":"{\\"columns\\":[\\"title\\"]}","cnsavedviewmenu":"[]"}}',
			actual: json_encode($listener->carriedPreferences())
		);
	}//end testThePageCarriesEveryStoredPreference()

	/**
	 * Values summing to exactly the byte limit are still carried; one byte more carries nothing.
	 *
	 * @return void
	 */
	public function testThePageCarriesPreferencesUpToTheByteLimit(): void {
		$carry = function (int $second): ?array {
			$stored = ['pref_a' => str_repeat('x', 60000), 'pref_b' => str_repeat('y', $second)];
			return (new WalkthroughStateListener(
				initialState: $this->createMock(originalClassName: IInitialState::class),
				config: $this->config(stored: $stored),
				userSession: $this->session(signedIn: true)
			))->carriedPreferences();
		};

		$this->assertNotNull(actual: $carry(5536));
		$this->assertNull(actual: $carry(5537));

	}//end testThePageCarriesPreferencesUpToTheByteLimit()

	/**
	 * Nothing stored carries an empty object; too much or no user carries nothing.
	 *
	 * @return void
	 */
	public function testEmptyLargeAndSignedOutPreferences(): void {
		$empty = new WalkthroughStateListener(
			initialState: $this->createMock(originalClassName: IInitialState::class),
			config: $this->config(stored: []),
			userSession: $this->session(signedIn: true)
		);
		$this->assertSame(expected: '{"values":{}}', actual: json_encode($empty->carriedPreferences()));

		$large = new WalkthroughStateListener(
			initialState: $this->createMock(originalClassName: IInitialState::class),
			config: $this->config(stored: ['pref_a' => str_repeat('x', 40000), 'pref_b' => str_repeat('y', 40000)]),
			userSession: $this->session(signedIn: true)
		);
		$this->assertNull(actual: $large->carriedPreferences());

		$none = new WalkthroughStateListener(
			initialState: $this->createMock(originalClassName: IInitialState::class),
			config: $this->config(stored: []),
			userSession: $this->session(signedIn: false)
		);
		$this->assertNull(actual: $none->carriedPreferences());
	}//end testEmptyLargeAndSignedOutPreferences()

	/**
	 * Only the SPA index render carries them.
	 *
	 * @return void
	 */
	public function testAnotherTemplateGetsNothing(): void {
		$initialState = $this->createMock(IInitialState::class);
		$initialState->expects($this->never())->method('provideLazyInitialState');
		$response = $this->createMock(TemplateResponse::class);
		$response->method('getApp')->willReturn('opencatalogi');
		$response->method('getTemplateName')->willReturn('public');
		$event = $this->createMock(BeforeTemplateRenderedEvent::class);
		$event->method('isLoggedIn')->willReturn(true);
		$event->method('getResponse')->willReturn($response);
		(new WalkthroughStateListener($initialState, $this->config([]), $this->session(signedIn: true)))->handle($event);
	}//end testAnotherTemplateGetsNothing()

	/**
	 * The key is the manifest's walkthrough completion key.
	 *
	 * @return void
	 */
	public function testTheKeyIsTheManifestsCompletionKey(): void {
		$manifest = json_decode((string)file_get_contents(__DIR__.'/../../../src/manifest.json'), true);
		$this->assertSame($manifest['walkthrough']['completionConfigKey'], WalkthroughStateListener::WALKTHROUGH_KEY);
	}//end testTheKeyIsTheManifestsCompletionKey()
}//end class
