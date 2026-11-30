/**
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
import enUS from '@kangc/v-md-editor/lib/lang/en-US.js'
import { translatePlural as n, translate as t } from '@nextcloud/l10n'
/**
 * Admin settings bundle entry-point — mounts AdminRoot.vue (which renders
 * Settings.vue) on #opencatalogi-settings. The markdown editor loads on demand
 * (components/markdownEditorSetup.js).
 *
 * @spec openspec/specs/admin-settings/spec.md
 * @spec openspec/changes/archive/2026-11-30-admin-settings/tasks.md#task-11
 */
import { createApp } from 'vue'
import AdminRoot from './views/settings/AdminRoot.vue'

const app = createApp(AdminRoot)

// Vue 3 has no `Vue.prototype`; per-app globals live on
// `app.config.globalProperties`. The old `beforeCreate` mixin existed only to
// re-seed the prototype if a component was created before the assignment ran —
// impossible now that both are set on the app handle before `mount()`.
app.config.globalProperties.$vMdEditorLang = 'en-US'
app.config.globalProperties.$vMdEditorLangConfig = { 'en-US': enUS }

app.mixin({ methods: { t, n } })

// ⚠️ Mount host renamed from `#settings` to `#opencatalogi-settings` (see
// `templates/settings/admin.php`). Vue 2's `$mount()` REPLACED the matched
// element; Vue 3's `mount()` renders INSIDE it, so a generic id shared with any
// other settings section on the page would nest this app in the wrong place. A
// uniquely named host removes the question entirely.
app.mount('#opencatalogi-settings')
