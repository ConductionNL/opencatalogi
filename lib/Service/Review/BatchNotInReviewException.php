<?php

/**
 * Raised when a review move is asked of a Woo batch that is not in review.
 *
 * @category Exception
 * @package  OCA\OpenCatalogi\Service\Review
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
 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-a-rejected-batch-or-document-goes-back-to-its-author-with-the-reason-req-wrv-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Review;

use RuntimeException;

/**
 * The batch is not `ready_for_review`, so the review move is refused; a caller answers 409.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-a-rejected-batch-or-document-goes-back-to-its-author-with-the-reason-req-wrv-002
 */
class BatchNotInReviewException extends RuntimeException {
}//end class
