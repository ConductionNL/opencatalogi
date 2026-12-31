/**
 * SPDX-FileCopyrightText: 2026 Conduction / OpenCatalogi Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The setup step `connect-federation` offers a decline button, and the action
 * it names is one the backend step runner answers (a declined step counts as done).
 */

import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import bundledManifest from '../../src/manifest.json'

const step = bundledManifest.setup.steps.find((candidate) => candidate.id === 'connect-federation')

describe('connect-federation setup step', () => {
	it('names the action that records the decline', () => {
		expect(step.type).toBe('run-action')
		expect(step.action).toBe('connect-federation')
		expect(step.declineAction).toBe('skip-federation')
	})

	it('labels the decline button', () => {
		expect(step.declineLabel).toBe('Do not connect')
	})

	it('has a backend runner entry for the decline action', () => {
		const runner = readFileSync(new URL('../../lib/Controller/Setup/SetupStepRunner.php', import.meta.url), 'utf8')
		expect(runner).toContain(`'${step.declineAction}' =>`)
	})
})
