<?php

/**
 * Tests for the bridge from openregister 2.1's ObjectService call shape to the installed one.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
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

namespace Unit\Service;

use InvalidArgumentException;
use OCA\OpenCatalogi\Service\ObjectServiceBridge;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Records every call it gets, by method and argument name.
 */
class RecordingObjectService {

	/**
	 * The calls, in order.
	 *
	 * @var list<array{0: string, 1: array<int|string, mixed>}>
	 */
	public array $calls = [];

	/**
	 * Record a call.
	 *
	 * @param string                   $name      The method.
	 * @param array<int|string, mixed> $arguments The arguments.
	 *
	 * @return string The method name.
	 */
	public function __call(string $name, array $arguments): string {
		$this->calls[] = [$name, $arguments];
		return $name;
	}//end __call()
}//end class

/**
 * The bridge against an OpenRegister without option objects (2.1) and with them (2.2).
 *
 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
 */
#[CoversClass(ObjectServiceBridge::class)]
class ObjectServiceBridgeTest extends TestCase {

	/**
	 * Against 2.1, a call reaches OpenRegister with exactly the arguments given.
	 *
	 * @return void
	 */
	public function testWithout22OptionsTheCallPassesThroughUnchanged(): void {
		if (class_exists('OCA\OpenRegister\Contract\ObjectSaveOptions') === true) {
			$this->markTestSkipped(message: 'The installed OpenRegister takes option objects.');
		}

		$inner  = new RecordingObjectService();
		$bridge = new ObjectServiceBridge(objectService: $inner);

		$bridge->find('id-1', [], false, 'reg', 'sch');
		$bridge->saveObject(object: ['a' => 1], register: 'reg', schema: 'sch', _rbac: false);

		$this->assertSame(
			expected: [
				['find', ['id-1', [], false, 'reg', 'sch']],
				['saveObject', ['object' => ['a' => 1], 'register' => 'reg', 'schema' => 'sch', '_rbac' => false]],
			],
			actual: $inner->calls
		);
	}//end testWithout22OptionsTheCallPassesThroughUnchanged()

	/**
	 * A method the bridge does not translate is forwarded unchanged.
	 *
	 * @return void
	 */
	public function testAnyOtherMethodIsForwarded(): void {
		$inner  = new RecordingObjectService();
		$bridge = new ObjectServiceBridge(objectService: $inner);

		$this->assertSame(expected: 'buildSearchQuery', actual: $bridge->buildSearchQuery(['q' => 'x']));
		$this->assertSame(expected: [['buildSearchQuery', [['q' => 'x']]]], actual: $inner->calls);
	}//end testAnyOtherMethodIsForwarded()

	/**
	 * An argument openregister 2.1 does not have is refused, as PHP refuses it.
	 *
	 * @return void
	 */
	public function testAnUnknownArgumentIsRefused(): void {
		$bridge = new ObjectServiceBridge(objectService: new RecordingObjectService());

		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'Unknown named parameter $deleted');
		$bridge->find(id: 'x', deleted: true);
	}//end testAnUnknownArgumentIsRefused()

	/**
	 * Against 2.2, the 2.1 arguments arrive as openregister's option objects.
	 *
	 * Runs alone: it declares stand-ins for openregister 2.2's option classes.
	 *
	 * @return void
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testWith22OptionsTheArgumentsBecomeOptionObjects(): void {
		self::declareOptionClasses();
		$inner  = new RecordingObjectService();
		$bridge = new ObjectServiceBridge(objectService: $inner);

		$bridge->saveObject(['a' => 1], ['x'], 'reg', 'sch', 'uuid-1', false, false, true);
		$bridge->find(id: 'id-1', _extend: ['y'], register: 'reg', _rbac: false);
		$bridge->deleteObject(uuid: 'uuid-1', register: 'reg', schema: 'sch', permanent: true);
		$bridge->searchObjectsPaginated(query: ['q' => 1], _rbac: false, deleted: true, ids: ['a']);
		$bridge->searchObjectsBySlug('publication', 'catalog', ['f' => 1]);
		$bridge->renderEntity(entity: 'row', _extend: ['z'], depth: 2, _multitenancy: false);

		[$save, $find, $delete, $search, $bySlug, $render] = array_column($inner->calls, 1);

		$this->assertSame(expected: ['object', 'options', '_rbac', '_multitenancy'], actual: array_keys($save));
		$this->assertSame(expected: ['reg', 'sch'], actual: [$save['options']->target->register, $save['options']->target->schema]);
		$this->assertSame(expected: ['uuid-1', ['x'], true], actual: [$save['options']->uuid, $save['options']->extend, $save['options']->policy->silent]);
		$this->assertFalse(condition: $save['_rbac']);

		$this->assertSame(
			expected: ['id-1', ['y'], 'reg', null, false],
			actual: [$find['id'], $find['options']->extend, $find['options']->register, $find['options']->schema, $find['_rbac']]
		);

		$deletion = $delete['deletion'];
		$this->assertSame(
			expected: ['uuid-1', 'reg', 'sch', true],
			actual: [$deletion->uuid, $deletion->target->register, $deletion->target->schema, $deletion->permanent]
		);

		$this->assertSame(
			expected: [['q' => 1], false, true, ['a']],
			actual: [$search['query'], $search['_rbac'], $search['options']->deleted, $search['options']->selection->ids]
		);

		$this->assertSame(
			expected: ['publication', 'catalog', ['f' => 1]],
			actual: [$bySlug['target']->register, $bySlug['target']->schema, $bySlug['filters']]
		);

		$this->assertSame(expected: ['row', ['z'], false], actual: [$render['entity'], $render['selection']->extend, $render['_multitenancy']]);
	}//end testWith22OptionsTheArgumentsBecomeOptionObjects()

	/**
	 * Declare stand-ins for openregister 2.2's option classes it cannot load, with their constructor parameter names.
	 *
	 * @return void
	 */
	private static function declareOptionClasses(): void {
		$classes = [
			'Contract\ObjectFindTarget' => '$register = null, $schema = null',
			'Contract\SavePolicy' => '$silent = false, $validation = true, $failIfExists = false, $dedupOverride = false',
			'Contract\SaveActor' => '$currentUser = null, $owner = null, $unowned = false, $organisation = null',
			'Contract\ObjectSaveOptions' => '$target = null, $uuid = null, $extend = [], $uploadedFiles = null, $policy = null, $actor = null',
			'Contract\ObjectFindOptions' => '$register = null, $schema = null, $extend = [], $files = false, $render = true, $audit = true',
			'Contract\ObjectDeletion' => '$uuid = "", $target = null, $currentUser = null, $permanent = false, $reach = null',
			'Contract\ObjectSelection' => '$ids = null, $uses = null',
			'Contract\SearchOptions' => '$selection = null, $views = null, $viewScopeRequired = false, $deleted = false',
			'Contract\RegisterSchemaSlugs' => '$register = "", $schema = ""',
			'Kernel\Contracts\RenderSelection' => '$extend = [], $filter = [], $fields = [], $unset = []',
		];
		foreach ($classes as $class => $parameters) {
			if (class_exists('OCA\\OpenRegister\\' . $class) === true) {
				continue;
			}

			$namespace = 'OCA\\OpenRegister\\' . substr($class, 0, (int) strrpos($class, '\\'));
			$name      = substr($class, ((int) strrpos($class, '\\') + 1));
			$promoted  = preg_replace(pattern: '/(\$\w+)/', replacement: 'public $1', subject: $parameters);
			eval('namespace ' . $namespace . '; class ' . $name . ' { public function __construct(' . $promoted . ') {} }');
		}
	}//end declareOptionClasses()
}//end class
