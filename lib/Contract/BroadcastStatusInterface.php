<?php
/**
 * Contract of the federation broadcast status, for callers in other components.
 *
 * @category Contract
 * @package  OCA\OpenCatalogi\Contract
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
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Contract;

/**
 * Where this directory's broadcasts to its peers stand.
 *
 * Callers outside Service/ depend on this interface instead of on the class.
 *
 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
 */
interface BroadcastStatusInterface {

	/**
	 * Whether broadcasts go through OpenRegister's webhook delivery.
	 *
	 * @return bool False when OpenRegister is absent or older than per-target delivery.
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
	 */
	public function available(): bool;

	/**
	 * One line per peer from the newest delivery log row, dead letters first.
	 *
	 * @return list<array{url: string, status: string, attempts: int, nextRetryAt: ?string, lastError: ?string, statusCode: ?int, at: ?string}>
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
	 */
	public function status(): array;
}//end interface
