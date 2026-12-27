<?php

/**
 * OpenCatalogi OpenRegister timer calls
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use DateTimeImmutable;
use DateTimeInterface;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Calls OpenRegister's flow timers, SLA calculator and flow-run listing in
 * the shape the installed OpenRegister takes.
 *
 * OpenRegister 2.1 takes separate arguments. From 2.2 the same methods take
 * value objects (`TimerExtensionRequest`, `TimerSuspension`, `TimerDecision`
 * with a `FlowTimerAct`, `TimerSubject`, `SlaAddition`, `RollRule`,
 * `FlowRunListing` with a `FlowRunViewer`). Each call here builds those when
 * the called method's signature asks for them (read by reflection on the
 * object OpenRegister handed out) and passes the 2.1 arguments through
 * otherwise, so the 2.1 line of this app runs against both.
 *
 * The class names are strings: this line must load without OpenRegister 2.2.
 *
 * @spec exclude Compatibility layer for OpenRegister 2.1 and 2.2 signatures; the behaviour is the caller's spec.
 */
final class OpenRegisterTimerCalls {
	/**
	 * The namespaces of OpenRegister 2.2's value objects.
	 */
	private const TIMER = 'OCA\\OpenRegister\\Service\\Flow\\Timer\\';

	private const DB = 'OCA\\OpenRegister\\Db\\';

	/**
	 * Whether this OpenRegister method takes a value object: its first
	 * parameter is typed with a class, where 2.1 typed a scalar or nothing.
	 *
	 * @param object $target The OpenRegister service or mapper.
	 * @param string $method The method called.
	 *
	 * @return bool
	 *
	 * @spec exclude Compatibility layer for OpenRegister 2.1 and 2.2 signatures; the behaviour is the caller's spec.
	 */
	public static function takesValueObject(object $target, string $method): bool {
		if (method_exists($target, $method) === false) {
			return false;
		}

		$parameters = (new ReflectionMethod($target, $method))->getParameters();
		if ($parameters === []) {
			return false;
		}

		$type = $parameters[0]->getType();
		if ($type instanceof ReflectionNamedType) {
			return $type->isBuiltin() === false && is_a($type->getName(), DateTimeInterface::class, true) === false;
		}

		return false;
	}//end takesValueObject()

	/**
	 * Whether the second parameter of this OpenRegister method is typed with
	 * a class: `roll()` kept its instant first and folded the rest into one.
	 *
	 * @param object $target The OpenRegister service.
	 * @param string $method The method called.
	 *
	 * @return bool
	 *
	 * @spec exclude Compatibility layer for OpenRegister 2.1 and 2.2 signatures; the behaviour is the caller's spec.
	 */
	public static function secondTakesValueObject(object $target, string $method): bool {
		if (method_exists($target, $method) === false) {
			return false;
		}

		$parameters = (new ReflectionMethod($target, $method))->getParameters();
		$type       = ($parameters[1] ?? null)?->getType();

		return $type instanceof ReflectionNamedType && $type->isBuiltin() === false && count($parameters) === 2;
	}//end secondTakesValueObject()

	/**
	 * Extend a running timer.
	 *
	 * @param object      $engine    OpenRegister's FlowTimerService.
	 * @param string      $uuid      The timer.
	 * @param int         $amount    How much longer.
	 * @param string      $unit      The unit of $amount.
	 * @param string      $rationale Why.
	 * @param string|null $actor     Who.
	 *
	 * @return mixed The timer.
	 *
	 * @spec exclude Compatibility layer for OpenRegister 2.1 and 2.2 signatures; the behaviour is the caller's spec.
	 */
	public static function extend(object $engine, string $uuid, int $amount, string $unit, string $rationale, ?string $actor): mixed {
		$request = self::TIMER . 'TimerExtensionRequest';
		if (self::takesValueObject(target: $engine, method: 'extend') === false) {
			return $engine->extend($uuid, $amount, $unit, $rationale, $actor);
		}

		return $engine->extend(
			new $request(uuid: $uuid, amount: $amount, unit: $unit, rationale: $rationale),
			self::act(actor: $actor)
		);
	}//end extend()

	/**
	 * Suspend a running timer.
	 *
	 * @param object                 $engine OpenRegister's FlowTimerService.
	 * @param string                 $uuid   The timer.
	 * @param string                 $reason Why.
	 * @param DateTimeInterface|null $until  Until when, or open-ended.
	 * @param string|null            $actor  Who.
	 * @param string|null            $basis  The legal basis of the suspension.
	 *
	 * @return mixed The timer.
	 *
	 * @spec exclude Compatibility layer for OpenRegister 2.1 and 2.2 signatures; the behaviour is the caller's spec.
	 */
	public static function suspend(
		object $engine,
		string $uuid,
		string $reason,
		?DateTimeInterface $until,
		?string $actor,
		?string $basis,
	): mixed {
		$suspension = self::TIMER . 'TimerSuspension';
		if (self::takesValueObject(target: $engine, method: 'suspend') === false) {
			return $engine->suspend($uuid, $reason, $until, $actor, $basis);
		}

		return $engine->suspend(new $suspension(uuid: $uuid, reason: $reason, until: $until, basis: $basis), self::act(actor: $actor));
	}//end suspend()

	/**
	 * Resume a suspended timer.
	 *
	 * @param object      $engine OpenRegister's FlowTimerService.
	 * @param string      $uuid   The timer.
	 * @param string      $reason Why.
	 * @param string|null $actor  Who.
	 *
	 * @return mixed The timer.
	 *
	 * @spec exclude Compatibility layer for OpenRegister 2.1 and 2.2 signatures; the behaviour is the caller's spec.
	 */
	public static function resume(object $engine, string $uuid, string $reason, ?string $actor): mixed {
		$decision = self::TIMER . 'TimerDecision';
		if (self::takesValueObject(target: $engine, method: 'resume') === false) {
			return $engine->resume($uuid, $reason, $actor);
		}

		return $engine->resume(new $decision(uuid: $uuid, reason: $reason), self::act(actor: $actor));
	}//end resume()

	/**
	 * The timers of one subject.
	 *
	 * @param object             $mapper OpenRegister's FlowTimerMapper.
	 * @param string             $type   The subject type.
	 * @param string             $uuid   The subject.
	 * @param array<int, string> $states Only timers in these states; empty for all.
	 *
	 * @return mixed The timers.
	 *
	 * @spec exclude Compatibility layer for OpenRegister 2.1 and 2.2 signatures; the behaviour is the caller's spec.
	 */
	public static function timersOf(object $mapper, string $type, string $uuid, array $states=[]): mixed {
		$subject = self::DB . 'FlowTimer\\TimerSubject';
		if (self::takesValueObject(target: $mapper, method: 'findBySubject') === false) {
			return $mapper->findBySubject($type, $uuid, $states);
		}

		return $mapper->findBySubject(new $subject(type: $type, uuid: $uuid), $states);
	}//end timersOf()

	/**
	 * An instant plus an amount of (business) time.
	 *
	 * @param object            $calculator OpenRegister's SlaCalculator.
	 * @param DateTimeInterface $start      From when.
	 * @param float             $value      How much.
	 * @param string            $unit       The unit of $value.
	 * @param mixed             $calendar   The working calendar.
	 *
	 * @return mixed The instant.
	 *
	 * @spec exclude Compatibility layer for OpenRegister 2.1 and 2.2 signatures; the behaviour is the caller's spec.
	 */
	public static function add(object $calculator, DateTimeInterface $start, float $value, string $unit, mixed $calendar): mixed {
		$addition = self::TIMER . 'SlaAddition';
		if (self::takesValueObject(target: $calculator, method: 'add') === false) {
			return $calculator->add($start, $value, $unit, $calendar);
		}

		return $calculator->add(new $addition(start: DateTimeImmutable::createFromInterface($start), value: $value, unit: $unit, calendar: $calendar));
	}//end add()

	/**
	 * Move an instant off a day the calendar does not work.
	 *
	 * @param object            $calculator OpenRegister's SlaCalculator.
	 * @param DateTimeInterface $moment     The instant.
	 * @param string            $roll       `next` or `previous`.
	 * @param mixed             $calendar   The working calendar.
	 *
	 * @return mixed The roll's answer: `at` and `rolledBy`.
	 *
	 * @spec exclude Compatibility layer for OpenRegister 2.1 and 2.2 signatures; the behaviour is the caller's spec.
	 */
	public static function roll(object $calculator, DateTimeInterface $moment, string $roll, mixed $calendar): mixed {
		$rule = self::TIMER . 'RollRule';
		if (self::secondTakesValueObject(target: $calculator, method: 'roll') === false) {
			return $calculator->roll($moment, $roll, $calendar);
		}

		return $calculator->roll($moment, new $rule(roll: $roll, calendar: $calendar));
	}//end roll()

	/**
	 * The latest runs of one flow, newest first, read as the system.
	 *
	 * @param object $mapper OpenRegister's FlowRunMapper.
	 * @param string $flowId The flow.
	 * @param int    $limit  How many.
	 *
	 * @return mixed The runs.
	 *
	 * @spec exclude Compatibility layer for OpenRegister 2.1 and 2.2 signatures; the behaviour is the caller's spec.
	 */
	public static function latestRuns(object $mapper, string $flowId, int $limit): mixed {
		$listing = self::DB . 'FlowRunListing';
		if (self::takesValueObject(target: $mapper, method: 'findAllRuns') === false) {
			return $mapper->findAllRuns(flowId: $flowId, limit: $limit);
		}

		$filter = self::DB . 'FlowRunFilter';
		$viewer = self::DB . 'FlowRunViewer';

		// A null requester reads every run of the flow, as the 2.1 call did.
		return $mapper->findAllRuns(
			new $listing(filter: new $filter(flowId: $flowId), limit: $limit),
			new $viewer(requesterUid: null, ownedFlowIds: [])
		);
	}//end latestRuns()

	/**
	 * The arming identity and the clock of a timer change, now.
	 *
	 * @param string|null $actor Who.
	 *
	 * @return object The FlowTimerAct.
	 */
	private static function act(?string $actor): object {
		$act = self::TIMER . 'FlowTimerAct';

		return new $act(actor: $actor, now: new DateTimeImmutable());
	}//end act()
}//end class
