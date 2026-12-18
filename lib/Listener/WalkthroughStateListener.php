<?php

/**
 * OpenCatalogi Walkthrough State Listener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Hands the OpenCatalogi SPA page the two walkthrough preferences the shell
 * reads on every page, so that page's boot burst loses two requests.
 *
 * @category Listener
 * @package  OCA\OpenCatalogi\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/retrofit-2026-05-26-preferences-api/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenCatalogi\Contract\AppIdentity;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IConfig;
use OCP\IUserSession;

/**
 * Provides `walkthrough_preferences` when the OpenCatalogi SPA page renders for a signed-in user.
 *
 * The CnAppRoot of nextcloud-vue reads `walkthrough_preferences` (`{seen,
 * progress}`, each the stored value or null) before it asks `GET
 * /api/preferences/{key}` for them; carried here, those two requests leave
 * every page's boot burst (filinq#2644, learniq#3047). That endpoint is
 * OpenRegister's AppHost GenericPreferencesController: it keeps a preference
 * as the user value `pref_` plus the key in lower case with only a-z, 0-9
 * and `-` kept, and this listener reads that same value.
 *
 * Beside them, lazily, `user_preferences` (`{values: {<stored key>: <value>}}`,
 * every `pref_` value of the user): the library answers its other preference
 * reads from it (the menu's saved views, a list's columns and manual order, a
 * page's chosen view), so those requests leave the burst too. The stored key
 * is already the key the library looks up.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/specs/retrofit-2026-05-26-preferences-api/spec.md
 */
class WalkthroughStateListener implements IEventListener {

	/**
	 * The walkthrough's `completionConfigKey` in `src/manifest.json`; its progress is this key plus `-progress`.
	 *
	 * @var string
	 */
	public const WALKTHROUGH_KEY = 'walkthrough_seen_version';

	/**
	 * Above this many bytes of stored values the page carries none (every read asks the endpoint).
	 *
	 * @var integer
	 */
	private const CARRIED_MAX_BYTES = 65536;

	/**
	 * Constructor.
	 *
	 * @param IInitialState $initialState The initial state of the page.
	 * @param IConfig       $config       Holds the per-user preferences.
	 * @param IUserSession  $userSession  Names the caller.
	 */
	public function __construct(
		private readonly IInitialState $initialState,
		private readonly IConfig $config,
		private readonly IUserSession $userSession,
	) {
	}//end __construct()

	/**
	 * Provide the preferences, lazily, on the OpenCatalogi SPA page of a signed-in user only.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/retrofit-2026-05-26-preferences-api/spec.md
	 */
	public function handle(Event $event): void {
		if (($event instanceof BeforeTemplateRenderedEvent) === false || $event->isLoggedIn() === false) {
			return;
		}

		$response = $event->getResponse();
		if ($response->getApp() !== AppIdentity::APP_ID || $response->getTemplateName() !== 'index') {
			return;
		}

		$this->initialState->provideLazyInitialState('walkthrough_preferences', fn (): ?array => $this->preferences());
		$this->initialState->provideLazyInitialState('user_preferences', fn (): ?array => $this->carriedPreferences());
	}//end handle()

	/**
	 * The two stored walkthrough preferences, `{seen, progress}`, or null with no user.
	 *
	 * @return array{seen: string|null, progress: string|null}|null The preferences, or null.
	 *
	 * @spec openspec/specs/retrofit-2026-05-26-preferences-api/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function preferences(): ?array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}

		return [
			'seen'     => $this->storedPreference(userId: $user->getUID(), key: self::WALKTHROUGH_KEY),
			'progress' => $this->storedPreference(userId: $user->getUID(), key: self::WALKTHROUGH_KEY.'-progress'),
		];
	}//end preferences()

	/**
	 * Every stored preference of the user as `{values: {<stored key>: <value>}}`, or null to carry none.
	 *
	 * `values` is a JSON object even when empty; the library only answers from
	 * an object. Null with no user, or above CARRIED_MAX_BYTES.
	 *
	 * @return array{values: object}|null The carried preferences, or null.
	 *
	 * @spec openspec/specs/retrofit-2026-05-26-preferences-api/spec.md
	 */
	public function carriedPreferences(): ?array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}

		$values = $this->storedPreferences(userId: $user->getUID());
		if (array_sum(array_map('strlen', $values)) > self::CARRIED_MAX_BYTES) {
			return null;
		}

		return ['values' => (object) $values];
	}//end carriedPreferences()

	/**
	 * The user's non-empty `pref_` values, by preference name.
	 *
	 * @param string $userId The user.
	 *
	 * @return array<string, string> The values.
	 */
	private function storedPreferences(string $userId): array {
		$values = [];
		foreach ($this->config->getUserKeys(userId: $userId, appName: AppIdentity::APP_ID) as $stored) {
			$value = $this->storedPreferenceValue(userId: $userId, stored: $stored);
			if ($value !== '') {
				$values[substr($stored, offset: 5)] = $value;
			}
		}

		return $values;
	}//end storedPreferences()

	/**
	 * The value of a stored `pref_` key of the user, or '' for any other key or an unset one.
	 *
	 * @param string $userId The user.
	 * @param string $stored The stored config key.
	 *
	 * @return string The value.
	 */
	private function storedPreferenceValue(string $userId, string $stored): string {
		if (str_starts_with($stored, 'pref_') === false) {
			return '';
		}

		return (string) $this->config->getUserValue(userId: $userId, appName: AppIdentity::APP_ID, key: $stored, default: '');
	}//end storedPreferenceValue()

	/**
	 * One stored preference of the user, under the key the preferences API stores it as, or null when unset.
	 *
	 * @param string $userId The user.
	 * @param string $key    The preference key.
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/retrofit-2026-05-26-preferences-api/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function storedPreference(string $userId, string $key): ?string {
		$stored = substr((string) preg_replace(pattern: '/[^a-z0-9-]/', replacement: '', subject: strtolower($key)), offset: 0, length: 64);
		$value  = $this->config->getUserValue(
			userId: $userId,
			appName: AppIdentity::APP_ID,
			key: 'pref_'.$stored,
			default: ''
		);
		if ($value === '') {
			return null;
		}

		return $value;
	}//end storedPreference()
}//end class
