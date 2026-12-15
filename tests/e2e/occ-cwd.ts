/*
 * SPDX-FileCopyrightText: 2026 Opencatalogi Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The directory `php occ` has to run from. Playwright starts in the app
 * checkout (server/apps/opencatalogi), where there is no `occ`; the server
 * root, with it, sits two directories up.
 */
import { existsSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

/**
 * The server root holding `occ`, or undefined when this checkout is not inside one.
 *
 * @return The absolute path of the server root, if there is one.
 */
export function occCwd(): string | undefined {
	const root = resolve(dirname(fileURLToPath(import.meta.url)), '../../../..')
	return existsSync(resolve(root, 'occ')) ? root : undefined
}
