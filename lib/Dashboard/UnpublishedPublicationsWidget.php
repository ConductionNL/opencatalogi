<?php

/**
 * Dashboard widget for unpublished publications.
 *
 * @category Dashboard
 * @package  OCA\OpenCatalogi\Dashboard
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
 * @spec openspec/specs/dashboard/spec.md
 */

namespace OCA\OpenCatalogi\Dashboard;

use OCA\OpenCatalogi\Contract\AppIdentity;
use OCP\Dashboard\IWidget;
use OCP\IL10N;
use OCP\Util;

/**
 * Widget showing unpublished publications on the dashboard.
 */
class UnpublishedPublicationsWidget implements IWidget {
	/**
	 * Constructor.
	 *
	 * @param IL10N $l10n Localization service.
	 */
	public function __construct(
		private IL10N $l10n,
	) {

	}//end __construct()

	/**
	 * Get the widget identifier.
	 *
	 * @return string
	 */
	public function getId(): string {
		return 'opencatalogi_unpublished_publications_widget';
	}//end getId()

	/**
	 * Get the widget title.
	 *
	 * @return string
	 */
	public function getTitle(): string {
		return $this->l10n->t('Draft publications');
	}//end getTitle()

	/**
	 * Get the widget display order.
	 *
	 * @return int
	 */
	public function getOrder(): int {
		return 10;
	}//end getOrder()

	/**
	 * Get the widget icon CSS class.
	 *
	 * @return string
	 */
	public function getIconClass(): string {
		return 'icon-catalogi-widget';
	}//end getIconClass()

	/**
	 * Get the widget URL.
	 *
	 * @return string|null
	 */
	public function getUrl(): ?string {
		return null;
	}//end getUrl()

	/**
	 * Load the widget scripts and styles.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) — Nextcloud Util API is static by design
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 * @spec openspec/changes/dashboard-widgets-on-demand/specs/dashboard-widgets-on-demand/spec.md
	 */
	public function load(): void {
		// Only the registrar: Nextcloud runs load() for every enabled widget on every
		// Dashboard, shown or not. The widget components, Vue, the nextcloud-vue code
		// and its stylesheet load on the first OpenCatalogi widget the Dashboard draws
		// (src/dashboardWidgets.js). All five widgets add the same script; Nextcloud
		// queues it once.
		Util::addScript(application: AppIdentity::APP_ID, file: AppIdentity::APP_ID . '-dashboardWidgets');
		Util::addStyle(application: AppIdentity::APP_ID, file: 'dashboardWidgets');

	}//end load()
}//end class
