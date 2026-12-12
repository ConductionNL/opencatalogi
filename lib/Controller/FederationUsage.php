<?php

/**
 * OpenCatalogi federation usage counting.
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
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/tasks.md#task-2.1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\PublicationUsage;
use OCA\OpenCatalogi\Contract\UsageCounterServiceInterface;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Counts the public reads of a publication of this instance on the federation endpoint (ANA-001).
 *
 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/tasks.md#task-2.1
 */
final class FederationUsage {

	/**
	 * The usage counter; null counts nothing.
	 *
	 * @var UsageCounterServiceInterface|null
	 */
	private readonly ?UsageCounterServiceInterface $usageCounter;

	/**
	 * Constructor.
	 *
	 * @param OptionalServices $services Resolves the usage counter; without one nothing is counted.
	 * @param LoggerInterface|null $logger PSR-3 logger.
	 */
	public function __construct(
		OptionalServices $services,
		private readonly ?LoggerInterface $logger = null,
	) {
		$this->usageCounter = $services->get(class: UsageCounterServiceInterface::class);
	}//end __construct()

	/**
	 * Count a served detail answer of a publication of this instance as a view.
	 *
	 * @param string $publicationId The publication id the caller asked for.
	 * @param IRequest $request The request, for its method and user agent.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/tasks.md#task-2.1
	 */
	public function countView(string $publicationId, IRequest $request): void {
		$this->countReach(usage: new PublicationUsage(publicationId: $publicationId, kind: UsageCounterServiceInterface::KIND_VIEW), request: $request);
	}//end countView()

	/**
	 * Count a served file of a publication as a download; an error answer counts nothing.
	 *
	 * @param Response $response The download answer.
	 * @param string $publicationId The publication id the caller asked for.
	 * @param IRequest $request The request, for its method and user agent.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/tasks.md#task-2.1
	 */
	public function countDownload(Response $response, string $publicationId, IRequest $request): void {
		if ($response instanceof DataDownloadResponse) {
			$download = new PublicationUsage(publicationId: $publicationId, kind: UsageCounterServiceInterface::KIND_DOWNLOAD);
			$this->countReach(usage: $download, request: $request);
		}
	}//end countDownload()

	/**
	 * Count one public read of a publication of this instance, never failing the read.
	 *
	 * The federation endpoint is a public read path like publications#show, so a
	 * successful detail answer is a view and a served file a download (ANA-001).
	 * HEAD requests are not counted, and a counter failure is logged and swallowed.
	 *
	 * @param PublicationUsage $usage The publication and the kind of read.
	 * @param IRequest $request The request, for its method and user agent.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/tasks.md#task-2.1
	 */
	private function countReach(PublicationUsage $usage, IRequest $request): void {
		if ($this->usageCounter === null || strtoupper((string)$request->getMethod()) === 'HEAD') {
			return;
		}

		try {
			$this->usageCounter->increment(usage: $usage, userAgent: $request->getHeader('User-Agent'));
		} catch (\Throwable $e) {
			$this->logger?->warning('[FederationController] usage count failed (swallowed)', ['error' => $e->getMessage()]);
		}
	}//end countReach()
}//end class
