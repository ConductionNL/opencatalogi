<?php

/**
 * OpenRegister's ObjectService, called with the parameters of openregister 2.1.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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
 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use InvalidArgumentException;

/**
 * OpenRegister's ObjectService behind the call shape of openregister 2.1.
 *
 * From openregister 2.2 saveObject(), find(), deleteObject(), renderEntity(),
 * searchObjectsPaginated(), searchObjects() and searchObjectsBySlug() take the
 * register, schema, uuid, extend and policy flags as option objects. This
 * release line calls them with the 2.1 parameters, by name or by position; this
 * class passes them on in the shape the installed OpenRegister takes, and to an
 * OpenRegister without option objects exactly as given. Every other method is
 * forwarded unchanged.
 *
 * @method mixed buildSearchQuery(mixed ...$arguments)
 * @method mixed count(mixed ...$arguments)
 * @method mixed findAll(mixed ...$arguments)
 * @method mixed findByRelations(mixed ...$arguments)
 * @method mixed getObject(mixed ...$arguments)
 * @method mixed getObjectUsedBy(mixed ...$arguments)
 * @method mixed getObjectUses(mixed ...$arguments)
 * @method mixed getPermissionHandler(mixed ...$arguments)
 * @method mixed getRegister(mixed ...$arguments)
 * @method mixed getSchema(mixed ...$arguments)
 * @method mixed setObject(mixed ...$arguments)
 * @method mixed setRegister(mixed ...$arguments)
 * @method mixed setSchema(mixed ...$arguments)
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods) One public method per ObjectService method whose call shape changed.
 *
 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
 */
class ObjectServiceBridge {

	/**
	 * The namespace of openregister 2.2's option objects.
	 *
	 * @var string
	 */
	private const CONTRACT = 'OCA\OpenRegister\Contract\\';

	/**
	 * The parameters of saveObject() in openregister 2.1, in order.
	 *
	 * @var list<string>
	 */
	private const SAVE = [
		'object', 'extend', 'register', 'schema', 'uuid', '_rbac', '_multitenancy', 'silent', '_validation',
		'uploadedFiles', 'currentUser', 'failIfExists', '_unowned', '_dedupOverride', '_owner', '_organisation',
	];

	/**
	 * The parameters of find() in openregister 2.1, in order.
	 *
	 * @var list<string>
	 */
	private const FIND = ['id', '_extend', 'files', 'register', 'schema', '_rbac', '_multitenancy', '_render', '_audit'];

	/**
	 * The parameters of deleteObject() in openregister 2.1, in order.
	 *
	 * @var list<string>
	 */
	private const DELETE = ['uuid', 'register', 'schema', '_rbac', '_multitenancy', '_retentionSweep', 'currentUser', 'permanent'];

	/**
	 * The parameters of searchObjectsPaginated() in openregister 2.1, in order.
	 *
	 * @var list<string>
	 */
	private const SEARCH_PAGINATED = ['query', '_rbac', '_multitenancy', 'deleted', 'ids', 'uses', 'views'];

	/**
	 * The parameters of searchObjects() in openregister 2.1, in order.
	 *
	 * @var list<string>
	 */
	private const SEARCH = ['query', '_rbac', '_multitenancy', 'ids', 'uses', 'views', '_viewScopeRequired'];

	/**
	 * The parameters of searchObjectsBySlug() in openregister 2.1, in order.
	 *
	 * @var list<string>
	 */
	private const SEARCH_BY_SLUG = ['registerSlug', 'schemaSlug', 'filters', '_rbac', '_multitenancy'];

	/**
	 * The parameters of renderEntity() in openregister 2.1, in order.
	 *
	 * @var list<string>
	 */
	private const RENDER = ['entity', '_extend', 'depth', 'filter', 'fields', 'unset', '_rbac', '_multitenancy'];

	/**
	 * Openregister 2.2's selection of what renderEntity() renders.
	 *
	 * @var string
	 */
	private const RENDER_SELECTION = 'OCA\OpenRegister\Kernel\Contracts\RenderSelection';

	/**
	 * OpenRegister's ObjectService.
	 *
	 * @var object|null
	 */
	private ?object $objectService;

	/**
	 * Wrap OpenRegister's ObjectService.
	 *
	 * @param object|null $objectService OpenRegister's ObjectService.
	 *
	 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
	 */
	public function __construct(?object $objectService) {
		$this->objectService = $objectService;
	}//end __construct()

	/**
	 * Save an object, with the parameters of openregister 2.1.
	 *
	 * @param mixed ...$arguments The 2.1 arguments, by name or by position.
	 *
	 * @return mixed The saved object.
	 *
	 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
	 */
	public function saveObject(mixed ...$arguments): mixed {
		$call = $this->named(arguments: $arguments, parameters: self::SAVE);
		if ($this->takesOptions() === false) {
			return $this->objectService->saveObject(...$arguments);
		}

		$options = $this->contract(
			name: 'ObjectSaveOptions',
			target: $this->target(call: $call),
			uuid: ($call['uuid'] ?? null),
			extend: ($call['extend'] ?? []),
			uploadedFiles: ($call['uploadedFiles'] ?? null),
			policy: $this->contract(
				name: 'SavePolicy',
				silent: ($call['silent'] ?? false),
				validation: ($call['_validation'] ?? true),
				failIfExists: ($call['failIfExists'] ?? false),
				dedupOverride: ($call['_dedupOverride'] ?? false),
			),
			actor: $this->contract(
				name: 'SaveActor',
				currentUser: ($call['currentUser'] ?? null),
				owner: ($call['_owner'] ?? null),
				unowned: ($call['_unowned'] ?? false),
				organisation: ($call['_organisation'] ?? null),
			),
		);

		return $this->objectService->saveObject(
			object: $call['object'],
			options: $options,
			_rbac: ($call['_rbac'] ?? true),
			_multitenancy: ($call['_multitenancy'] ?? true)
		);
	}//end saveObject()

	/**
	 * Find an object, with the parameters of openregister 2.1.
	 *
	 * @param mixed ...$arguments The 2.1 arguments, by name or by position.
	 *
	 * @return mixed The object, or null.
	 *
	 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
	 */
	public function find(mixed ...$arguments): mixed {
		$call = $this->named(arguments: $arguments, parameters: self::FIND);
		if ($this->takesOptions() === false) {
			return $this->objectService->find(...$arguments);
		}

		$options = $this->contract(
			name: 'ObjectFindOptions',
			register: ($call['register'] ?? null),
			schema: ($call['schema'] ?? null),
			extend: ($call['_extend'] ?? []),
			files: ($call['files'] ?? false),
			render: ($call['_render'] ?? true),
			audit: ($call['_audit'] ?? true),
		);

		return $this->objectService->find(
			id: $call['id'],
			options: $options,
			_rbac: ($call['_rbac'] ?? true),
			_multitenancy: ($call['_multitenancy'] ?? true)
		);
	}//end find()

	/**
	 * Delete an object, with the parameters of openregister 2.1.
	 *
	 * @param mixed ...$arguments The 2.1 arguments, by name or by position.
	 *
	 * @return mixed Whether it was deleted.
	 *
	 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
	 */
	public function deleteObject(mixed ...$arguments): mixed {
		$call = $this->named(arguments: $arguments, parameters: self::DELETE);
		if ($this->takesOptions() === false) {
			return $this->objectService->deleteObject(...$arguments);
		}

		$deletion = $this->contract(
			name: 'ObjectDeletion',
			uuid: $call['uuid'],
			target: $this->target(call: $call),
			currentUser: ($call['currentUser'] ?? null),
			permanent: ($call['permanent'] ?? false),
		);

		return $this->objectService->deleteObject(
			deletion: $deletion,
			_rbac: ($call['_rbac'] ?? true),
			_multitenancy: ($call['_multitenancy'] ?? true),
			_retentionSweep: ($call['_retentionSweep'] ?? false)
		);
	}//end deleteObject()

	/**
	 * Search one page of objects, with the parameters of openregister 2.1.
	 *
	 * @param mixed ...$arguments The 2.1 arguments, by name or by position.
	 *
	 * @return mixed The page.
	 *
	 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
	 */
	public function searchObjectsPaginated(mixed ...$arguments): mixed {
		$call = $this->named(arguments: $arguments, parameters: self::SEARCH_PAGINATED);
		if ($this->takesOptions() === false) {
			return $this->objectService->searchObjectsPaginated(...$arguments);
		}

		$options = $this->contract(
			name: 'SearchOptions',
			selection: $this->selection(call: $call),
			views: ($call['views'] ?? null),
			deleted: ($call['deleted'] ?? false),
		);

		return $this->objectService->searchObjectsPaginated(
			query: ($call['query'] ?? []),
			_rbac: ($call['_rbac'] ?? true),
			_multitenancy: ($call['_multitenancy'] ?? true),
			options: $options
		);
	}//end searchObjectsPaginated()

	/**
	 * Search objects, with the parameters of openregister 2.1.
	 *
	 * @param mixed ...$arguments The 2.1 arguments, by name or by position.
	 *
	 * @return mixed The objects, or their count.
	 *
	 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
	 */
	public function searchObjects(mixed ...$arguments): mixed {
		$call = $this->named(arguments: $arguments, parameters: self::SEARCH);
		if ($this->takesOptions() === false) {
			return $this->objectService->searchObjects(...$arguments);
		}

		$options = $this->contract(
			name: 'SearchOptions',
			selection: $this->selection(call: $call),
			views: ($call['views'] ?? null),
			viewScopeRequired: ($call['_viewScopeRequired'] ?? false),
		);

		return $this->objectService->searchObjects(
			query: ($call['query'] ?? []),
			_rbac: ($call['_rbac'] ?? true),
			_multitenancy: ($call['_multitenancy'] ?? true),
			options: $options
		);
	}//end searchObjects()

	/**
	 * Search objects by register and schema slug, with the parameters of openregister 2.1.
	 *
	 * @param mixed ...$arguments The 2.1 arguments, by name or by position.
	 *
	 * @return mixed The objects, or their count.
	 *
	 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
	 */
	public function searchObjectsBySlug(mixed ...$arguments): mixed {
		$call = $this->named(arguments: $arguments, parameters: self::SEARCH_BY_SLUG);
		if ($this->takesOptions() === false) {
			return $this->objectService->searchObjectsBySlug(...$arguments);
		}

		return $this->objectService->searchObjectsBySlug(
			target: $this->contract(name: 'RegisterSchemaSlugs', register: $call['registerSlug'], schema: $call['schemaSlug']),
			filters: ($call['filters'] ?? []),
			_rbac: ($call['_rbac'] ?? true),
			_multitenancy: ($call['_multitenancy'] ?? true)
		);
	}//end searchObjectsBySlug()

	/**
	 * Render an object, with the parameters of openregister 2.1.
	 *
	 * Openregister 2.2 has no render depth; a 2.1 depth is not passed on.
	 *
	 * @param mixed ...$arguments The 2.1 arguments, by name or by position.
	 *
	 * @return mixed The rendered object.
	 *
	 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
	 */
	public function renderEntity(mixed ...$arguments): mixed {
		$call = $this->named(arguments: $arguments, parameters: self::RENDER);
		if ($this->takesOptions() === false) {
			return $this->objectService->renderEntity(...$arguments);
		}

		$class     = self::RENDER_SELECTION;
		$selection = new $class(
			extend: ($call['_extend'] ?? []),
			filter: ($call['filter'] ?? []),
			fields: ($call['fields'] ?? []),
			unset: ($call['unset'] ?? []),
		);

		return $this->objectService->renderEntity(
			entity: $call['entity'],
			selection: $selection,
			_rbac: ($call['_rbac'] ?? true),
			_multitenancy: ($call['_multitenancy'] ?? true)
		);
	}//end renderEntity()

	/**
	 * Run an operation in OpenRegister's system scope.
	 *
	 * @param callable $operation The operation.
	 *
	 * @return mixed Its answer.
	 *
	 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
	 */
	public function runAsSystem(callable $operation): mixed {
		return $this->objectService->runAsSystem($operation);
	}//end runAsSystem()

	/**
	 * Run an operation as a user.
	 *
	 * @param \OCP\IUser $user      The user.
	 * @param callable   $operation The operation.
	 *
	 * @return mixed Its answer.
	 *
	 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
	 */
	public function runAs(\OCP\IUser $user, callable $operation): mixed {
		return $this->objectService->runAs($user, $operation);
	}//end runAs()

	/**
	 * Run an operation as an anonymous reader.
	 *
	 * @param callable $operation The operation.
	 *
	 * @return mixed Its answer.
	 *
	 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
	 */
	public function runAsAnonymous(callable $operation): mixed {
		return $this->objectService->runAsAnonymous($operation);
	}//end runAsAnonymous()

	/**
	 * Forward any other method unchanged.
	 *
	 * @param string            $name      The method.
	 * @param array<int|string, mixed> $arguments Its arguments.
	 *
	 * @return mixed Its answer.
	 *
	 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
	 */
	public function __call(string $name, array $arguments): mixed {
		return $this->objectService->$name(...$arguments);
	}//end __call()

	/**
	 * Whether the installed OpenRegister takes option objects (openregister 2.2 and later).
	 *
	 * @return bool
	 */
	private function takesOptions(): bool {
		return class_exists(self::CONTRACT . 'ObjectSaveOptions');
	}//end takesOptions()

	/**
	 * The arguments of a call keyed by their 2.1 parameter names.
	 *
	 * @param array<int|string, mixed> $arguments  The arguments, by name or by position.
	 * @param list<string>             $parameters The 2.1 parameters, in order.
	 *
	 * @return array<string, mixed> The arguments by name.
	 *
	 * @throws InvalidArgumentException For an argument 2.1 does not have.
	 */
	private function named(array $arguments, array $parameters): array {
		$named = [];
		foreach ($arguments as $key => $value) {
			$name = $key;
			if (is_int($key) === true) {
				$name = ($parameters[$key] ?? '');
			}

			if (in_array($name, $parameters, true) === false) {
				throw new InvalidArgumentException('Unknown named parameter $' . $key);
			}

			$named[$name] = $value;
		}

		return $named;
	}//end named()

	/**
	 * Openregister 2.2's register and schema target of a call.
	 *
	 * @param array<string, mixed> $call The arguments by name.
	 *
	 * @return object The target.
	 */
	private function target(array $call): object {
		return $this->contract(name: 'ObjectFindTarget', register: ($call['register'] ?? null), schema: ($call['schema'] ?? null));
	}//end target()

	/**
	 * Openregister 2.2's id and uses selection of a search.
	 *
	 * @param array<string, mixed> $call The arguments by name.
	 *
	 * @return object The selection.
	 */
	private function selection(array $call): object {
		return $this->contract(name: 'ObjectSelection', ids: ($call['ids'] ?? null), uses: ($call['uses'] ?? null));
	}//end selection()

	/**
	 * One of openregister 2.2's option objects.
	 *
	 * @param string $name      The class in OCA\OpenRegister\Contract.
	 * @param mixed  ...$fields Its fields, by name.
	 *
	 * @return object The option object.
	 */
	private function contract(string $name, mixed ...$fields): object {
		$class = self::CONTRACT . $name;
		return new $class(...$fields);
	}//end contract()
}//end class
