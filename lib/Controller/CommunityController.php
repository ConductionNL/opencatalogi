<?php

/**
 * OpenCatalogi Community Controller.
 *
 * The public and community surface: the status page, subscriptions to it, the
 * Atom feed, the reader's vote, and the endpoint that renders this app's markup
 * the way this app renders it.
 *
 * The banners and the notice boards used to live here too. They are
 * NoticeBoardController now, and this sentence says so because the previous
 * paragraph still listed them here after they had gone.
 *
 * The two failures this surface has are the ones every publication surface has.
 * Publishing what should not be public: a draft never reaches the feed, an
 * individual vote never leaves this app, and an unconfirmed address is never a
 * recipient. Reporting as published what is not: a state nobody has touched is
 * shown as stale rather than as a confident green, and a page this app cannot
 * read answers a refusal rather than an empty list.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/public-and-community-surface/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\StatusPageServiceInterface;
use OCA\OpenCatalogi\Service\Catalogue\CatalogueUnreadableException;
use OCA\OpenCatalogi\Settings\OpenCatalogiAdmin;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SaveActor;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The public and community surface.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/specs/public-and-community-surface/spec.md
 */
class CommunityController extends Controller {
	use AnswersCrossOriginRequests;
	use ReadsOpenRegisterResults;
	use ResolvesRegisterConfiguration;
	use ReadsPublicationRegister;

	/**
	 * How many records the feed carries, newest first.
	 */
	private const FEED_SIZE = 50;

	/**
	 * Constructor.
	 *
	 * @param string $appName The app name.
	 * @param IRequest $request The request.
	 * @param IAppConfig $config App configuration.
	 * @param IL10N $l10n Localisation.
	 * @param IUserSession $userSession The current session.
	 * @param CommunityPages $registers The status page, the feed and the markup renderer, and the configured register pairs and ObjectService they use.
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly IAppConfig $config,
		private readonly IL10N $l10n,
		private readonly IUserSession $userSession,
		private readonly CommunityPages $registers,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Add the CORS headers a public endpoint answers with.
	 *
	 * @param JSONResponse $response The response.
	 *
	 * @return JSONResponse The response, with its headers.
	 */
	private function withCors(JSONResponse $response): JSONResponse {
		$this->addAllowedOriginHeaders(response: $response);
		$response->addHeader('Access-Control-Allow-Credentials', 'false');

		return $response;
	}//end withCors()

	/**
	 * Answer a CORS preflight.
	 *
	 * @return Response The preflight response.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/cross-origin-api-access/spec.md#requirement-answer-cors-preflight-requests-on-public-api-controllers-cor-001
	 */
	#[AnonRateLimit(limit: 240, period: 60)]
	public function preflightedCors(): Response {
		return $this->readWritePreflight();
	}//end preflightedCors()

	/**
	 * The public status page.
	 *
	 * Nothing here probes anything. The states are the states somebody set, and
	 * a state older than the configured staleness period is marked stale with
	 * the date it was last set, because a page that renders a confident green
	 * over an untouched fact is worse than no page.
	 *
	 * @return JSONResponse The components and their states.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-public-status-page-says-what-is-running-req-pcs-101
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	#[AnonRateLimit(limit: 120, period: 60)]
	public function statusPage(): JSONResponse {
		try {
			$components = $this->readAll(schemaKey: 'service_status_schema');
		} catch (CatalogueUnreadableException $e) {
			return $this->withCors(response: $this->statusUnreadable());
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		return $this->withCors(response: $this->renderedStatus(components: $components));

	}//end statusPage()

	/**
	 * The status page's 503: an unreadable status is not a report that everything is fine.
	 *
	 * @return JSONResponse The 503.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function statusUnreadable(): JSONResponse {
		return new JSONResponse(
			data: [
				'error' => 'status-unreadable',
				'message' => $this->l10n->t('The status page could not be read, so this is not a report that everything is fine.'),
			],
			statusCode: Http::STATUS_SERVICE_UNAVAILABLE
		);
	}//end statusUnreadable()

	/**
	 * The status page of these components, stale after the configured hours.
	 *
	 * @param array<int, mixed> $components The service status components.
	 *
	 * @return JSONResponse The rendered status.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function renderedStatus(array $components): JSONResponse {
		$stalenessHours = $this->config->getValueInt(
			$this->appName,
			'status_staleness_hours',
			StatusPageServiceInterface::DEFAULT_STALENESS_HOURS
		);

		return new JSONResponse($this->registers->renderStatus(components: $components, stalenessHours: $stalenessHours));
	}//end renderedStatus()

	/**
	 * Set a component's state.
	 *
	 * The schema's writes name group admin, which leaves out the delegated
	 * administrators the admin-setting check lets in. That check is the gate,
	 * so the save skips RBAC. The system owns the record, so whoever set the state
	 * cannot rewrite or delete it.
	 *
	 * @return JSONResponse The saved status.
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-public-status-page-says-what-is-running-req-pcs-101
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function setStatus(): JSONResponse {
		try {
			$status = $this->registers->setState(change: $this->statusChange());
		} catch (\DomainException $e) {
			return new JSONResponse(
				data: ['error' => 'status-refused', 'message' => $e->getMessage()],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		try {
			$saved = $this->saveStatus(status: $status);
		} catch (CatalogueUnreadableException $e) {
			return new JSONResponse(data: ['error' => 'status-unreadable'], statusCode: Http::STATUS_SERVICE_UNAVAILABLE);
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		return new JSONResponse($this->asArray(object: $saved), Http::STATUS_CREATED);
	}//end setStatus()

	/**
	 * The state change the request asks for, signed with whoever is signed in.
	 *
	 * @return array{component: string, state: string, message: string, setBy: string} The change.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function statusChange(): array {
		$user  = $this->userSession->getUser();
		$setBy = '';
		if ($user !== null) {
			$setBy = $user->getUID();
		}

		return [
			'component' => trim((string)$this->request->getParam('component', '')),
			'state' => trim((string)$this->request->getParam('state', '')),
			'message' => (string)$this->request->getParam('message', ''),
			'setBy' => $setBy,
		];
	}//end statusChange()

	/**
	 * Save a status as the system, past RBAC: the admin-setting check is the gate.
	 *
	 * @param array<string, mixed> $status The status setState() answered.
	 *
	 * @return mixed The saved object.
	 *
	 * @throws CatalogueUnreadableException When the status register cannot be read.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function saveStatus(array $status): mixed {
		$config  = $this->configurationFor(schemaKey: 'service_status_schema');
		$options = new ObjectSaveOptions(
			target: new ObjectFindTarget(register: $config['register'], schema: $config['schema']),
			actor: new SaveActor(unowned: true)
		);

		return $this->registers->getObjectService()->saveObject(object: $status, options: $options, _rbac: false);
	}//end saveStatus()

	/**
	 * A catalogue's activity as an Atom feed.
	 *
	 * The records are what an anonymous reader may read under the publication
	 * schema's own read rules, inside this catalogue: the same check as
	 * `/api/{catalogSlug}`, evaluated as an anonymous reader for every caller,
	 * because the feed is public (decision 138). A draft is absent because no
	 * public read rule admits it, not because the feed has an opinion of its own.
	 * The notices are the ones on this catalogue's boards, inside their period.
	 *
	 * @param string $catalogSlug The catalogue.
	 *
	 * @return Response The Atom document, or a refusal.
	 *
	 * @no-admin-idor-exempt public by design: an anonymous Atom feed. Only records a publication
	 *   rule publishes reach it, projected for anonymous readers (AtomFeedService::entries() via
	 *   PublicationRuleService::projectList() → publishes() + projectForAnonymous()), and only current notices.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogues-activity-is-published-as-a-feed-req-pcs-105
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	#[AnonRateLimit(limit: 60, period: 60)]
	public function feed(string $catalogSlug): Response {
		$catalog = $this->registers->catalogue(slug: $catalogSlug);
		if ($catalog === null) {
			return $this->catalogueNotFound();
		}

		try {
			$entries = $this->feedEntries(catalog: $catalog);
		} catch (CatalogueUnreadableException $e) {
			return $this->feedUnreadable();
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		return $this->atomResponse(entries: $entries, title: (string)($catalog['title'] ?? $catalogSlug));
	}//end feed()

	/**
	 * The feed's 404 for a catalogue that does not exist.
	 *
	 * @return Response The 404.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function catalogueNotFound(): Response {
		return $this->feedRefusal(
			error: ['error' => 'catalog-not-found', 'message' => $this->l10n->t('Catalog not found')],
			statusCode: Http::STATUS_NOT_FOUND
		);
	}//end catalogueNotFound()

	/**
	 * The feed's 503 when it cannot be assembled: an unreadable catalogue is not an empty one.
	 *
	 * @return Response The 503.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function feedUnreadable(): Response {
		return $this->feedRefusal(
			error: [
				'error' => 'feed-unreadable',
				'message' => $this->l10n->t('The feed could not be assembled, so this is not an empty catalogue.'),
			],
			statusCode: Http::STATUS_SERVICE_UNAVAILABLE
		);
	}//end feedUnreadable()

	/**
	 * The Atom document of these entries, titled, pointing at itself, with the allowed-origin headers.
	 *
	 * @param array<string, mixed> $entries The records and notices.
	 * @param string               $title   The catalogue's title.
	 *
	 * @return Response The feed.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function atomResponse(array $entries, string $title): Response {
		$entries['catalogTitle'] = $title;
		$entries['selfUrl']      = $this->request->getRequestUri();

		$response = new DataDisplayResponse(
			$this->registers->atom(feed: $entries),
			Http::STATUS_OK,
			['Content-Type' => 'application/atom+xml; charset=UTF-8']
		);
		$this->addAllowedOriginHeaders(response: $response);

		return $response;
	}//end atomResponse()

	/**
	 * A feed refusal, with the CORS headers of a public endpoint.
	 *
	 * @param array<string, string> $error      The error body.
	 * @param int                   $statusCode The HTTP status.
	 *
	 * @return JSONResponse The refusal.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function feedRefusal(array $error, int $statusCode): JSONResponse {
		return $this->withCors(response: new JSONResponse(data: $error, statusCode: $statusCode));
	}//end feedRefusal()

	/**
	 * The records and notices a catalogue's feed carries.
	 *
	 * @param array<string, mixed> $catalog The catalogue.
	 *
	 * @return array{records: list<array<string, mixed>>, notices: mixed} The feed's entries.
	 *
	 * @throws CatalogueUnreadableException When a register cannot be read.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function feedEntries(array $catalog): array {
		$read    = $this->registers->readFeed(catalog: $catalog, limit: self::FEED_SIZE);
		$records = [];
		foreach (($read['results'] ?? []) as $record) {
			$records[] = $this->asArray(object: $record);
		}

		$notices = $this->registers->noticesOfCatalogue(
			catalogId: (string)($catalog['id'] ?? ($catalog['@self']['id'] ?? '')),
			boards: $this->readAll(schemaKey: 'notice_board_schema'),
			notices: $this->readAll(schemaKey: 'notice_schema')
		);

		return ['records' => $records, 'notices' => $notices];
	}//end feedEntries()

	/**
	 * Render this app's markup the way this app renders it.
	 *
	 * No side effect and nothing stored: the request goes in, the HTML comes
	 * out, and no object is created or changed on the way.
	 *
	 * @return JSONResponse The rendered HTML.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @no-admin-idor-exempt the caller supplies markup text and nothing else. No
	 * identifier reaches a lookup, no object is read and none is written, so
	 * there is no direct object reference for a caller to substitute.
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-client-renders-our-markup-the-way-we-render-it-req-pcs-107
	 */
	#[AnonRateLimit(limit: 30, period: 60)]
	public function renderMarkup(): JSONResponse {
		$markup = $this->request->getParam('markup', null);
		if (is_string($markup) === false) {
			return $this->withCors(
				response: new JSONResponse(
					data: ['error' => 'missing-markup', 'message' => $this->l10n->t('Send the markup to render.')],
					statusCode: Http::STATUS_BAD_REQUEST
				)
			);
		}

		return $this->withCors(response: new JSONResponse($this->registers->renderMarkup(markup: $markup)));
	}//end renderMarkup()
}//end class
