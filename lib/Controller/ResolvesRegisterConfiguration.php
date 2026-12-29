<?php

/**
 * OpenCatalogi Register-configuration resolver trait.
 *
 * Shared helper that lets controllers resolve their `<context>_register` and
 * `<context>_schema` app-config keys through OpenRegister's
 * RegisterResolverService instead of reading them directly with
 * IAppConfig::getValueString(..., '') — the empty-string fallback that
 * silently hides a misconfigured register/schema (audit
 * .claude/audit-2026-05-03/04-hardcoded.md, Stream 4). The resolver throws
 * MissingConfigException when a context is unconfigured so the controller can
 * surface an operator-actionable 503 instead of returning an empty list that
 * looks like "no data".
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 */

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenRegister\Service\Resolver\Exception\MissingConfigException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Resolve `<context>_register` / `<context>_schema` config via OpenRegister.
 *
 * Consuming controllers MUST expose a `$registers` property that answers
 * registerConfiguration() (OpenRegisterLookupInterface or RegisterAccess).
 */
trait ResolvesRegisterConfiguration {
	/**
	 * Resolve the register + schema identifiers for a configuration context.
	 *
	 * There is NO empty-string fallback: an unconfigured context raises
	 * MissingConfigException, which the caller surfaces as a 503.
	 *
	 * @param string $registerKey The `<context>_register` config key.
	 * @param string $schemaKey The `<context>_schema` config key.
	 *
	 * @return array<string, string> Map with 'register' and 'schema' identifiers (slug or UUID).
	 *
	 * @throws \RuntimeException When OpenRegister's resolver and the app config are unavailable.
	 * @throws \OCA\OpenRegister\Service\Resolver\Exception\MissingConfigException When a context key is unconfigured.
	 *
	 * @spec openspec/specs/opencatalogi-adopt-or-abstractions/spec.md (Requirement: Adopt RegisterResolverService)
	 */
	private function resolveRegisterConfiguration(string $registerKey, string $schemaKey): array {
		return $this->registers->registerConfiguration(registerKey: $registerKey, schemaKey: $schemaKey);
	}//end resolveRegisterConfiguration()

	/**
	 * Build the operator-actionable 503 response for an unresolved register context.
	 *
	 * Returned by every controller list/detail handler that catches the
	 * MissingConfigException (or the OpenRegister-unavailable RuntimeException)
	 * raised by resolveRegisterConfiguration(). The detail names the missing
	 * config key so an admin can fix it in OpenCatalogi settings — replacing the
	 * previous behaviour where a misconfigured register silently returned an
	 * empty result set.
	 *
	 * @param \Throwable $e The resolver failure.
	 *
	 * @return JSONResponse A 503 Service Unavailable with operator-actionable detail.
	 *
	 * @spec openspec/specs/opencatalogi-adopt-or-abstractions/spec.md (Requirement: Adopt RegisterResolverService)
	 */
	private function registerConfigErrorResponse(\Throwable $e): JSONResponse {
		$detail = $e->getMessage();
		if (($e instanceof MissingConfigException) === false) {
			$this->logRegisterConfigFailure(e: $e);
			$detail = $this->genericRegisterConfigDetail();
		}

		return new JSONResponse(
			[
				'error' => 'register_not_configured',
				'detail' => $detail,
			],
			Http::STATUS_SERVICE_UNAVAILABLE
		);

	}//end registerConfigErrorResponse()

	/**
	 * The fixed answer for a failure that may carry an internal text or a server path.
	 *
	 * @return string The translated message when the controller has a translator.
	 *
	 * @psalm-suppress UndefinedThisPropertyFetch The property is read only after property_exists() says the controller has it.
	 */
	private function genericRegisterConfigDetail(): string {
		$l10n = (get_object_vars($this)['l10n'] ?? null);
		if ($l10n instanceof IL10N) {
			return $l10n->t('The register for this page could not be loaded. Ask an administrator to check the OpenCatalogi settings.');
		}

		return 'The register for this page could not be loaded. Ask an administrator to check the OpenCatalogi settings.';

	}//end genericRegisterConfigDetail()

	/**
	 * Log the original failure when the controller has a logger.
	 *
	 * @param \Throwable $e The resolver failure.
	 *
	 * @return void
	 *
	 * @psalm-suppress UndefinedThisPropertyFetch The property is read only after property_exists() says the controller has it.
	 */
	private function logRegisterConfigFailure(\Throwable $e): void {
		// The using controller may not declare a logger, so read it by name.
		$logger = (get_object_vars($this)['logger'] ?? null);
		if ($logger instanceof LoggerInterface) {
			$logger->error('Register configuration lookup failed: '.$e->getMessage(), ['exception' => $e]);
		}

	}//end logRegisterConfigFailure()
}//end trait
