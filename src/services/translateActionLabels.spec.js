/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Publications page "File list" row action (opencatalogi#1583) and the
 * label translation it depends on: CnRowActions renders a manifest action's
 * label as-is, so main.js translates it before the manifest reaches the
 * library.
 */

import enCatalogue from '../../l10n/en.json'
import nlCatalogue from '../../l10n/nl.json'
import manifest from '../manifest.json'
import { translateActionLabels } from './translateActionLabels.js'

const page = (id) => manifest.pages.find((p) => p.id === id)
/**
 * The Publications page's actions. File list opens the publication modal, so
 * they sit in the config that only reaches the publication pair.
 *
 * @param {Array<object>} pages The manifest pages.
 * @return {Array<string|object>} The actions.
 */
function publicationActions(pages) {
	return pages.find((p) => p.id === 'Publications').config.publicationPairConfig
		.actions
}

// What the action does when clicked is covered by
// tests/vitest/publicationFileListAction.spec.js, through the library's own
// dispatch.
describe('Publications "File list" row action', () => {
	it('declares exactly one file-list action, with the list icon', () => {
		const fileList = publicationActions(manifest.pages).filter(
			(a) => a.id === 'file-list',
		)

		expect(fileList).toHaveLength(1)
		expect(fileList[0].icon).toBe('FormatListBulleted')
	})

	it('places File list, Publish and Depublish between the built-in Edit and Copy', () => {
		expect(page('Publications').config.actions).toBeUndefined()
		expect(publicationActions(manifest.pages)).toEqual([
			'builtin:edit',
			expect.objectContaining({ id: 'file-list' }),
			expect.objectContaining({ id: 'publish' }),
			expect.objectContaining({ id: 'depublish' }),
			'builtin:copy',
			'builtin:delete',
		])
	})

	it('keeps the built-in edit, copy and delete actions enabled, and View off', () => {
		const toggles = page('Publications').config.actionToggles

		// View opened the same object dialog as Edit (PTD-001); it is on by default, so it is turned off.
		expect(toggles.showViewAction).toBe(false)
		expect(toggles.showEditAction).toBe(true)
		expect(toggles.showCopyAction).toBe(true)
		expect(toggles.showDeleteAction).toBe(true)
	})

	it('ships the label in the en and nl catalogues', () => {
		expect(enCatalogue.translations['File list']).toBe('File list')
		expect(nlCatalogue.translations['File list']).toBe('Bestandenlijst')
	})
})

describe('PublicationDetail Attachments widget', () => {
	// CnFilesCard requests `limit=maxDisplay` (default 5), so the widget shows
	// only as many files as this allows.
	it('lists up to 100 files, with the add button of the app widget', () => {
		const files = page('PublicationDetail').config.widgets.find(
			(w) => w.id === 'pub-files',
		)

		expect(files.type).toBe('publication-attachments')
		expect(files.content).toEqual({ maxDisplay: 100 })
	})
})

describe('translateActionLabels', () => {
	const input = {
		version: '1',
		pages: [
			{
				id: 'Index',
				config: {
					register: 'r',
					actions: [
						{ id: 'a', label: 'File list', route: 'Detail' },
						{ id: 'b' },
					],
				},
			},
			{ id: 'NoActions', config: { register: 'r' } },
			{ id: 'NoConfig' },
		],
	}

	it('translates every action label and leaves the rest of the manifest as it was', () => {
		const out = translateActionLabels(input, (key) => `nl:${key}`)

		expect(out.version).toBe('1')
		expect(out.pages[0].config.register).toBe('r')
		expect(out.pages[0].config.actions).toEqual([
			{ id: 'a', label: 'nl:File list', route: 'Detail' },
			{ id: 'b' },
		])
		expect(out.pages[1]).toBe(input.pages[1])
		expect(out.pages[2]).toBe(input.pages[2])
	})

	it('passes builtin placeholder strings through and still translates the objects beside them', () => {
		const out = translateActionLabels(
			{
				pages: [
					{
						id: 'Index',
						config: {
							actions: [
								'builtin:edit',
								{ id: 'a', label: 'File list' },
								'builtin:delete',
							],
						},
					},
				],
			},
			(key) => `nl:${key}`,
		)

		expect(out.pages[0].config.actions).toEqual([
			'builtin:edit',
			{ id: 'a', label: 'nl:File list' },
			'builtin:delete',
		])
	})

	it('translates the actions in publicationPairConfig too', () => {
		const out = translateActionLabels(
			{
				pages: [
					{
						id: 'Publications',
						config: {
							register: 'r',
							publicationPairConfig: {
								columns: ['title'],
								actions: [
									'builtin:view',
									{ id: 'a', label: 'File list' },
								],
							},
						},
					},
				],
			},
			(key) => `nl:${key}`,
		)

		expect(out.pages[0].config.register).toBe('r')
		expect(out.pages[0].config.publicationPairConfig).toEqual({
			columns: ['title'],
			actions: ['builtin:view', { id: 'a', label: 'nl:File list' }],
		})
	})

	it('translates the bulk action labels beside the row actions', () => {
		const out = translateActionLabels(
			{
				pages: [
					{
						id: 'Publications',
						config: {
							publicationPairConfig: {
								bulkActions: [
									{
										id: 'lock',
										label: 'Lock',
										handler: 'openSelectionDialog',
									},
								],
							},
						},
					},
				],
			},
			(key) => `nl:${key}`,
		)

		expect(out.pages[0].config.publicationPairConfig.bulkActions).toEqual([
			{ id: 'lock', label: 'nl:Lock', handler: 'openSelectionDialog' },
		])
	})

	it('does not mutate its input', () => {
		const snapshot = JSON.parse(JSON.stringify(input))

		translateActionLabels(input, (key) => `nl:${key}`)

		expect(input).toEqual(snapshot)
	})

	it('translates the real manifest with the nl catalogue', () => {
		const out = translateActionLabels(
			manifest,
			(key) => nlCatalogue.translations[key] ?? key,
		)
		const fileList = (pages) =>
			publicationActions(pages).find((a) => a.id === 'file-list')

		expect(fileList(out.pages).label).toBe('Bestandenlijst')
		expect(fileList(manifest.pages).label).toBe('File list')
	})

	it('ships every Publications bulk action label in the nl catalogue', () => {
		const bulk = page('Publications').config.publicationPairConfig.bulkActions

		expect(bulk.map((a) => a.id)).toEqual([
			'publish',
			'depublish',
			'lock',
			'unlock',
			'validate',
			'merge',
			'migrate',
		])
		for (const action of bulk) {
			expect(nlCatalogue.translations[action.label]).toEqual(
				expect.any(String),
			)
		}
		expect(enCatalogue.translations.Depublish).toBe('Depublish')
		expect(nlCatalogue.translations.Depublish).toBe('Publicatie intrekken')
	})
})
