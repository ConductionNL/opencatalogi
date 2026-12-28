<?php

/**
 * OpenCatalogi listing directories.
 *
 * The two places a listing reaches out to a federation directory: the URL a
 * new listing names must pass the outbound SSRF guard (WOO-513), and adding a
 * listing by URL syncs that directory and answers each failure without
 * reflecting the upstream body.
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
 * @spec openspec/changes/harden-listings-admin-write-surface/tasks.md#task-1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use OCA\OpenCatalogi\Contract\DirectoryServiceInterface;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Guards and syncs the directory a listing names.
 *
 * @spec openspec/changes/harden-listings-admin-write-surface/tasks.md#task-1
 */
final class ListingDirectories {

	/**
	 * Constructor.
	 *
	 * @param DirectoryServiceInterface $directoryService The directory service, with its outbound URL guard.
	 * @param IL10N $l10n The translator.
	 * @param LoggerInterface|null $logger The logger.
	 */
	public function __construct(
		private readonly DirectoryServiceInterface $directoryService,
		private readonly IL10N $l10n,
		private readonly ?LoggerInterface $logger = null,
	) {
	}//end __construct()

	/**
	 * The 400 for a new listing whose directory URL is invalid or fails the
	 * same SSRF guard syncDirectory() applies before fetching it; null when
	 * it names no directory or a valid one.
	 *
	 * @param array<string, mixed> $listing The allow-listed listing fields.
	 *
	 * @return JSONResponse|null The refusal.
	 *
	 * @spec openspec/changes/harden-listings-admin-write-surface/tasks.md#task-1
	 */
	public function urlRefusal(array $listing): ?JSONResponse {
		if (array_key_exists('directory', $listing) === false) {
			return null;
		}

		$directoryUrl = $listing['directory'];
		if (self::isUrl(value: $directoryUrl) === false) {
			return new JSONResponse(data: ['message' => $this->l10n->t('Invalid directory URL provided')], statusCode: 400);
		}

		try {
			$this->directoryService->validateOutboundUrl($directoryUrl);
		} catch (InvalidArgumentException $exception) {
			return $this->invalidUrl(exception: $exception);
		}

		return null;
	}//end urlRefusal()

	/**
	 * Whether a value is a non-empty, well-formed URL.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool True for a URL.
	 */
	private static function isUrl(mixed $value): bool {
		return empty($value) === false && filter_var($value, FILTER_VALIDATE_URL) !== false;
	}//end isUrl()

	/**
	 * The 400 for a directory URL the directory service refused, echoing why.
	 *
	 * @param InvalidArgumentException $exception The refusal.
	 *
	 * @return JSONResponse The answer.
	 */
	private function invalidUrl(InvalidArgumentException $exception): JSONResponse {
		return new JSONResponse(
			data: [
				'message' => $this->l10n->t('Invalid directory URL'),
				'error' => $exception->getMessage(),
			],
			statusCode: 400
		);
	}//end invalidUrl()

	/**
	 * Add a listing by syncing the directory at a URL, answering each failure.
	 *
	 * @param mixed $url The directory URL the caller posted.
	 *
	 * @return JSONResponse The sync result, or the refusal.
	 *
	 * @spec openspec/changes/harden-listings-admin-write-surface/tasks.md#task-2
	 */
	public function register(mixed $url): JSONResponse {
		try {
			$result = $this->directoryService->syncDirectory($url);
		} catch (InvalidArgumentException $exception) {
			// Validation errors: echo the caller's own input back as a safe message.
			return $this->invalidUrl(exception: $exception);
		} catch (GuzzleException $exception) {
			// Network/HTTP error: log server-side, return generic 502 — do not reflect
			// upstream response body (SSRF oracle risk).
			$this->logger?->warning('[ListingsController::add] Upstream directory fetch failed', ['error' => $exception->getMessage()]);
			return new JSONResponse(data: ['message' => $this->l10n->t('Failed to fetch directory data')], statusCode: 502);
		} catch (\Exception $exception) {
			// Unexpected error: log server-side (the logger writes the trace), return generic 500.
			$this->logger?->error('[ListingsController::add] Directory sync failed', ['exception' => $exception]);
			return new JSONResponse(data: ['message' => $this->l10n->t('Internal server error')], statusCode: 500);
		}//end try

		// Return the result as a JSON response.
		return new JSONResponse($result);
	}//end register()
}//end class
