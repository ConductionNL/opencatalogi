<?php

/**
 * OpenCatalogi plain summary store.
 *
 * Reads a publication for the officer who drafts or accepts its plain language
 * summary, refusing one they may not change, and stores the accepted summary as
 * that officer.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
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
 * @spec openspec/changes/archive/2026-11-25-publication-plain-language-and-translation/specs/publications/spec.md#requirement-a-drafted-plain-summary-is-a-suggestion-an-officer-accepts-req-ppl-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Reads and writes the publication a plain summary belongs to, as the caller.
 *
 * @spec openspec/changes/archive/2026-11-25-publication-plain-language-and-translation/specs/publications/spec.md#requirement-a-drafted-plain-summary-is-a-suggestion-an-officer-accepts-req-ppl-002
 */
final class PlainSummaryStore {

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterLookupInterface $openRegister The publication register and its object service.
	 * @param PublicationRights $rights Whether the caller may update the publication.
	 * @param IL10N $l10n The translator.
	 * @param LoggerInterface $logger The logger.
	 */
	public function __construct(
		private readonly OpenRegisterLookupInterface $openRegister,
		private readonly PublicationRights $rights,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Store the publication with its accepted plain summary, as the caller.
	 *
	 * @param string $publicationId The publication.
	 * @param array<string, mixed> $record The publication record to store.
	 *
	 * @return void
	 *
	 * @throws PlainSummaryRefusal 503 when it could not be stored.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-plain-language-and-translation/specs/publications/spec.md#requirement-a-drafted-plain-summary-is-a-suggestion-an-officer-accepts-req-ppl-002
	 */
	public function save(string $publicationId, array $record): void {
		try {
			$this->openRegister->objectService()->saveObject(
				object: $record,
				options: $this->saveOptions(publicationId: $publicationId),
				_rbac: true
			);
		} catch (\Throwable $e) {
			$this->logger->warning('[PlainLanguageDrafter] The plain summary could not be stored: ' . $e->getMessage());
			$message = $this->l10n->t('The plain language summary could not be stored.');
			throw new PlainSummaryRefusal(reason: 'not-stored', status: 503, message: $message);
		}

	}//end save()

	/**
	 * Where the summary is saved: on the publication itself, in the publication register.
	 *
	 * @param string $publicationId The publication.
	 *
	 * @return ObjectSaveOptions The save options.
	 */
	private function saveOptions(string $publicationId): ObjectSaveOptions {
		$target = $this->publicationRegister();

		return new ObjectSaveOptions(
			target: new ObjectFindTarget(register: $target['register'], schema: $target['schema']),
			uuid: $publicationId
		);
	}//end saveOptions()

	/**
	 * The publication, when the caller may read it and may update it. The caller is signed in.
	 *
	 * @param string $publicationId The publication id.
	 *
	 * @return object The publication as OpenRegister returned it.
	 *
	 * @throws PlainSummaryRefusal 404 when it cannot be read, 403 without the update right, 503 when the register fails.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-plain-language-and-translation/specs/publications/spec.md#requirement-a-drafted-plain-summary-is-a-suggestion-an-officer-accepts-req-ppl-002
	 */
	public function writable(string $publicationId): object {
		$publication = $this->findPublication(publicationId: $publicationId);
		if ($this->rights->mayUpdate(publication: $publication) === false) {
			throw new PlainSummaryRefusal(
				reason: 'forbidden',
				status: 403,
				message: $this->l10n->t('You may not change this publication.')
			);
		}

		return $publication;

	}//end writable()

	/**
	 * Read the publication as the caller.
	 *
	 * @param string $publicationId The publication.
	 *
	 * @return object The publication.
	 *
	 * @throws PlainSummaryRefusal 404 when it is not there or not readable, 503 when the register is unavailable.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-plain-language-and-translation/specs/publications/spec.md#requirement-a-drafted-plain-summary-is-a-suggestion-an-officer-accepts-req-ppl-002
	 */
	private function findPublication(string $publicationId): object {
		try {
			$target = $this->publicationRegister();
			$objects = $this->openRegister->objectService();
			$options = new ObjectFindOptions(register: $target['register'], schema: $target['schema']);
			$publication = $objects->find(id: $publicationId, options: $options, _rbac: true);
		} catch (\Throwable $e) {
			throw $this->readRefusal(exception: $e);
		}

		if (is_object($publication) === false) {
			throw new PlainSummaryRefusal(reason: 'not-found', status: 404);
		}

		return $publication;

	}//end findPublication()

	/**
	 * The refusal for a publication that could not be read.
	 *
	 * Not there, or not readable by this caller: both answer 404, so an id
	 * nobody may read does not confirm that it exists.
	 *
	 * @param \Throwable $exception What the read threw.
	 *
	 * @return PlainSummaryRefusal 404, or 503 when the register itself failed.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-plain-language-and-translation/specs/publications/spec.md#requirement-a-drafted-plain-summary-is-a-suggestion-an-officer-accepts-req-ppl-002
	 */
	private function readRefusal(\Throwable $exception): PlainSummaryRefusal {
		$class = get_class($exception);
		if (str_ends_with($class, 'DoesNotExistException') === true || str_ends_with($class, 'NotAuthorizedException') === true) {
			return new PlainSummaryRefusal(reason: 'not-found', status: 404);
		}

		$this->logger->warning('[PlainLanguageDrafter] The publication could not be read: ' . $exception->getMessage());
		return new PlainSummaryRefusal(reason: 'register-unavailable', status: 503);

	}//end readRefusal()

	/**
	 * The configured publication register and schema.
	 *
	 * @return array<string, string> The register and schema identifiers.
	 */
	private function publicationRegister(): array {
		return $this->openRegister->registerConfiguration(registerKey: 'publication_register', schemaKey: 'publication_schema');

	}//end publicationRegister()
}//end class
