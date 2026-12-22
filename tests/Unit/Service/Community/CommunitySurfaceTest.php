<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service\Community;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use OCA\OpenCatalogi\Contract\StatusChange;
use OCA\OpenCatalogi\Service\Community\AtomFeedService;
use OCA\OpenCatalogi\Service\Community\BannerService;
use OCA\OpenCatalogi\Service\Community\NoticeBoardService;
use OCA\OpenCatalogi\Service\Community\StatusPageService;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the public and community surface.
 *
 * @covers \OCA\OpenCatalogi\Service\Community\StatusPageService
 * @covers \OCA\OpenCatalogi\Service\Community\BannerService
 * @covers \OCA\OpenCatalogi\Service\Community\NoticeBoardService
 * @covers \OCA\OpenCatalogi\Service\Community\AtomFeedService
 * @uses \OCA\OpenCatalogi\Service\Publication\PublicationRuleService
 * @uses   \OCA\OpenCatalogi\Service\PublicationDates
 */
class CommunitySurfaceTest extends TestCase {

	private StatusPageService $status;
	private BannerService $banners;
	private NoticeBoardService $notices;
	private AtomFeedService $feed;

	protected function setUp(): void {
		$this->status = new StatusPageService();
		$this->banners = new BannerService();
		$this->notices = new NoticeBoardService();
		$this->feed = new AtomFeedService($this->notices);

	}//end setUp()

	/**
	 * A moment.
	 *
	 * @param string $when The moment.
	 *
	 * @return DateTimeImmutable
	 */
	private function at(string $when): DateTimeImmutable {
		return new DateTimeImmutable($when, new DateTimeZone('UTC'));
	}//end at()

	/**
	 * A state change set by the administrator.
	 *
	 * @param string $component The component.
	 * @param string $state The state.
	 * @param string $message The message.
	 *
	 * @return StatusChange
	 */
	private function change(string $component, string $state, string $message): StatusChange {
		$change = new StatusChange();
		$change->component = $component;
		$change->state = $state;
		$change->message = $message;
		$change->setBy = 'beheerder';

		return $change;
	}//end change()

	public function testAReaderSeesWhatIsDownWithItsMessage(): void {
		$page = $this->status->render(
			components: [
				$this->status->setState(
					change: $this->change(component: 'DigiD', state: 'unavailable', message: 'Inloggen met DigiD werkt tijdelijk niet.'),
					now: $this->at('2026-09-18T09:00:00+00:00')
				),
			],
			stalenessHours: 24,
			now: $this->at('2026-09-18T10:00:00+00:00')
		);

		$this->assertSame('unavailable', $page['components'][0]['state']);
		$this->assertSame('Inloggen met DigiD werkt tijdelijk niet.', $page['components'][0]['message']);
		$this->assertFalse($page['components'][0]['stale']);

	}//end testAReaderSeesWhatIsDownWithItsMessage()

	/**
	 * A page that is out of date is worse than none. A state nobody touched in
	 * the staleness period must not render as a confident green.
	 */
	public function testAStaleStateDoesNotReadAsGreen(): void {
		$page = $this->status->render(
			components: [
				[
					'component' => 'De balie',
					'state' => 'available',
					'stateSetAt' => '2026-09-01T09:00:00+00:00',
				],
			],
			stalenessHours: 24,
			now: $this->at('2026-09-18T10:00:00+00:00')
		);

		$this->assertTrue($page['components'][0]['stale']);
		$this->assertSame('2026-09-01T09:00:00+00:00', $page['components'][0]['stateSetAt']);
		$this->assertSame(1, $page['stale']);

	}//end testAStaleStateDoesNotReadAsGreen()

	public function testAStateWithNoReadableDateIsStaleRatherThanFresh(): void {
		$page = $this->status->render(
			components: [['component' => 'Zwembad', 'state' => 'available', 'stateSetAt' => 'ooit']],
			stalenessHours: 24,
			now: $this->at('2026-09-18T10:00:00+00:00')
		);

		$this->assertTrue($page['components'][0]['stale']);

	}//end testAStateWithNoReadableDateIsStaleRatherThanFresh()

	/**
	 * The page probes nothing. The rendered answer says so, so a caller reading
	 * a green does not take it for a measurement.
	 */
	public function testThePageSaysItProbedNothing(): void {
		$this->assertFalse($this->status->render(components: [])['probed']);

	}//end testThePageSaysItProbedNothing()

	public function testAStateOutsideTheKnownSetIsRefused(): void {
		$this->expectException(DomainException::class);

		$this->status->setState(change: $this->change(component: 'DigiD', state: 'probably-fine', message: ''));

	}//end testAStateOutsideTheKnownSetIsRefused()

	/**
	 * Build the arguments for a confirm() call on a fresh subscription.
	 *
	 * @param string $scope The scope.
	 *
	 * @return array{subscription: array<string, mixed>, token: string}
	 */
	private function orderedConfirm(string $scope): array {
		$requested = $this->subscriptions->request(address: 'reader@example.org', scope: $scope);

		return ['subscription' => $requested['subscription'], 'token' => $requested['token']];
	}//end orderedConfirm()

	public function testABannerShowsInsideItsPeriodAndIsGoneAfterIt(): void {
		$banner = [
			'id' => 'b1',
			'body' => 'Onderhoud op zaterdag.',
			'startDate' => '2026-09-18T00:00:00+00:00',
			'endDate' => '2026-09-20T00:00:00+00:00',
		];

		$this->assertTrue($this->banners->isCurrent(banner: $banner, now: $this->at('2026-09-19T00:00:00+00:00')));
		$this->assertFalse($this->banners->isCurrent(banner: $banner, now: $this->at('2026-09-21T00:00:00+00:00')));
		$this->assertFalse($this->banners->isCurrent(banner: $banner, now: $this->at('2026-09-17T00:00:00+00:00')));

	}//end testABannerShowsInsideItsPeriodAndIsGoneAfterIt()

	public function testADismissalIsRememberedForThatUserAndNotForOthers(): void {
		$banner = [
			'id' => 'b1',
			'body' => 'Onderhoud.',
			'startDate' => '2026-09-18T00:00:00+00:00',
			'endDate' => '2026-09-20T00:00:00+00:00',
			'dismissable' => true,
		];
		$now = $this->at('2026-09-19T00:00:00+00:00');

		$this->assertSame([], $this->banners->forUser(banners: [$banner], dismissedIds: ['b1'], now: $now));
		$this->assertCount(1, $this->banners->forUser(banners: [$banner], dismissedIds: [], now: $now));

	}//end testADismissalIsRememberedForThatUserAndNotForOthers()

	public function testANonDismissableBannerKeepsShowing(): void {
		$banner = [
			'id' => 'b1',
			'body' => 'Kritiek onderhoud.',
			'startDate' => '2026-09-18T00:00:00+00:00',
			'endDate' => '2026-09-20T00:00:00+00:00',
			'dismissable' => false,
		];

		$this->assertCount(
			1,
			$this->banners->forUser(banners: [$banner], dismissedIds: ['b1'], now: $this->at('2026-09-19T00:00:00+00:00'))
		);

	}//end testANonDismissableBannerKeepsShowing()

	public function testABannerWithNoReadableEndDateIsRefused(): void {
		$this->expectException(DomainException::class);

		$this->banners->validate(banner: ['body' => 'Iets', 'startDate' => '2026-09-18', 'endDate' => 'ooit']);

	}//end testABannerWithNoReadableEndDateIsRefused()

	/**
	 * Every refusal validate() can give, with its exact message, and the
	 * defaults it stores on an accepted banner.
	 */
	public function testValidateRefusesEachFaultByNameAndDefaultsTheRest(): void {
		$period = ['startDate' => '2026-09-18T00:00:00+00:00', 'endDate' => '2026-09-20T00:00:00+00:00'];
		$refusals = [
			'A banner needs something to say.' => ['body' => '  '] + $period,
			'A banner needs a period this app can read. A banner with no readable end date never stops showing.' => [
				'body' => 'Iets',
				'startDate' => 'gisteren',
				'endDate' => '2026-09-20',
			],
			'A banner cannot end before it starts.' => [
				'body' => 'Iets',
				'startDate' => '2026-09-20T00:00:00+00:00',
				'endDate' => '2026-09-18T00:00:00+00:00',
			],
			'A banner cannot have severity "loud".' => ['body' => 'Iets', 'severity' => 'loud'] + $period,
		];
		foreach ($refusals as $message => $banner) {
			try {
				$this->banners->validate(banner: $banner);
				$this->fail('No refusal for: ' . $message);
			} catch (DomainException $e) {
				$this->assertSame($message, $e->getMessage());
			}
		}

		$this->assertSame(
			['body' => 'Iets'] + $period + ['severity' => 'info', 'dismissable' => true],
			$this->banners->validate(banner: ['body' => 'Iets'] + $period)
		);
		$this->assertSame(
			['body' => 'Iets', 'severity' => 'warning', 'dismissable' => false] + $period,
			$this->banners->validate(banner: ['body' => 'Iets', 'severity' => 'warning', 'dismissable' => 0] + $period)
		);

	}//end testValidateRefusesEachFaultByNameAndDefaultsTheRest()

	/**
	 * forUser keeps the given order, skips entries that are not banners and
	 * banners outside their period, and matches dismissals by string id.
	 */
	public function testForUserKeepsOrderAndSkipsWhatIsNotShown(): void {
		$period = ['startDate' => '2026-09-18T00:00:00+00:00', 'endDate' => '2026-09-20T00:00:00+00:00'];
		$first = ['id' => 7, 'body' => 'Een'] + $period;
		$second = ['id' => 'b2', 'body' => 'Twee'] + $period;
		$third = ['body' => 'Zonder id'] + $period;
		$expired = ['id' => 'b4', 'body' => 'Oud', 'startDate' => '2026-01-01T00:00:00+00:00', 'endDate' => '2026-01-02T00:00:00+00:00'];

		$this->assertSame(
			[$second, $third],
			$this->banners->forUser(
				banners: ['geen banner', $first, $expired, $second, $third],
				dismissedIds: [7],
				now: $this->at('2026-09-19T00:00:00+00:00')
			)
		);

	}//end testForUserKeepsOrderAndSkipsWhatIsNotShown()

	/**
	 * Reusing `publication` for a storingsmelding would put it in the sitemap
	 * and in the DiWoo feed. That is the wrong place.
	 */
	public function testANoticeIsAbsentFromTheSitemap(): void {
		$entries = [
			['@type' => 'publication', 'title' => 'Besluit'],
			['@type' => 'notice', 'title' => 'Storingsmelding'],
		];

		$inSitemap = $this->notices->excludeNotices(entries: $entries);

		$this->assertCount(1, $inSitemap);
		$this->assertSame('Besluit', $inSitemap[0]['title']);
		$this->assertFalse($this->notices->belongsInSitemap(entry: ['@type' => 'notice']));

	}//end testANoticeIsAbsentFromTheSitemap()

	public function testCommentsAreOffUnlessSomebodyTurnsThemOn(): void {
		$board = $this->notices->validateBoard(board: ['title' => 'Mededelingen', 'catalog' => 'c1']);

		$this->assertFalse($board['commentsEnabled']);
		$this->assertFalse($this->notices->commentsOffered(board: $board));

	}//end testCommentsAreOffUnlessSomebodyTurnsThemOn()

	public function testABoardWithCommentsAndNoModeratorIsRefusedWithTheReason(): void {
		$this->expectException(DomainException::class);
		$this->expectExceptionMessageMatches('/moderator/');

		$this->notices->validateBoard(board: ['title' => 'Mededelingen', 'commentsEnabled' => true]);

	}//end testABoardWithCommentsAndNoModeratorIsRefusedWithTheReason()

	public function testABoardWithCommentsAndAModeratorIsAccepted(): void {
		$board = $this->notices->validateBoard(
			board: ['title' => 'Mededelingen', 'commentsEnabled' => true, 'moderator' => 'redactie']
		);

		$this->assertTrue($this->notices->commentsOffered(board: $board));

	}//end testABoardWithCommentsAndAModeratorIsAccepted()

	/**
	 * Both records an anonymous reader may read are entries, with the id and
	 * the update moment OpenRegister keeps under `@self`.
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogues-activity-is-published-as-a-feed-req-pcs-105
	 */
	public function testAReaderWatchesTwoPublishedRecordsWithoutAnAccount(): void {
		$entries = $this->feed->entries(
			records: [
				['@self' => ['id' => 'r1', 'updated' => '2026-09-01T10:00:00+00:00'], 'title' => 'Een', 'publicationDate' => '2026-09-01'],
				['@self' => ['id' => 'r2', 'name' => 'Twee'], 'summary' => 'Kort', 'publicationDate' => '2026-09-02'],
			],
			notices: []
		);

		$this->assertSame(['Een', 'Twee'], array_column($entries, 'title'));
		$this->assertSame(['r1', 'r2'], array_column($entries, 'id'));
		$this->assertSame(['2026-09-01T10:00:00+00:00', '2026-09-02'], array_column($entries, 'updated'));
		$this->assertSame('Kort', $entries[1]['summary']);

	}//end testAReaderWatchesTwoPublishedRecordsWithoutAnAccount()

	/**
	 * The feed carries no rule of its own: what reached it is what the
	 * publication schema's read rules let an anonymous reader read, and the
	 * feed neither drops nor narrows a record on top of that.
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogues-activity-is-published-as-a-feed-req-pcs-105
	 */
	public function testTheFeedHasNoAccessRuleOfItsOwn(): void {
		$entries = $this->feed->entries(
			records: [['id' => 'p1', 'title' => 'Zonder recordtype']],
			notices: []
		);

		$this->assertCount(1, $entries);
		$this->assertSame('record', $entries[0]['kind']);

	}//end testTheFeedHasNoAccessRuleOfItsOwn()

	/**
	 * A record that is no array is no entry; the records around it still are.
	 */
	public function testARecordThatIsNoArrayIsNoEntry(): void {
		$entries = $this->feed->entries(
			records: ['not-a-record', ['id' => 'p1', 'title' => 'Wel'], null],
			notices: []
		);

		$this->assertSame(['p1'], array_column($entries, 'id'));

	}//end testARecordThatIsNoArrayIsNoEntry()

	public function testAnExpiredNoticeIsAbsentFromTheFeed(): void {
		$entries = $this->feed->entries(
			records: [],
			notices: [
				['id' => 'n1', 'title' => 'Nu', 'startDate' => '2026-09-01', 'endDate' => '2026-12-01'],
				['id' => 'n2', 'title' => 'Voorbij', 'startDate' => '2026-01-01', 'endDate' => '2026-02-01'],
			],
			now: $this->at('2026-09-18T00:00:00+00:00')
		);

		$this->assertCount(1, $entries);
		$this->assertSame('Nu', $entries[0]['title']);

	}//end testAnExpiredNoticeIsAbsentFromTheFeed()

	/**
	 * Only notices on this catalogue's boards belong in its feed.
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogues-activity-is-published-as-a-feed-req-pcs-105
	 */
	public function testAFeedCarriesOnlyTheNoticesOfItsOwnCatalogue(): void {
		$kept = $this->feed->noticesOfCatalogue(
			catalogId: 'cat-a',
			boards: [
				['id' => 'b1', 'catalog' => 'cat-a'],
				['id' => 'b2', 'catalog' => 'cat-b'],
			],
			notices: [
				['id' => 'n1', 'board' => 'b1', 'title' => 'Hier'],
				['id' => 'n2', 'board' => 'b2', 'title' => 'Elders'],
				['id' => 'n3', 'board' => 'weg', 'title' => 'Zwerver'],
				['id' => 'n4', 'title' => 'Zonder bord'],
			]
		);

		$this->assertSame(['Hier'], array_column($kept, 'title'));
		$this->assertSame([], $this->feed->noticesOfCatalogue(catalogId: '', boards: [['id' => 'b', 'catalog' => '']], notices: [['board' => 'b']]));

	}//end testAFeedCarriesOnlyTheNoticesOfItsOwnCatalogue()

	/**
	 * A board with an empty id is no board, so a notice that names no board
	 * does not match it.
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogues-activity-is-published-as-a-feed-req-pcs-105
	 */
	public function testABoardWithoutAnIdDoesNotClaimTheBoardlessNotices(): void {
		$this->assertSame(
			[],
			$this->feed->noticesOfCatalogue(catalogId: 'cat-z', boards: [['id' => '', 'catalog' => 'cat-z']], notices: [['id' => 'n', 'title' => 'x']])
		);

	}//end testABoardWithoutAnIdDoesNotClaimTheBoardlessNotices()

	public function testTheAtomDocumentEscapesWhatCameFromAnEntry(): void {
		$atom = $this->feed->toAtom(
			catalogTitle: 'Zuiderdorp',
			selfUrl: 'https://example.org/feed',
			entries: [['kind' => 'notice', 'id' => 'n1', 'title' => '<script>alert(1)</script>', 'updated' => '2026-09-01']]
		);

		$this->assertStringNotContainsString('<script>', $atom);
		$this->assertStringContainsString('&lt;script&gt;', $atom);

	}//end testTheAtomDocumentEscapesWhatCameFromAnEntry()

}//end class
