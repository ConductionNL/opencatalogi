<?php

/**
 * OpenCatalogi OOAPI consumer gate.
 *
 * The OOAPI-008 consumer-credential gate: a request comes in with a feed
 * consumer key (REQ-FCC-002) or a Nextcloud session of an authorised consumer
 * account, and a key reads only its own catalogue.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/specs/ooapi-catalog-publication/spec.md#requirement-consumer-credential-authenticated-access-ooapi-008
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\FeedConsumerServiceInterface;
use OCA\OpenCatalogi\Contract\OoapiServiceInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IUserSession;

/**
 * Lets an authorised OOAPI consumer in, and keeps a key to its own catalogue.
 *
 * @spec openspec/specs/ooapi-catalog-publication/spec.md#requirement-consumer-credential-authenticated-access-ooapi-008
 */
final class OoapiConsumerGate {

	/**
	 * The feed consumer this request authenticated as with a key, or null when it
	 * came in with a Nextcloud session.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $keyConsumer = null;

	/**
	 * Constructor.
	 *
	 * @param OoapiServiceInterface $ooapiService Whether an account is an authorised consumer.
	 * @param IUserSession $userSession The session, which a key's consumer account takes over.
	 * @param IL10N $l10n Localization service.
	 * @param FeedConsumerServiceInterface|null $feedConsumers Verifies feed consumer keys (REQ-FCC-002).
	 */
	public function __construct(
		private readonly OoapiServiceInterface $ooapiService,
		private readonly IUserSession $userSession,
		private readonly IL10N $l10n,
		private readonly ?FeedConsumerServiceInterface $feedConsumers = null,
	) {
	}//end __construct()

	/**
	 * Enforce the OOAPI-008 consumer-credential auth gate.
	 *
	 * @param string $authorization The request's Authorization header, which may carry a feed consumer key.
	 *
	 * @return JSONResponse|null A 401/403 error response, or null when the caller is allowed to proceed.
	 *
	 * @spec openspec/specs/ooapi-catalog-publication/spec.md#requirement-consumer-credential-authenticated-access-ooapi-008
	 */
	public function requireAuthenticatedConsumer(string $authorization): ?JSONResponse {
		$presentedKey = $this->presentedFeedKey(authorization: $authorization);
		if ($presentedKey !== null && $this->feedConsumers !== null) {
			return $this->authenticateFeedKey(presentedKey: $presentedKey);
		}

		return $this->requireAllowedUser();
	}//end requireAuthenticatedConsumer()

	/**
	 * Refuse a caller without a session or whose account is not an allowed OOAPI consumer.
	 *
	 * @return JSONResponse|null A 401/403 error response, or null when the user is allowed.
	 */
	private function requireAllowedUser(): ?JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l10n->t('Authentication required')], Http::STATUS_UNAUTHORIZED);
		}

		if ($this->ooapiService->isConsumerAllowed($user->getUID()) === false) {
			$notAllowed = $this->l10n->t('This account is not an authorized OOAPI consumer');
			return new JSONResponse(['error' => $notAllowed], Http::STATUS_FORBIDDEN);
		}

		return null;
	}//end requireAllowedUser()

	/**
	 * Refuse a key consumer on a catalogue other than its own.
	 *
	 * @param array<string, mixed> $catalog The requested catalogue.
	 *
	 * @return JSONResponse|null The 403, or null when the request may read this catalogue.
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-a-key-reads-only-its-catalogues-protected-feeds-req-fcc-002
	 */
	public function refuseOtherCatalog(array $catalog): ?JSONResponse {
		if ($this->keyConsumer === null) {
			return null;
		}

		$catalogId = (string)($catalog['id'] ?? ($catalog['@self']['id'] ?? ''));
		if ($catalogId !== '' && $catalogId === (string)($this->keyConsumer['catalog'] ?? '')) {
			return null;
		}

		return new JSONResponse(['error' => $this->l10n->t('This key does not read this catalog')], Http::STATUS_FORBIDDEN);
	}//end refuseOtherCatalog()

	/**
	 * The feed consumer key sent as `Authorization: Bearer oc_...`, or null.
	 *
	 * Other bearer tokens (a Nextcloud app token) are left to Nextcloud's own login.
	 *
	 * @param string $authorization The Authorization header.
	 *
	 * @return string|null The key.
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-a-key-reads-only-its-catalogues-protected-feeds-req-fcc-002
	 */
	private function presentedFeedKey(string $authorization): ?string {
		$header = trim($authorization);
		if (preg_match('/^Bearer\s+(oc_\S+)$/i', $header, $match) !== 1) {
			return null;
		}

		return $match[1];
	}//end presentedFeedKey()

	/**
	 * Serve the request as the key's consumer account, or refuse a wrong,
	 * revoked or expired key with 401.
	 *
	 * @param string $presentedKey The key as sent.
	 *
	 * @return JSONResponse|null The 401, or null when the key is accepted.
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-a-key-reads-only-its-catalogues-protected-feeds-req-fcc-002
	 */
	private function authenticateFeedKey(string $presentedKey): ?JSONResponse {
		$match = $this->feedConsumers->authenticate($presentedKey);
		if ($match === null) {
			return new JSONResponse(['error' => $this->l10n->t('Invalid, revoked or expired key')], Http::STATUS_UNAUTHORIZED);
		}

		$this->userSession->setVolatileActiveUser($match['user']);
		$this->keyConsumer = $match['consumer'];
		return null;
	}//end authenticateFeedKey()
}//end class
