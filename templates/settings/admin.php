<?php

/**
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

use OCP\Util;

$appId = OCA\OpenCatalogi\AppInfo\Application::APP_ID;
Util::addScript($appId, $appId . '-shared-vendor');
Util::addScript($appId, $appId . '-shared-nc-vue');
// nextcloud-vue's stylesheet, copied to css/ by the build (webpack.config.js).
Util::addStyle($appId, 'nextcloud-vue');
// The bundles' own component styles, extracted to css/ by the build.
Util::addStyle($appId, $appId . '-shared-nc-vue');
Util::addStyle($appId, $appId . '-adminSettings');
Util::addScript($appId, $appId . '-settings');
Util::addStyle($appId, 'main');

?>

<div id="opencatalogi-settings"></div>
