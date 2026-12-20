<?php

/**
 * Reads and writes Woo requests through the consumed OpenRegister ObjectService.
 *
 * Split out of the controller so the controller is about HTTP and this is about
 * storage. An unconfigured register raises rather than returning an empty result:
 * a request store that answers "no requests" when it was never configured hides a
 * statutory backlog behind a clean-looking screen.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Disclosure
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
 * @spec openspec/specs/woo-request-intake/spec.md#requirement-a-woo-request-is-a-record-of-its-own-req-wri-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Disclosure;

use OCA\OpenCatalogi\Contract\InformationRequestStoreInterface;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\ReadsObjectProperties;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SaveActor;
use OCP\IAppConfig;
use RuntimeException;

/**
 * The storage surface for Woo requests.
 *
 * @spec openspec/specs/woo-request-intake/spec.md#requirement-a-woo-request-is-a-record-of-its-own-req-wri-001
 */
class WooRequestStore implements InformationRequestStoreInterface {
	use ReadsObjectProperties;

	/**
	 * How many requests the terms report reads.
	 *
	 * @var int
	 */
	private const PAGE = 1000;

	/**
	 * Cached OpenRegister ObjectService.
	 *
	 * @var object|null
	 */
	private ?object $objectService = null;

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $config Holds the register and schema identifiers.
	 * @param OpenRegisterLookup $openRegister Whether OpenRegister is installed, and its ObjectService.
	 */
	public function __construct(
		private readonly IAppConfig $config,
		private readonly OpenRegisterLookup $openRegister,
	) {

	}//end __construct()

	/**
	 * Resolve the consumed OpenRegister ObjectService.
	 *
	 * @return object The service.
	 *
	 * @throws RuntimeException When OpenRegister is unavailable.
	 *
	 * @spec exclude pure framework plumbing — resolves the consumed OR ObjectService.
	 */
	private function objects(): object {
		if ($this->objectService === null) {
			$this->objectService = $this->resolveObjects();
		}

		return $this->objectService;
	}//end objects()

	/**
	 * Resolve OpenRegister's ObjectService, refusing by name when it cannot be had.
	 *
	 * ADR-083: ask whether OpenRegister is installed before resolving it, so an instance
	 * without OpenRegister gets a named refusal instead of a container error nobody can act on.
	 *
	 * @return object The service.
	 *
	 * @throws RuntimeException When OpenRegister is missing or unavailable.
	 */
	private function resolveObjects(): object {
		if ($this->openRegister->isInstalled() === false) {
			throw new RuntimeException(
				message: 'OpenRegister is not installed, so Woo requests cannot be read or written.'
			);
		}

		try {
			return $this->openRegister->objectService();
		} catch (\Throwable $e) {
			throw $this->unavailable(previous: $e);
		}
	}//end resolveObjects()

	/**
	 * The refusal raised when OpenRegister is installed but cannot answer.
	 *
	 * @param \Throwable $previous What OpenRegister threw.
	 *
	 * @return RuntimeException The refusal.
	 */
	private function unavailable(\Throwable $previous): RuntimeException {
		return new RuntimeException(
			message: 'OpenRegister is unavailable, so Woo requests cannot be read or written.',
			code: 0,
			previous: $previous
		);
	}//end unavailable()

	/**
	 * The register and schema the requests live in.
	 *
	 * There is no empty-string fallback. An unconfigured context raises, naming
	 * the key, so an operator sees a fixable error instead of a screen reporting
	 * no Woo requests.
	 *
	 * @return array{register: string, schema: string} The identifiers.
	 *
	 * @throws RuntimeException When either key is unset.
	 *
	 * @spec exclude pure config plumbing — resolves the configured request register.
	 */
	private function target(): array {
		$register = trim($this->config->getValueString('opencatalogi', 'publication_register', ''));
		$schema = trim($this->config->getValueString('opencatalogi', 'woo_request_schema', ''));
		if ($register === '' || $schema === '') {
			throw new RuntimeException(
				message: 'Register configuration is not set for publication_register / woo_request_schema. '
					. 'Run the OpenCatalogi setup wizard or POST to /api/settings/load to initialise registers and schemas.'
			);
		}

		return ['register' => $register, 'schema' => $schema];
	}//end target()

	/**
	 * Write a request.
	 *
	 * @param array<string, mixed> $record The request.
	 * @param string $uuid The id to write to, empty for a new one.
	 *
	 * @return array<string, mixed> The stored request.
	 *
	 * @throws RuntimeException When the register is unresolvable or the write fails.
	 *
	 * @spec openspec/specs/woo-request-intake/spec.md#requirement-a-woo-request-is-a-record-of-its-own-req-wri-001
	 */
	public function save(array $record, string $uuid = ''): array {
		$target = $this->target();

		return $this->asArray(
			object: $this->objects()->saveObject(
				object: $record,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: $target['register'], schema: $target['schema']),
					uuid: $uuid,
					actor: new SaveActor(unowned: true)
				),
				_rbac: false,
				_multitenancy: false
			)
		);

	}//end save()

	/**
	 * Read one request, or null when there is no such request.
	 *
	 * @param string $requestId The request.
	 *
	 * @return array<string, mixed>|null The request.
	 *
	 * @throws RuntimeException When the register is unresolvable.
	 *
	 * @spec openspec/specs/woo-request-intake/spec.md#requirement-a-woo-request-is-a-record-of-its-own-req-wri-001
	 */
	public function find(string $requestId): ?array {
		$target = $this->target();

		try {
			$options = new ObjectFindOptions(register: $target['register'], schema: $target['schema']);
			$found = $this->asArray(object: $this->objects()->find(id: $requestId, options: $options));
		} catch (\Throwable $e) {
			return null;
		}

		if ($found === []) {
			return null;
		}

		$found['id'] = ($found['id'] ?? $requestId);

		return $found;
	}//end find()

	/**
	 * The Woo request with this reference, or null when there is none.
	 *
	 * @param string $reference The request's case reference, e.g. WOO-2026-031.
	 *
	 * @return array<string, mixed>|null The request, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-verify-scenarios/specs/woo-transparency/spec.md#requirement-opening-a-batch-gathers-the-documents-of-the-woo-request-req-cvs-004
	 */
	public function byReference(string $reference): ?array {
		$reference = trim($reference);
		if ($reference === '') {
			return null;
		}

		foreach ($this->searchRows(filters: ['reference' => $reference], limit: 2) as $request) {
			if ((string)($request['reference'] ?? '') === $reference) {
				return $request;
			}
		}

		return null;
	}//end byReference()

	/**
	 * Every stored request.
	 *
	 * @return array<int, array<string, mixed>> The requests.
	 *
	 * @throws RuntimeException When the register is unresolvable or unreadable.
	 *
	 * @spec openspec/specs/woo-request-intake/spec.md#requirement-terms-met-and-missed-are-reported-req-wri-006
	 */
	public function all(): array {
		return $this->searchRows(filters: [], limit: self::PAGE);
	}//end all()

	/**
	 * The stored requests matching the filters, as arrays.
	 *
	 * @param array<string, mixed> $filters Extra query terms.
	 * @param int                  $limit   The most rows to read.
	 *
	 * @return array<int, array<string, mixed>> The requests.
	 *
	 * @throws RuntimeException When the register is unresolvable or unreadable.
	 */
	private function searchRows(array $filters, int $limit): array {
		$target = $this->target();
		$query = array_merge(['@self' => ['register' => $target['register'], 'schema' => $target['schema']]], $filters, ['_limit' => $limit]);
		$result = $this->objects()->searchObjectsPaginated(query: $query, _rbac: false, _multitenancy: false);

		return array_map(
			fn ($row): array => $this->asArray(object: $row),
			array_values((array)($result['results'] ?? []))
		);
	}//end searchRows()
}//end class
