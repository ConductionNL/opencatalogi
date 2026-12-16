/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The page half of the speed budget (hydra ADR-124): every main page listed in tests/performance/budget.json is
 * usable within its budget, measured against the bare Nextcloud Dashboard in the same run.
 */

import { test } from '@playwright/test'
// The library's `@conduction/nextcloud-vue/testing/performance`, which 2.129.0 does not ship yet: a local copy, see
// its header.
import { definePerformanceSpec } from './support/nextcloud-vue/testing/performance.js'

definePerformanceSpec(test)
