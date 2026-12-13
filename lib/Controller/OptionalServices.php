<?php

/**
 * OpenCatalogi optional services.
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
 * @spec openspec/changes/search-cors-on-every-public-endpoint/specs/cross-origin-api-access/spec.md#requirement-the-search-and-federation-endpoints-answer-cross-origin-calls-req-sco-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * Resolves a collaborator an endpoint can do without, from the container.
 *
 * @spec openspec/changes/search-cors-on-every-public-endpoint/specs/cross-origin-api-access/spec.md#requirement-the-search-and-federation-endpoints-answer-cross-origin-calls-req-sco-001
 */
final class OptionalServices {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface|null $container The DI container; null leaves every collaborator out.
	 */
	public function __construct(
		private readonly ?ContainerInterface $container = null,
	) {
	}//end __construct()

	/**
	 * One optional collaborator, or null when the container has none or it is not of the class.
	 *
	 * @param class-string<T> $class The service to resolve.
	 *
	 * @return T|null The service, or null.
	 *
	 * @template T of object
	 *
	 * @spec openspec/changes/search-cors-on-every-public-endpoint/specs/cross-origin-api-access/spec.md#requirement-the-search-and-federation-endpoints-answer-cross-origin-calls-req-sco-001
	 */
	public function get(string $class): ?object {
		if ($this->container === null) {
			return null;
		}

		try {
			$service = $this->container->get($class);
		} catch (ContainerExceptionInterface $e) {
			// NotFoundExceptionInterface extends ContainerExceptionInterface: a missing service is caught here too.
			return null;
		}

		if ($service instanceof $class) {
			return $service;
		}

		return null;
	}//end get()
}//end class
