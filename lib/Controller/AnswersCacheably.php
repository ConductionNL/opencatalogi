<?php

/**
 * OpenCatalogi public cache headers trait.
 *
 * One rule for the cache headers of the public read answers (the publication
 * list, a publication, its attachments and the public search), so a CDN or a browser may keep an anonymous answer for the time
 * the administrator set, and never keeps a signed-in one.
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
 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\SettingsServiceInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IUserSession;

/**
 * Cache headers for a public read answer.
 *
 * The host class provides `$this->request` (IRequest), `$this->container`
 * (ContainerInterface) and `$this->appName`.
 */
trait AnswersCacheably {
	/**
	 * Add the cache headers that fit the caller to a public read answer.
	 *
	 * - A signed-in caller: `Cache-Control: private, no-store` and no tag,
	 *   because the answer can hold records the public cannot read.
	 * - An anonymous caller and a 200 answer: `Cache-Control: public,
	 *   max-age=N, must-revalidate`, a weak `ETag` over the body as sent, and
	 *   `Vary: Origin, Accept, Accept-Language`. A matching `If-None-Match` turns the
	 *   answer into a 304 without a body.
	 * - An error answer, or a cache time of 0: unchanged.
	 * - An anonymous request that carried a body, while caching is on: `Cache-Control: no-store`. Nextcloud merges a
	 *   JSON body into the parameters for a GET too, and a shared cache keys on
	 *   the URL only, so a public answer to such a request would be served to
	 *   every visitor of the plain URL.
	 *
	 * The cache time is capped at {@see self::publicCacheCeiling()} seconds, also
	 * when it was set with `occ`: a browser keeps a public answer for the full
	 * `max-age`, and a CDN purge after a withdrawal does not reach it.
	 *
	 * When the session or the configuration cannot be read, the caller is
	 * treated as signed in: a private answer cached publicly is the one
	 * mistake this must never make.
	 *
	 * The tag is computed over the body after OpenRegister's RBAC and the
	 * published check, so it cannot tell anyone that a hidden record changed.
	 *
	 * @param JSONResponse $response The answer.
	 *
	 * @return JSONResponse The answer with its cache headers, or a 304.
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 */
	private function cacheableForCaller(JSONResponse $response): JSONResponse {
		if ($response->getStatus() !== Http::STATUS_OK) {
			return $response;
		}

		$seconds = $this->anonymousCacheSeconds();
		if ($seconds === null) {
			$response->addHeader('Cache-Control', 'private, no-store');
			return $response;
		}

		if ($seconds <= 0) {
			return $response;
		}

		return $this->cachedUnlessBody(response: $response, seconds: $seconds);
	}//end cacheableForCaller()

	/**
	 * Cache an anonymous answer publicly, or mark it no-store when the request carried a body.
	 *
	 * @param JSONResponse $response The answer.
	 * @param int          $seconds  The configured cache time, above zero.
	 *
	 * @return JSONResponse The answer with its cache headers, or a 304.
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 */
	private function cachedUnlessBody(JSONResponse $response, int $seconds): JSONResponse {
		if ($this->requestCarriesABody() === true) {
			// Not just no public header: a CDN that caches unmarked answers by
			// default would still store this one under the plain URL.
			$response->addHeader('Cache-Control', 'no-store');
			return $response;
		}

		return $this->cachedPublicly(response: $response, seconds: min($seconds, $this->publicCacheCeiling()));
	}//end cachedUnlessBody()

	/**
	 * The configured cache time for an anonymous caller, or null for a caller
	 * who is signed in or whose session or configuration cannot be read.
	 *
	 * @return integer|null The cache time in seconds, uncapped.
	 */
	private function anonymousCacheSeconds(): ?int {
		try {
			$signedIn = $this->container->get(IUserSession::class)->isLoggedIn();
			$seconds = (int)$this->container->get(IAppConfig::class)->getValueString($this->appName, 'public_api_cache_seconds', '60');
		} catch (\Throwable $e) {
			return null;
		}

		if ($signedIn === true) {
			return null;
		}

		return $seconds;
	}//end anonymousCacheSeconds()

	/**
	 * Mark an anonymous 200 answer publicly cacheable with a weak tag over its
	 * body, and turn it into a 304 when the caller already holds that tag.
	 *
	 * @param JSONResponse $response The answer.
	 * @param integer $seconds The capped cache time.
	 *
	 * @return JSONResponse The answer with its cache headers, or a 304.
	 */
	private function cachedPublicly(JSONResponse $response, int $seconds): JSONResponse {
		$etag = 'W/"' . sha1((string)json_encode($response->getData())) . '"';
		$cacheControl = 'public, max-age=' . $seconds . ', must-revalidate';

		$response->addHeader('Cache-Control', $cacheControl);
		$response->addHeader('ETag', $etag);
		$response->addHeader('Vary', 'Origin, Accept, Accept-Language');

		if ($this->ifNoneMatchHits(etag: $etag) === true) {
			$response->setStatus(Http::STATUS_NOT_MODIFIED);
			$response->setData([]);
		}

		return $response;
	}//end cachedPublicly()

	/**
	 * The longest time, in seconds, a public answer may be kept.
	 *
	 * @return integer One hour, the ceiling the settings save clamps to.
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-the-administrator-sets-the-cache-time-req-pac-003
	 */
	private function publicCacheCeiling(): int {
		return SettingsServiceInterface::PUBLIC_API_CACHE_MAX_SECONDS;
	}//end publicCacheCeiling()

	/**
	 * Whether the request carried a body, which a shared cache would not key on.
	 *
	 * @return boolean True when a Content-Length above 0 or a Transfer-Encoding was sent.
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 */
	private function requestCarriesABody(): bool {
		return (int)$this->request->getHeader('Content-Length') > 0
			|| trim($this->request->getHeader('Transfer-Encoding')) !== '';

	}//end requestCarriesABody()

	/**
	 * Whether the request's If-None-Match names this tag (weak comparison).
	 *
	 * @param string $etag The weak tag of the answer.
	 *
	 * @return boolean True when the client already holds this answer.
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 */
	private function ifNoneMatchHits(string $etag): bool {
		$header = trim($this->request->getHeader('If-None-Match'));
		if ($header === '') {
			return false;
		}

		$opaque = substr($etag, 2);
		foreach (explode(',', $header) as $candidate) {
			$candidate = (string)preg_replace('#^W/#', '', trim($candidate));
			if ($candidate === $opaque || $candidate === '*') {
				return true;
			}
		}

		return false;
	}//end ifNoneMatchHits()
}//end trait
