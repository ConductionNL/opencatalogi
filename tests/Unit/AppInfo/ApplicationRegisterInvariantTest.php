<?php

/**
 * Pins the load-order invariant that keeps OpenCatalogi's register() safe
 * WITHOUT an autoloader prelude.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * THE HAZARD
 *
 * OC_App::getEnabledApps() sort()s the app list, and Coordinator::registerApps()
 * calls registerAutoloading() then register() one app at a time. `opencatalogi`
 * sorts before `openregister`, so Application::register() runs BEFORE the
 * OCA\OpenRegister\ prefix is on the autoloader. Anything there that actually
 * RESOLVES an OpenRegister class therefore answers wrongly on a perfectly
 * healthy instance. nldesign measured exactly that: a class_exists() probe at
 * register() time returned FALSE, its listener never registered, and federated
 * config sharing silently did nothing — with no error anywhere.
 *
 * WHY A TEST INSTEAD OF A PRELUDE
 *
 * opencatalogi#812 proposed calling \OC_App::registerAutoloading('openregister')
 * at the top of register(). Measured against this app, that prelude bought
 * nothing and cost three things:
 *
 *   - There is no live defect to fix here. This app calls class_exists() zero
 *     times in lib/ and src/; every OpenRegister reference in register() is
 *     either `Foo::class` on an imported name — a COMPILE-TIME STRING that
 *     never triggers the autoloader, because `use` is an alias and not a load —
 *     or a `new Generic*Controller(...)` inside a `static function ($c)` service
 *     closure that only runs at request time.
 *   - It cannot land without waiving a CORRECT finding: \OC_App is a private
 *     legacy class with no OCP equivalent (IAppManager offers only loadApp(),
 *     which boots the app too early and the prelude rightly rejected), so
 *     PHPMD's StaticAccess is genuine.
 *   - It added 4 untested statements and dropped the coverage ratchet by 0.02%.
 *
 * docudesk reached the same conclusion independently and closed its identical
 * PR (#390) in favour of pinning the invariant (#420). This is opencatalogi's
 * equivalent.
 *
 * So the property worth protecting is not "the autoloader was primed" — it is
 * "register() never needs the autoloader". That is what these tests assert, and
 * they are the thing that would go red if someone later added the probe that
 * broke nldesign.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\AppInfo;

use PHPUnit\Framework\TestCase;

/**
 * Asserts Application::register() resolves no OpenRegister class eagerly.
 */
class ApplicationRegisterInvariantTest extends TestCase {

	/**
	 * Absolute path to the file under inspection.
	 *
	 * @var string
	 */
	private const APPLICATION_PHP = __DIR__ . '/../../../lib/AppInfo/Application.php';

	/**
	 * Glob of the per-component registrars that Application::register() delegates to.
	 *
	 * @var string
	 */
	private const REGISTRARS_GLOB = __DIR__ . '/../../../lib/*/*Registrar.php';

	/**
	 * Read Application.php.
	 *
	 * The file is inspected as SOURCE rather than reflected over, deliberately:
	 * the invariant is about what the method would do at a moment when the
	 * OpenRegister autoloader is not yet registered, and a unit run cannot
	 * reproduce that moment. Reflection would also force the very resolution
	 * the invariant forbids.
	 *
	 * @param string $file The file to read, Application.php by default.
	 *
	 * @return string
	 */
	private function source(string $file = self::APPLICATION_PHP): string {
		$path = realpath($file);
		$this->assertNotFalse($path, $file . ' must exist');

		$src = file_get_contents($path);
		$this->assertIsString($src);
		// Positive control on the reader itself: an empty or truncated read
		// would make every assertion below pass vacuously.
		$this->assertStringContainsString(
			'public function register(',
			$src,
			'read ' . basename($file) . ' but found no register(): the reader is broken, so any pass below would be meaningless'
		);

		return $src;
	}//end source()

	/**
	 * The registrars Application::register() delegates to.
	 *
	 * @return array<string, string> Class short name => absolute path.
	 */
	private function registrars(): array {
		$files = glob(self::REGISTRARS_GLOB);
		$this->assertIsArray($files);
		$this->assertNotEmpty($files, 'no lib/*/*Registrar.php found: the glob no longer watches anything');

		$registrars = [];
		foreach ($files as $file) {
			$registrars[basename($file, '.php')] = $file;
		}

		return $registrars;
	}//end registrars()

	/**
	 * Extract the body of a method by brace matching.
	 *
	 * @param string $src Full file source.
	 * @param string $signature The method signature to find.
	 *
	 * @return string The method body.
	 */
	private function methodBody(string $src, string $signature): string {
		$start = strpos($src, $signature);
		$this->assertNotFalse($start, $signature . ' not found in Application.php');

		$open = strpos($src, '{', $start);
		$this->assertNotFalse($open, 'no opening brace after ' . $signature);

		$depth = 0;
		$len = strlen($src);
		for ($i = $open; $i < $len; $i++) {
			if ($src[$i] === '{') {
				$depth++;
			} elseif ($src[$i] === '}') {
				$depth--;
				if ($depth === 0) {
					return substr($src, $open, ($i - $open + 1));
				}
			}
		}

		$this->fail('unbalanced braces while extracting ' . $signature);

	}//end methodBody()

	/**
	 * The body of a ListenerRegistrar helper, after asserting register() calls it.
	 *
	 * @param string $helper The private helper's name.
	 *
	 * @return string The helper's body.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size
	 */
	private function listenerRegistrarHelperBody(string $helper): string {
		$src = $this->source(file: $this->registrars()['ListenerRegistrar']);
		$this->assertStringContainsString(
			needle: '$this->' . $helper . '(context: $context);',
			haystack: $this->methodBody(src: $src, signature: 'public function register('),
			message: 'ListenerRegistrar::register() must call ' . $helper . '()'
		);

		return $this->methodBody(src: $src, signature: 'private function ' . $helper . '(');
	}//end listenerRegistrarHelperBody()

	/**
	 * register() must not probe for a class.
	 *
	 * This is the nldesign defect in one line. A class_exists() /
	 * interface_exists() / enum_exists() call against an OCA\OpenRegister\*
	 * name answers FALSE at register() time on a healthy instance, and the
	 * `false` branch is silent by construction.
	 *
	 * @return void
	 */
	public function testRegisterDoesNotProbeForClasses(): void {
		$files = array_merge([self::APPLICATION_PHP], array_values($this->registrars()));
		foreach ($files as $file) {
			$this->assertRegisterDoesNotProbe($this->methodBody($this->source($file), 'public function register('));
		}

	}//end testRegisterDoesNotProbeForClasses()

	/**
	 * Assert one register() body calls no class probe.
	 *
	 * @param string $body The register() body.
	 *
	 * @return void
	 */
	private function assertRegisterDoesNotProbe(string $body): void {
		foreach (['class_exists', 'interface_exists', 'enum_exists'] as $probe) {
			$this->assertStringNotContainsString(
				$probe . '(',
				$body,
				"A register() method calls {$probe}(). At register() time the OCA\\OpenRegister\\ "
				. 'prefix is not on the autoloader yet — `opencatalogi` sorts before `openregister` — so '
				. 'this answers FALSE on a healthy instance and whatever it guards is silently skipped. '
				. "Move the check to boot(), which runs after every app's register() has completed."
			);
		}

	}//end assertRegisterDoesNotProbe()

	/**
	 * register() must not eagerly construct an OpenRegister class.
	 *
	 * `new OCA\OpenRegister\...` at statement level would resolve the class
	 * immediately. The four AppHost generics this app binds are constructed
	 * INSIDE service closures, which the container only invokes at request
	 * time — long after every app has registered. This test pins that
	 * containment: it requires each construction to be preceded, within the
	 * same method, by a closure opener.
	 *
	 * @return void
	 */
	public function testOpenRegisterClassesAreOnlyConstructedInsideClosures(): void {
		$src      = $this->source();
		$register = $this->methodBody(src: $src, signature: 'public function register(');
		$body     = $register;
		// The generics are bound through two helpers of register(); watch their bodies too.
		foreach (['registerAppHostObservability', 'registerAppHostPages'] as $helper) {
			$this->assertStringContainsString(
				needle: '$this->' . $helper . '(context: $context);',
				haystack: $register,
				message: 'register() must call ' . $helper . '()'
			);
			$body .= $this->methodBody(src: $src, signature: 'private function ' . $helper . '(');
		}

		$matches = [];
		preg_match_all('/\bnew\s+(Generic[A-Za-z]*Controller)\s*\(/', $body, $matches, PREG_OFFSET_CAPTURE);

		// The app does bind AppHost generics; if this ever finds none, the test
		// has stopped watching anything and must be revisited rather than
		// quietly passing.
		$this->assertNotEmpty(
			$matches[1],
			'no `new Generic*Controller(` found in register() — this test no longer guards anything'
		);

		foreach ($matches[1] as $match) {
			[$name, $offset] = $match;
			$preceding = substr($body, 0, $offset);
			$closureAt = strrpos($preceding, 'static function');

			$this->assertNotFalse(
				$closureAt,
				"`new {$name}(` in register() is not inside a service closure. Constructing an "
				. 'OCA\\OpenRegister class at register() time resolves it before the OpenRegister '
				. 'autoloader is registered. Keep it inside the `static function ($c)` passed to '
				. 'registerService(), which the container only calls at request time.'
			);
		}

	}//end testOpenRegisterClassesAreOnlyConstructedInsideClosures()

	/**
	 * The AppHost service KEYS must stay plain strings.
	 *
	 * `registerService('OCA\\OpenRegister\\...', ...)` with a quoted key is
	 * inert text. Rewriting it to `SomeOpenRegisterClass::class` would look
	 * tidier and would still be a compile-time string — but importing the class
	 * to do so invites the next author to dereference it. Asserting the keys
	 * stay quoted keeps the boundary obvious.
	 *
	 * @return void
	 */
	public function testAppHostServiceKeysAreStringLiterals(): void {
		$body = $this->methodBody($this->source($this->registrars()['McpRegistrar']), 'public function register(');

		$this->assertMatchesRegularExpression(
			'/registerServiceAlias\(\s*\'OCA\\\\\\\\OpenRegister\\\\\\\\Mcp\\\\\\\\IMcpScannableServices::opencatalogi\'/',
			$body,
			'the MCP scannable-services alias key must stay a quoted string: OpenRegister\'s attribute scanner '
			. 'enumerates it by name, and it must not become a resolved class reference at register() time'
		);

	}//end testAppHostServiceKeysAreStringLiterals()

	/**
	 * Application::register() hands the context to every component registrar.
	 *
	 * A registrar that exists but is never called registers nothing, and its
	 * listeners, widgets and bindings silently disappear.
	 *
	 * @return void
	 */
	public function testRegisterCallsEveryComponentRegistrar(): void {
		$body = $this->methodBody($this->source(), 'public function register(');

		foreach (array_keys($this->registrars()) as $registrar) {
			$this->assertMatchesRegularExpression(
				'/\(new ' . $registrar . '\([^)]*\)\)->register\(\$context\);/',
				$body,
				"Application::register() does not call {$registrar}, so nothing it registers is registered"
			);
		}

	}//end testRegisterCallsEveryComponentRegistrar()
	/**
	 * The single-lawful-value fill is subscribed to the pre-save create event by
	 * name, through a registrar register() calls (woo-metadata-suggestions REQ-WMS-004).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-a-field-with-one-lawful-value-for-this-officer-fills-itself-req-wms-004
	 */
	public function testTheSingleLawfulValueFillIsSubscribedToThePreSaveCreate(): void {
		$registrars = $this->registrars();
		$this->assertArrayHasKey('ListenerRegistrar', $registrars);
		$body = $this->listenerRegistrarHelperBody(helper: 'registerPublicationChecks');

		$this->assertStringContainsString(
			'registerEventListener(ObjectCreatingEvent::class, SingleLawfulValueListener::class);',
			$body,
			'ListenerRegistrar::register() does not subscribe SingleLawfulValueListener to ObjectCreatingEvent, so nothing fills itself'
		);
		$this->assertMatchesRegularExpression(
			'/\(new ListenerRegistrar\(\)\)->register\(\$context\);/',
			$this->methodBody($this->source(), 'public function register(')
		);

	}//end testTheSingleLawfulValueFillIsSubscribedToThePreSaveCreate()

	/**
	 * The read-only guard of the Woo request schema listens on OpenRegister's real pre-save events.
	 *
	 * A listener on an event OpenRegister never dispatches, or on the post-save
	 * events, refuses nothing: the write would already have happened.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-request-intake-hands-over-to-dossiq/tasks.md#task-4.1
	 */
	public function testTheWooRequestReadOnlyGuardListensOnTheRealPreSaveEvents(): void {
		$src = $this->source($this->registrars()['ListenerRegistrar']);
		$this->assertStringContainsString(
			'$this->registerWriteGuards(context: $context);',
			$this->methodBody($src, 'public function register('),
			'register() must register the write guards'
		);
		$body = $this->methodBody($src, 'private function registerWriteGuards(');

		foreach (['ObjectCreatingEvent', 'ObjectUpdatingEvent'] as $event) {
			$this->assertMatchesRegularExpression(
				'/registerEventListener\(\s*' . $event . '::class,\s*HandedOverRecordsListener::class\s*\)/',
				$body,
				'the Woo request read-only guard must listen on ' . $event
			);
			$this->assertStringContainsString('use OCA\\OpenRegister\\Event\\' . $event . ';', $src, $event . ' must be OpenRegister\'s own event');
		}

		$this->assertDoesNotMatchRegularExpression(
			'/registerEventListener\(\s*Object(Created|Updated)Event::class,\s*HandedOverRecordsListener::class/',
			$body,
			'on a post-save event the guard would refuse a write that already happened'
		);
	}//end testTheWooRequestReadOnlyGuardListensOnTheRealPreSaveEvents()

	/**
	 * The Woo request routes are guarded by the hand-over middleware.
	 *
	 * Without it the routes keep answering without dossiq and keep changing
	 * requests that moved to dossiq.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-request-intake-hands-over-to-dossiq/tasks.md#task-5.1
	 */
	public function testTheWooRequestRoutesAreGuardedByTheHandoverMiddleware(): void {
		$this->assertMatchesRegularExpression(
			'/registerMiddleware\(\s*HandoverMiddleware::class\s*\)/',
			$this->methodBody($this->source($this->registrars()['MiddlewareRegistrar']), 'public function register('),
			'MiddlewareRegistrar::register() must register HandoverMiddleware'
		);
	}//end testTheWooRequestRoutesAreGuardedByTheHandoverMiddleware()

	/**
	 * The listener that writes a publication's public and officer pages runs on every create (REQ-PTS-001).
	 *
	 * @return void
	 */
	public function testThePublicationLinksListenerIsRegistered(): void {
		$pairs   = [];
		$context = $this->createMock(\OCP\AppFramework\Bootstrap\IRegistrationContext::class);
		$context->method('registerEventListener')->willReturnCallback(
			static function (string $event, string $listener) use (&$pairs): void {
				$pairs[] = [$event, $listener];
			}
		);

		(new \OCA\OpenCatalogi\Listener\ListenerRegistrar())->register($context);

		$this->assertContains(
			['OCA\OpenRegister\Event\ObjectCreatingEvent', \OCA\OpenCatalogi\Listener\PublicationLinksListener::class],
			$pairs
		);
		$this->assertStringContainsString('(new ListenerRegistrar())->register($context);', $this->methodBody($this->source(), 'public function register('));
	}//end testThePublicationLinksListenerIsRegistered()

	/**
	 * Application::register() subscribes the DiWoo completeness listener to both pre-save events.
	 *
	 * Without it on ObjectCreatingEvent, a new Woo publication goes public with its
	 * mandatory metadata missing; without it on ObjectUpdatingEvent, an edit does
	 * (REQ-DWP-003). Recorded through the context register() is handed, so the
	 * registrar it delegates to is followed as Nextcloud follows it.
	 *
	 * @return void
	 */
	public function testTheDiwooCompletenessListenerIsRegisteredOnBothPreSaveEvents(): void {
		$listeners = [];
		$context = $this->createMock(\OCP\AppFramework\Bootstrap\IRegistrationContext::class);
		$context->method('registerEventListener')->willReturnCallback(
			static function (string $event, string $listener) use (&$listeners): void {
				$listeners[$listener][] = $event;
			}
		);

		$application = (new \ReflectionClass(\OCA\OpenCatalogi\AppInfo\Application::class))->newInstanceWithoutConstructor();
		$application->register($context);

		$this->assertSame(
			['OCA\\OpenRegister\\Event\\ObjectCreatingEvent', 'OCA\\OpenRegister\\Event\\ObjectUpdatingEvent'],
			($listeners[\OCA\OpenCatalogi\Listener\DiwooCompletenessListener::class] ?? [])
		);

	}//end testTheDiwooCompletenessListenerIsRegisteredOnBothPreSaveEvents()

	/**
	 * register() subscribes the archive hotspot listener before and after a save (REQ-THA-001).
	 *
	 * @return void
	 */
	public function testTheThemeHotspotListenerIsRegisteredBeforeAndAfterTheSave(): void {
		$listeners = [];
		$context = $this->createMock(originalClassName: \OCP\AppFramework\Bootstrap\IRegistrationContext::class);
		$context->method('registerEventListener')->willReturnCallback(
			static function (string $event, string $listener) use (&$listeners): void {
				$listeners[$listener][] = $event;
			}
		);

		$application = (new \ReflectionClass(objectOrClass: \OCA\OpenCatalogi\AppInfo\Application::class))->newInstanceWithoutConstructor();
		$application->register(context: $context);

		$this->assertSame(
			expected: ['OCA\\OpenRegister\\Event\\ObjectCreatingEvent', 'OCA\\OpenRegister\\Event\\ObjectUpdatingEvent'],
			actual: ($listeners[\OCA\OpenCatalogi\Listener\ThemeHotspotGuard::class] ?? [])
		);
		$this->assertSame(
			expected: ['OCA\\OpenRegister\\Event\\ObjectCreatedEvent', 'OCA\\OpenRegister\\Event\\ObjectUpdatedEvent'],
			actual: ($listeners[\OCA\OpenCatalogi\Listener\ThemeHotspotAudit::class] ?? [])
		);
	}//end testTheThemeHotspotListenerIsRegisteredBeforeAndAfterTheSave()

	/**
	 * register() subscribes the value-list choice guard on both pre-save events (REQ-WVL-001).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/tasks.md#task-1.1
	 */
	public function testTheValueListChoiceGuardListensOnBothPreSaveEvents(): void {
		$listeners = [];
		$context = $this->createMock(originalClassName: \OCP\AppFramework\Bootstrap\IRegistrationContext::class);
		$context->method('registerEventListener')->willReturnCallback(
			static function (string $event, string $listener) use (&$listeners): void {
				$listeners[$listener][] = $event;
			}
		);

		$application = (new \ReflectionClass(objectOrClass: \OCA\OpenCatalogi\AppInfo\Application::class))->newInstanceWithoutConstructor();
		$application->register(context: $context);

		$this->assertSame(
			expected: ['OCA\\OpenRegister\\Event\\ObjectCreatingEvent', 'OCA\\OpenRegister\\Event\\ObjectUpdatingEvent'],
			actual: ($listeners[\OCA\OpenCatalogi\Listener\ValueListChoiceListener::class] ?? [])
		);
	}//end testTheValueListChoiceGuardListensOnBothPreSaveEvents()

	/**
	 * register() subscribes the publication version listener before an update is written (REQ-PWA-001).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-1.2
	 */
	public function testThePublicationVersionListenerIsRegisteredBeforeAnUpdate(): void {
		$listeners = [];
		$context = $this->createMock(originalClassName: \OCP\AppFramework\Bootstrap\IRegistrationContext::class);
		$context->method('registerEventListener')->willReturnCallback(
			static function (string $event, string $listener) use (&$listeners): void {
				$listeners[$listener][] = $event;
			}
		);

		$application = (new \ReflectionClass(objectOrClass: \OCA\OpenCatalogi\AppInfo\Application::class))->newInstanceWithoutConstructor();
		$application->register(context: $context);

		$this->assertSame(
			expected: ['OCA\\OpenRegister\\Event\\ObjectUpdatingEvent'],
			actual: ($listeners[\OCA\OpenCatalogi\Listener\PublicationVersionListener::class] ?? [])
		);
	}//end testThePublicationVersionListenerIsRegisteredBeforeAnUpdate()

	/**
	 * The no-index middleware is registered, so officer responses carry noindex (REQ-WAB-003).
	 *
	 * @return void
	 */
	public function testRegisterRegistersTheNoIndexMiddleware(): void {
		$file = $this->registrars()['MiddlewareRegistrar'] ?? null;
		$this->assertIsString($file, 'lib/Middleware/MiddlewareRegistrar.php must exist');

		$body = $this->methodBody($this->source($file), 'public function register(');

		$this->assertStringContainsString(
			'$context->registerMiddleware(NoIndexMiddleware::class);',
			$body,
			'MiddlewareRegistrar::register() does not register NoIndexMiddleware, so officer responses are not marked noindex'
		);

	}//end testRegisterRegistersTheNoIndexMiddleware()

	/**
	 * register() subscribes the batch review listener to OpenRegister's task terminal event,
	 * by name and unconditionally (woo-review-surface REQ-WRV-002).
	 *
	 * The event class is named, never probed: at register() time the OpenRegister
	 * prefix is not on the autoloader yet, and a probe would silently drop the
	 * subscription, leaving a rejected review task without effect on its batch.
	 *
	 * @return void
	 */
	public function testRegisterSubscribesTheBatchReviewListener(): void {
		$body = $this->listenerRegistrarHelperBody(helper: 'registerPublicationChecks');

		$this->assertStringContainsString(
			'registerEventListener(TaskTerminalEvent::class, BatchReviewTaskListener::class)',
			$body,
			'ListenerRegistrar::register() does not subscribe BatchReviewTaskListener to TaskTerminalEvent'
		);

	}//end testRegisterSubscribesTheBatchReviewListener()

	/**
	 * register() subscribes both capability listeners to OpenRegister's real events (REQ-WAB-004).
	 *
	 * @return void
	 */
	public function testRegisterSubscribesTheCapabilityListeners(): void {
		$pairs   = [];
		$context = $this->createMock(\OCP\AppFramework\Bootstrap\IRegistrationContext::class);
		$context->method('registerEventListener')->willReturnCallback(
			static function (string $event, string $listener) use (&$pairs): void {
				$pairs[] = [$event, $listener];
			}
		);

		$application = (new \ReflectionClass(\OCA\OpenCatalogi\AppInfo\Application::class))->newInstanceWithoutConstructor();
		$application->register($context);

		$this->assertContains(
			['OCA\\OpenRegister\\Event\\PermissionsDeclaringEvent', \OCA\OpenCatalogi\Listener\CapabilityDeclarationListener::class],
			$pairs
		);
		$this->assertContains(
			['OCA\\OpenRegister\\Event\\CustomScopeEvaluatingEvent', \OCA\OpenCatalogi\Listener\CapabilityScopeListener::class],
			$pairs
		);

	}//end testRegisterSubscribesTheCapabilityListeners()
}//end class
