<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/first-time-setup/spec.md#requirement-setup-server-contract-endpoints-onb-005
 */

declare(strict_types=1);

namespace Unit\Controller\Setup;

use OCA\OpenCatalogi\Controller\Setup\SetupStatusReport;
use OCA\OpenCatalogi\Controller\Setup\SetupStatusStateListener;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The SPA page carries the setup status, so the app shell does not ask GET /api/setup/status.
 */
class SetupStatusStateListenerTest extends TestCase
{

    /**
     * The setup report the listener reads.
     *
     * @var SetupStatusReport&MockObject
     */
    private SetupStatusReport&MockObject $setupStatus;

    /**
     * Key/closure pairs passed to provideLazyInitialState().
     *
     * @var array<string, callable>
     */
    private array $provided = [];

    /**
     * The listener under test.
     *
     * @var SetupStatusStateListener
     */
    private SetupStatusStateListener $listener;

    /**
     * Build the listener with a recording initial state.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setupStatus = $this->createMock(originalClassName: SetupStatusReport::class);
        $state = $this->createMock(originalClassName: IInitialState::class);
        $state->method('provideLazyInitialState')->willReturnCallback(
            function (string $key, callable $closure): void {
                $this->provided[$key] = $closure;
            }
        );
        $this->listener = new SetupStatusStateListener(initialState: $state, setupStatus: $this->setupStatus);

    }//end setUp()

    /**
     * The render event of a template.
     *
     * @param string $app      The app.
     * @param string $template The template name.
     * @param bool   $loggedIn Whether a user is signed in.
     *
     * @return BeforeTemplateRenderedEvent
     */
    private static function render(string $app, string $template, bool $loggedIn=true): BeforeTemplateRenderedEvent
    {
        return new BeforeTemplateRenderedEvent($loggedIn, new TemplateResponse($app, $template));

    }//end render()

    /**
     * The page carries the setup report, computed only when the page renders its state.
     *
     * @return void
     */
    public function testCarriesTheSetupStatusLazily(): void
    {
        $this->setupStatus->expects($this->once())->method('payload')->willReturn(['version' => 3, 'completed' => true, 'steps' => []]);

        $this->listener->handle(event: self::render(app: 'opencatalogi', template: 'index'));

        $this->assertArrayHasKey(key: 'setup_status', array: $this->provided);
        $this->assertSame(expected: ['version' => 3, 'completed' => true, 'steps' => []], actual: ($this->provided['setup_status'])());

    }//end testCarriesTheSetupStatusLazily()

    /**
     * A failing setup report gives null, so the shell asks the endpoint itself.
     *
     * @return void
     */
    public function testGivesNullWhenTheReportFails(): void
    {
        $this->setupStatus->method('payload')->willThrowException(new RuntimeException('register gone'));

        $this->listener->handle(event: self::render(app: 'opencatalogi', template: 'index'));

        $this->assertNull(actual: ($this->provided['setup_status'])());

    }//end testGivesNullWhenTheReportFails()

    /**
     * Other templates, other apps and anonymous renders get nothing.
     *
     * @return void
     */
    public function testIgnoresOtherTemplatesAppsAndAnonymousPages(): void
    {
        $this->setupStatus->expects($this->never())->method('payload');

        $this->listener->handle(event: self::render(app: 'opencatalogi', template: 'public'));
        $this->listener->handle(event: self::render(app: 'files', template: 'index'));
        $this->listener->handle(event: self::render(app: 'opencatalogi', template: 'index', loggedIn: false));

        $this->assertSame(expected: [], actual: $this->provided);

    }//end testIgnoresOtherTemplatesAppsAndAnonymousPages()
}//end class
