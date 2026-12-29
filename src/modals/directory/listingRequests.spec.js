/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The requests the federation listing modals send to the listings API, and the
 * error a refused answer becomes.
 */

import { addDirectory, deleteListing, updateListingLevel } from './listingRequests.js'

jest.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))

function answer({ ok = true, status = 200, body = {}, jsonFails = false } = {}) {
	return {
		ok,
		status,
		json: jsonFails ? () => Promise.reject(new Error('not json')) : () => Promise.resolve(body),
	}
}

describe('listingRequests', () => {
	beforeEach(() => {
		global.fetch = jest.fn()
	})

	afterEach(() => {
		delete global.fetch
	})

	describe('updateListingLevel', () => {
		it('PUTs the integration level as JSON to the listing and answers the updated listing', async () => {
			global.fetch.mockResolvedValue(answer({ body: { id: 'l1', integrationLevel: 'search' } }))

			const result = await updateListingLevel('l1', 'search')

			expect(result).toEqual({ id: 'l1', integrationLevel: 'search' })
			const [url, init] = global.fetch.mock.calls[0]
			expect(url).toBe('/apps/opencatalogi/api/listings/l1')
			expect(init.method).toBe('PUT')
			expect(init.headers).toEqual({
				'OCS-APIRequest': 'true',
				'Content-Type': 'application/json',
				Accept: 'application/json',
			})
			expect(JSON.parse(init.body)).toEqual({ integrationLevel: 'search' })
		})

		it('throws the error from data.error before error and message', async () => {
			global.fetch.mockResolvedValue(answer({
				ok: false,
				status: 422,
				body: { data: { error: 'from data' }, error: 'from error', message: 'from message' },
			}))

			await expect(updateListingLevel('l1', 'x')).rejects.toThrow('from data')
		})

		it('throws the error, then the message, then the HTTP status', async () => {
			global.fetch.mockResolvedValueOnce(answer({ ok: false, status: 400, body: { error: 'from error', message: 'from message' } }))
			await expect(updateListingLevel('l1', 'x')).rejects.toThrow('from error')

			global.fetch.mockResolvedValueOnce(answer({ ok: false, status: 400, body: { message: 'from message' } }))
			await expect(updateListingLevel('l1', 'x')).rejects.toThrow('from message')

			global.fetch.mockResolvedValueOnce(answer({ ok: false, status: 503, body: {} }))
			await expect(updateListingLevel('l1', 'x')).rejects.toThrow('HTTP 503')
		})

		it('falls back to the HTTP status when a refused answer is not JSON', async () => {
			global.fetch.mockResolvedValue(answer({ ok: false, status: 500, jsonFails: true }))

			await expect(updateListingLevel('l1', 'x')).rejects.toThrow('HTTP 500')
		})
	})

	describe('deleteListing', () => {
		it('sends a DELETE without a body and resolves with nothing', async () => {
			global.fetch.mockResolvedValue(answer())

			const result = await deleteListing('l9')

			expect(result).toBeUndefined()
			const [url, init] = global.fetch.mock.calls[0]
			expect(url).toBe('/apps/opencatalogi/api/listings/l9')
			expect(init.method).toBe('DELETE')
			expect(init.headers).toEqual({ 'OCS-APIRequest': 'true', Accept: 'application/json' })
			expect(init.body).toBeUndefined()
		})

		it('throws the API error of a refused delete, else the HTTP status', async () => {
			global.fetch.mockResolvedValueOnce(answer({ ok: false, status: 403, body: { message: 'Not allowed' } }))
			await expect(deleteListing('l9')).rejects.toThrow('Not allowed')

			global.fetch.mockResolvedValueOnce(answer({ ok: false, status: 404, jsonFails: true }))
			await expect(deleteListing('l9')).rejects.toThrow('HTTP 404')
		})
	})

	describe('addDirectory', () => {
		it('POSTs the url to the add route and answers the body', async () => {
			global.fetch.mockResolvedValue(answer({ body: { added: true } }))

			const result = await addDirectory('https://example.org/directory')

			expect(result).toEqual({ added: true })
			const [url, init] = global.fetch.mock.calls[0]
			expect(url).toBe('/apps/opencatalogi/api/listings/add')
			expect(init.method).toBe('POST')
			expect(JSON.parse(init.body)).toEqual({ url: 'https://example.org/directory' })
		})

		it('throws the message of a refusal, else the HTTP status', async () => {
			global.fetch.mockResolvedValueOnce(answer({ ok: false, status: 400, body: { message: 'Already listed' } }))
			await expect(addDirectory('u')).rejects.toThrow('Already listed')

			global.fetch.mockResolvedValueOnce(answer({ ok: false, status: 502, body: {} }))
			await expect(addDirectory('u')).rejects.toThrow('HTTP 502')
		})

		it('reads only the message, not the error fields, of a refused add', async () => {
			global.fetch.mockResolvedValue(answer({ ok: false, status: 400, body: { error: 'ignored' } }))

			await expect(addDirectory('u')).rejects.toThrow('HTTP 400')
		})
	})
})
