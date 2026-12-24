<?php

/**
 * OpenCatalogi Robots Controller.
 *
 * Controller for handling robots.txt generation in the OpenCatalogi app.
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
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\SettingsServiceInterface;
use OCA\OpenCatalogi\Http\TextResponse;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Controller for generating robots.txt content.
 *
 * @psalm-suppress                                 UnusedClass
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */
class RobotsController extends Controller {

	/**
	 * The officer paths robots.txt disallows: the app pages and its settings pages.
	 *
	 * @var list<string>
	 */
	public const OFFICER_PATHS = [
		'/apps/opencatalogi/',
		'/index.php/apps/opencatalogi/',
		'/settings/admin/opencatalogi',
		'/index.php/settings/admin/opencatalogi',
	];

	/**
	 * RobotsController constructor.
	 *
	 * @param string $appName The name of the app.
	 * @param IRequest $request The request object.
	 * @param SettingsServiceInterface $settingsService The settings service.
	 * @param IURLGenerator $urlGenerator The URL generator.
	 * @param IL10N $l10n The localization service.
	 * @param SitemapDirectives $directives The catalogues that publish a Woo sitemap and their sitemap lines.
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly SettingsServiceInterface $settingsService,
		private readonly IURLGenerator $urlGenerator,
		private readonly IL10N $l10n,
		private readonly SitemapDirectives $directives,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	// Generous: robots.txt is fetched by every crawler that visits, and a
	// ceiling that trips here blocks indexing rather than abuse.
	/**
	 * The robots.txt that lets a crawler read the API and the sitemaps of the catalogs.
	 *
	 * @param array<string, mixed> $configuration The app configuration.
	 *
	 * @return string The robots.txt text.
	 */
	private function crawlerRules(array $configuration): string {
		$catalogs = $this->directives->sitemapCatalogs(configuration: $configuration);
		$baseUrl = rtrim($this->urlGenerator->getBaseUrl(), '/');

		// A crawler that honours robots may fetch the sitemaps and the documents
		// they list; every line ends in a real line break (REQ-WIH-001).
		// The officer side and the settings pages stay out; the longer API allow wins (REQ-WAB-003).
		$text = "User-agent: *\nAllow: /apps/opencatalogi/api/\nAllow: /index.php/apps/opencatalogi/api/\n";
		$text .= implode('', array_map(static fn (string $path): string => 'Disallow: '.$path."\n", self::OFFICER_PATHS));
		foreach ($catalogs as $catalog) {
			$text .= $this->directives->sitemapLines(catalog: $catalog, baseUrl: $baseUrl);
		}

		return $text;
	}//end crawlerRules()

	/**
	 * Generate robots.txt with sitemap references.
	 *
	 * @return TextResponse The robots.txt response.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 * @spec openspec/changes/archive/2026-11-20-woo-compliance/tasks.md#task-2
	 */
	#[AnonRateLimit(limit: 240, period: 60)]
	public function index(): TextResponse {
		$settings = $this->settingsService->getSettings();

		// An acceptance or test install keeps every crawler out (REQ-WAB-003).
		if (($settings['configuration']['search_indexing'] ?? null) === 'blocked') {
			return new TextResponse(text: "User-agent: *\nDisallow: /\n");
		}

		if ($this->catalogConfigured(configuration: ($settings['configuration'] ?? null)) === false) {
			return new TextResponse(
				text: $this->l10n->t('Could not fetch settings'),
				status: 500
			);
		}

		$text = $this->crawlerRules(configuration: $settings['configuration']);

		return new TextResponse(text: $text);
	}//end index()

	/**
	 * Whether the catalog register and schema are both configured.
	 *
	 * @param mixed $configuration The app configuration, as stored (not always an array).
	 *
	 * @return bool True when both keys are set.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function catalogConfigured(mixed $configuration): bool {
		return isset($configuration['catalog_register']) === true && isset($configuration['catalog_schema']) === true;
	}//end catalogConfigured()

	/**
	 * Attempts to retrieve the OpenRegister service from the container.
	 *
	 * @return \OCA\OpenRegister\Service\ObjectService|null The OpenRegister service if available, null otherwise.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec exclude Lazy dependency-injection accessor — resolves the OpenRegister
	 *       ObjectService from the container; pure framework plumbing, no domain behavior.
	 */
	public function getObjectService(): ?\OCA\OpenRegister\Service\ObjectService {
		return $this->directives->getObjectService();
	}//end getObjectService()
}//end class
