<?php

/**
 * OpenCatalogi publication files.
 *
 * A publication's file going public or coming down with it: OpenRegister's
 * share and its publication window, and the withdrawal a withdrawn file carries
 * on itself as labels.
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
 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-carries-its-withdrawal-on-the-file-req-att-103
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use DateTime;
use Psr\Container\ContainerInterface;

/**
 * Publishes and withdraws the files of a publication through OpenRegister's file service.
 *
 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-carries-its-withdrawal-on-the-file-req-att-103
 */
final class PublicationFiles {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Server container, for OpenRegister's file service and file mapper.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * Withdraw one file of a publication through OpenRegister's file service.
	 *
	 * @param mixed $publication The publication object.
	 * @param int $fileId The file id.
	 *
	 * @return string|null Null when the file was withdrawn, else why it was not.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function unpublishFile(mixed $publication, int $fileId): ?string {
		try {
			$this->container->get('OCA\OpenRegister\Service\FileService')->unpublishFile(object: $publication, filePath: $fileId);
		} catch (\Throwable $e) {
			return $e->getMessage();
		}

		return null;
	}//end unpublishFile()

	/**
	 * End a file's own publication window now, keeping its start.
	 *
	 * The withdrawal of one attachment is recorded on the file itself
	 * (OpenRegister's file publication window), so no automatic path shares
	 * it again. An OpenRegister without file publication windows is left as
	 * it was.
	 *
	 * @param int $fileId The file id.
	 *
	 * @return string|null Null when the window ended (or there is none to end), else why it did not.
	 *
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-carries-its-withdrawal-on-the-file-req-att-103
	 */
	public function endFileWindow(int $fileId): ?string {
		return $this->setFileWindowEnd(fileId: $fileId, end: new DateTime());
	}//end endFileWindow()

	/**
	 * Share a file of this publication again through OpenRegister's file service.
	 *
	 * The file service resolves the file on THIS publication, so a file of
	 * another object is refused here and nothing else changes.
	 *
	 * @param mixed $publication The publication the file belongs to.
	 * @param int   $fileId      The file id.
	 *
	 * @return string|null Null when the file is shared again, else why it is not.
	 *
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-stays-withdrawn-req-att-104
	 */
	public function publishFile(mixed $publication, int $fileId): ?string {
		try {
			$this->container->get('OCA\OpenRegister\Service\FileService')->publishFile(object: $publication, file: $fileId);
		} catch (\Throwable $e) {
			return $e->getMessage();
		}

		return null;
	}//end publishFile()

	/**
	 * Reopen a file's own publication window: clear its end, keep its start.
	 *
	 * An OpenRegister without file publication windows is left as it was.
	 *
	 * @param int $fileId The file id.
	 *
	 * @return string|null Null when the window is open again (or there is none), else why it is not.
	 *
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-stays-withdrawn-req-att-104
	 */
	public function reopenFileWindow(int $fileId): ?string {
		return $this->setFileWindowEnd(fileId: $fileId, end: null);
	}//end reopenFileWindow()

	/**
	 * Set the end of a file's own publication window, keeping its start.
	 *
	 * An OpenRegister without file publication windows is left as it was.
	 *
	 * @param int           $fileId The file id.
	 * @param DateTime|null $end    The new end; null leaves the window open.
	 *
	 * @return string|null Null when the window is set (or there is none), else why it is not.
	 *
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-carries-its-withdrawal-on-the-file-req-att-103
	 */
	private function setFileWindowEnd(int $fileId, ?DateTime $end): ?string {
		try {
			$files = $this->container->get('OCA\OpenRegister\Files\Db\FileMapper');
			if (is_object($files) === false || method_exists($files, 'setPublicationWindowForFile') === false) {
				return null;
			}

			$current = ($files->findByFileIds([$fileId])[$fileId] ?? null);
			$window = 'OCA\OpenRegister\Files\Db\PublicationWindow';
			$files->setPublicationWindowForFile($fileId, new $window($current?->getPublished(), $end));
		} catch (\Throwable $e) {
			return $e->getMessage();
		}

		return null;
	}//end setFileWindowEnd()

	/**
	 * Keep why and by whom a file was withdrawn in its OpenRegister labels.
	 *
	 * OpenRegister's file metadata is a description, a category and labels.
	 * The description and category are the publisher's, so the withdrawal is
	 * kept as two labels next to the labels the file already has, which stay.
	 * A later withdrawal replaces the earlier pair.
	 *
	 * @param int    $fileId The file id.
	 * @param string $reason Why the file is withdrawn.
	 * @param string $editor Who withdrew it.
	 *
	 * @return string|null Null when kept (or OpenRegister has no file metadata), else why not.
	 *
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-carries-its-withdrawal-on-the-file-req-att-103
	 */
	public function recordFileWithdrawal(int $fileId, string $reason, string $editor): ?string {
		return $this->writeWithdrawalLabels(
			fileId: $fileId,
			withdrawal: [PublicationTransitions::WITHDRAWN_REASON_LABEL.$reason, PublicationTransitions::WITHDRAWN_BY_LABEL.$editor]
		);
	}//end recordFileWithdrawal()

	/**
	 * Remove a file's withdrawal labels when it is put back; its other labels stay.
	 *
	 * @param int $fileId The file id.
	 *
	 * @return string|null Null when cleared (or there was nothing to clear), else why not.
	 *
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-stays-withdrawn-req-att-104
	 */
	public function clearFileWithdrawal(int $fileId): ?string {
		return $this->writeWithdrawalLabels(fileId: $fileId, withdrawal: []);
	}//end clearFileWithdrawal()

	/**
	 * Write a file's labels as its own labels without any withdrawal, plus these.
	 *
	 * Nothing is written when there is nothing to add and nothing to remove.
	 *
	 * @param int           $fileId     The file id.
	 * @param array<string> $withdrawal The withdrawal labels to add.
	 *
	 * @return string|null Null when written or not needed, else why it failed.
	 */
	private function writeWithdrawalLabels(int $fileId, array $withdrawal): ?string {
		try {
			$service = $this->container->get('OCA\OpenRegister\Service\FileService');
			$labels  = $this->currentLabels(files: $this->container->get('OCA\OpenRegister\Files\Db\FileMapper'), fileId: $fileId);
			$next    = $this->labelsToWrite(labels: $labels, withdrawal: $withdrawal);
			if ($next !== null && $this->supportsMetadataChange(service: $service) === true) {
				$service->changeFileMetadata($this->metadataChange(fileId: $fileId, labels: $next));
			}
		} catch (\Throwable $e) {
			return $e->getMessage();
		}

		return null;
	}//end writeWithdrawalLabels()

	/**
	 * The labels a file should carry once its withdrawal labels are replaced, or null when nothing changes.
	 *
	 * @param array<string> $labels     The labels the file has.
	 * @param array<string> $withdrawal The withdrawal labels to add.
	 *
	 * @return array<string>|null The labels to write, or null to skip the write.
	 */
	private function labelsToWrite(array $labels, array $withdrawal): ?array {
		$kept = array_values(array_filter($labels, fn (string $label): bool => $this->isWithdrawalLabel(label: $label) === false));
		if ($withdrawal === [] && $kept === $labels) {
			return null;
		}

		return array_merge($kept, $withdrawal);
	}//end labelsToWrite()

	/**
	 * OpenRegister's metadata change for a file's labels.
	 *
	 * @param int           $fileId The file id.
	 * @param array<string> $labels The labels the file should carry.
	 *
	 * @return object The change value object.
	 */
	private function metadataChange(int $fileId, array $labels): object {
		$change = $this->metadataChangeClass();

		return new $change(fileId: $fileId, labels: $labels);
	}//end metadataChange()

	/**
	 * Whether OpenRegister's file service can change a file's metadata (an older OpenRegister cannot).
	 *
	 * @param object $service OpenRegister's FileService.
	 *
	 * @return bool
	 */
	private function supportsMetadataChange(object $service): bool {
		return method_exists($service, 'changeFileMetadata') === true && class_exists($this->metadataChangeClass()) === true;
	}//end supportsMetadataChange()

	/**
	 * OpenRegister's metadata change value object, named rather than imported because OpenRegister may be absent.
	 *
	 * @return string The class name.
	 */
	private function metadataChangeClass(): string {
		return 'OCA\\OpenRegister\\Service\\File\\FileMetadataChange';
	}//end metadataChangeClass()

	/**
	 * A file's OpenRegister labels, as strings; none when it has no metadata row.
	 *
	 * The caller looks the file mapper up inside its try, so a missing
	 * OpenRegister is reported as a failed write, never as no labels (which
	 * would overwrite the file's own labels).
	 *
	 * @param object $files  OpenRegister's file mapper.
	 * @param int    $fileId The file id.
	 *
	 * @return array<string> The labels.
	 *
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-stays-withdrawn-req-att-104
	 */
	private function currentLabels(object $files, int $fileId): array {
		$current = ($files->findByFileIds([$fileId])[$fileId] ?? null);
		if (is_object($current) === false || is_callable([$current, 'getLabels']) === false) {
			return [];
		}

		return array_values(array_map('strval', array_filter((array)($current->getLabels() ?? []), 'is_scalar')));
	}//end currentLabels()

	/**
	 * Whether a label is one of the two a withdrawal is kept under.
	 *
	 * @param string $label The label.
	 *
	 * @return boolean
	 */
	private function isWithdrawalLabel(string $label): bool {
		return str_starts_with($label, PublicationTransitions::WITHDRAWN_REASON_LABEL)
			|| str_starts_with($label, PublicationTransitions::WITHDRAWN_BY_LABEL);
	}//end isWithdrawalLabel()
}//end class
