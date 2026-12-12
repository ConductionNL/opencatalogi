<?php

/**
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

use OCP\Util;

$appId = OCA\OpenCatalogi\AppInfo\Application::APP_ID;
// The webpack build (see webpack.config.js → optimization.splitChunks) emits
// the entry point as three files: the shared vendor chunk, the shared
// @conduction/nextcloud-vue chunk, and the entry chunk itself. All three must
// be loaded, in dependency order, for the bundle to bootstrap — the entry
// chunk references modules that live in the shared chunks.
Util::addScript($appId, $appId . '-shared-vendor');
Util::addScript($appId, $appId . '-shared-nc-vue');
// nextcloud-vue's stylesheet, copied to css/ by the build (webpack.config.js).
Util::addStyle($appId, 'nextcloud-vue');
// The bundles' own component styles, extracted to css/ by the build.
Util::addStyle($appId, $appId . '-shared-nc-vue');
Util::addStyle($appId, $appId . '-main');
Util::addScript($appId, $appId . '-main');
Util::addStyle($appId, 'main');
?>

<div id="opencatalogi"></div>


