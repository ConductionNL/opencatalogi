<?php

/**
 * OpenCatalogi Notice Board Controller.
 *
 * The things an organisation puts in front of a reader and then has to be able
 * to take away again: the dated instance banner and the dismissal that hides
 * it for one user, and the notice boards with the notices on them.
 *
 * Both failures of the community surface apply here. Publishing what should
 * not be published: a notice with no board, no title or a period this app
 * cannot read is refused with the reason rather than stored and rendered
 * blank, and a board that offers comments without a moderator is refused
 * outright. Reporting as published what is not: a banner list this app cannot
 * read answers 503 rather than an empty list, because "no banners" and "the
 * banners could not be read" are not the same sentence.
 *
 * Split out of CommunityController on 2026-09-19. Every route keeps its URL
 * and its verb; only the route NAME changed, from `community#<action>` to
 * `noticeBoard#<action>`, and no code resolves these by name.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/public-and-community-surface/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\NoticeBoardServiceInterface;
use OCA\OpenCatalogi\Service\Catalogue\CatalogueUnreadableException;
use OCA\OpenCatalogi\Settings\OpenCatalogiAdmin;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The banners and the notice boards.
 *
 * The board and notice schemas name group admin, which leaves out the delegated
 * administrators the saves' admin-setting check lets in. That check is the gate,
 * so the saves skip RBAC.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/specs/public-and-community-surface/spec.md
 */
class NoticeBoardController extends Controller {
	use ReadsOpenRegisterResults;
	use ResolvesRegisterConfiguration;
	use ReadsPublicationRegister;

	/**
	 * The error code a save answers when the register behind its schema cannot be reached.
	 *
	 * @var array<string, string>
	 */
	private const UNREADABLE = [
		'notice_board_schema' => 'board-unreadable',
		'notice_schema' => 'notice-unreadable',
	];

	/**
	 * Constructor.
	 *
	 * @param string $appName The app name.
	 * @param IRequest $request The request.
	 * @param IUserSession $userSession The current session.
	 * @param BannerDismissals $banners The banners per user and their dismissals.
	 * @param NoticeBoardServiceInterface $noticeService The notice boards.
	 * @param RegisterAccess $registers Resolves the configured register pairs and reaches the ObjectService, refusing rather than defaulting.
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly BannerDismissals $banners,
		private readonly NoticeBoardServiceInterface $noticeService,
		private readonly RegisterAccess $registers,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * The banners the signed-in user should see right now.
	 *
	 * @return JSONResponse The banners.
	 *
	 * @NoAdminRequired
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-an-administrator-shows-a-dated-banner-to-every-user-req-pcs-103
	 */
	public function banners(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['error' => 'not-logged-in'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$banners = $this->readAll(schemaKey: 'instance_banner_schema');
		} catch (CatalogueUnreadableException $e) {
			return new JSONResponse(data: ['error' => 'banners-unreadable'], statusCode: Http::STATUS_SERVICE_UNAVAILABLE);
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		return new JSONResponse(['banners' => $this->banners->forUser(banners: $banners, uid: $user->getUID())]);
	}//end banners()

	/**
	 * Remember that this user dismissed a banner.
	 *
	 * @return JSONResponse The dismissal.
	 *
	 * @NoAdminRequired
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-an-administrator-shows-a-dated-banner-to-every-user-req-pcs-103
	 */
	public function dismissBanner(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['error' => 'not-logged-in'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$bannerId = trim((string)$this->request->getParam('banner', ''));
		if ($bannerId === '') {
			return new JSONResponse(data: ['error' => 'missing-banner'], statusCode: Http::STATUS_BAD_REQUEST);
		}

		$this->banners->dismiss(uid: $user->getUID(), bannerId: $bannerId);

		return new JSONResponse(['dismissed' => true]);
	}//end dismissBanner()

	/**
	 * Save a notice board.
	 *
	 * @return JSONResponse The board, or the refusal.
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogue-carries-a-notice-board-req-pcs-104
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function saveNoticeBoard(): JSONResponse {
		$board = $this->requestedObject(param: 'board');
		if ($board === []) {
			return new JSONResponse(data: ['error' => 'missing-board'], statusCode: Http::STATUS_BAD_REQUEST);
		}

		try {
			$checked = $this->noticeService->validateBoard(board: $board);
		} catch (\DomainException $e) {
			return $this->refusal(error: 'board-refused', e: $e);
		}

		return $this->storedAnswer(
			stored: ['key' => 'notice_board_schema', 'object' => $checked],
			answer: ['field' => 'commentsOffered', 'via' => $this->noticeService->commentsOffered(...)]
		);

	}//end saveNoticeBoard()

	/**
	 * Store an object as the system and answer 201 with it, or the refusal when it cannot be stored.
	 *
	 * @param array{key: string, object: array}       $stored The setting that names the schema and the checked object.
	 * @param array{field: string, via: callable} $answer The field to add to the answer and what gives the field's
	 *                                                    value from the stored object.
	 *
	 * @return JSONResponse The answer.
	 */
	private function storedAnswer(array $stored, array $answer): JSONResponse {
		$object = $this->storeAsSystem(schemaKey: $stored['key'], object: $stored['object']);
		if ($object instanceof JSONResponse) {
			return $object;
		}

		return new JSONResponse(array_merge($object, [$answer['field'] => $answer['via']($object)]), Http::STATUS_CREATED);
	}//end storedAnswer()

	/**
	 * Save a notice on a board.
	 *
	 * The write path REQ-PCS-104 asks for. A notice is checked before it is
	 * stored, so a notice with no board, no title or a period this app cannot
	 * read is refused with the reason rather than saved and rendered blank.
	 *
	 * @return JSONResponse The stored notice, or the refusal.
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogue-carries-a-notice-board-req-pcs-104
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function saveNotice(): JSONResponse {
		$notice = $this->requestedObject(param: 'notice');
		if ($notice === []) {
			return new JSONResponse(data: ['error' => 'missing-notice'], statusCode: Http::STATUS_BAD_REQUEST);
		}

		try {
			$checked = $this->noticeService->validateNotice(notice: $notice);
		} catch (\DomainException $e) {
			return $this->refusal(error: 'notice-refused', e: $e);
		}

		return $this->storedAnswer(
			stored: ['key' => 'notice_schema', 'object' => $checked],
			answer: ['field' => 'current', 'via' => $this->noticeService->isCurrent(...)]
		);

	}//end saveNotice()

	/**
	 * The object a save request carries under one parameter; anything but a non-empty array is none.
	 *
	 * @param string $param The request parameter.
	 *
	 * @return array<string, mixed> The object, or an empty array.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function requestedObject(string $param): array {
		$object = $this->request->getParam($param, []);
		if (is_array($object) === false) {
			return [];
		}

		return $object;

	}//end requestedObject()

	/**
	 * The 400 for an object its checks refused, with their reason.
	 *
	 * @param string $error The error code.
	 * @param \DomainException $e The refusal.
	 *
	 * @return JSONResponse The refusal.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function refusal(string $error, \DomainException $e): JSONResponse {
		return new JSONResponse(
			data: ['error' => $error, 'message' => $e->getMessage()],
			statusCode: Http::STATUS_BAD_REQUEST
		);

	}//end refusal()

	/**
	 * Store a checked object past RBAC (the admin-setting check is the gate), keeping its own id.
	 *
	 * @param string $schemaKey The `<thing>_schema` config key.
	 * @param array<string, mixed> $object The checked object.
	 *
	 * @return array<string, mixed>|JSONResponse The stored object, or the 503 or configuration refusal.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function storeAsSystem(string $schemaKey, array $object): array|JSONResponse {
		try {
			$config = $this->configurationFor(schemaKey: $schemaKey);
			$target = new ObjectFindTarget(register: $config['register'], schema: $config['schema']);
			$options = new ObjectSaveOptions(target: $target, uuid: (string)($object['id'] ?? ''));
			$saved  = $this->registers->getObjectService()->saveObject(object: $object, options: $options, _rbac: false);
		} catch (CatalogueUnreadableException $e) {
			return new JSONResponse(data: ['error' => self::UNREADABLE[$schemaKey]], statusCode: Http::STATUS_SERVICE_UNAVAILABLE);
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		return $this->asArray(object: $saved);

	}//end storeAsSystem()
}//end class
