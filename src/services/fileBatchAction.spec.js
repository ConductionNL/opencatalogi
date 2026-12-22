/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

import { runSingleFileAction } from './fileBatchAction.js'

jest.mock('@nextcloud/router', () => ({
	generateUrl: (path, params) =>
		path.replace(/{(\w+)}/g, (match, key) => params[key]),
}))

const TARGET = { registerId: 24, schemaId: 86, objectId: 'abc', fileId: '664' }

/**
 * A fetch that answers with the given status and body.
 *
 * @param {number} status The HTTP status.
 * @param {object} body The JSON body.
 * @return {jest.Mock} The mocked fetch.
 */
function answer(status, body) {
	global.fetch = jest.fn().mockResolvedValue({
		ok: status >= 200 && status < 300,
		status,
		statusText: '',
		json: () => Promise.resolve(body),
	})
	return global.fetch
}

describe('runSingleFileAction', () => {
	it("sends the one file to the object's file batch endpoint", async () => {
		const fetch = answer(200, { results: [{ fileId: 664, success: true }] })

		await runSingleFileAction(TARGET, 'depublish')

		expect(fetch).toHaveBeenCalledTimes(1)
		const [url, init] = fetch.mock.calls[0]
		expect(url).toBe('/apps/openregister/api/objects/24/86/abc/files/batch')
		expect(init.method).toBe('POST')
		expect(JSON.parse(init.body)).toEqual({
			action: 'depublish',
			fileIds: [664],
		})
	})

	it('fails when the file failed, although the batch answered 207', async () => {
		answer(207, {
			results: [{ fileId: 664, success: false, error: 'File is locked' }],
		})

		await expect(runSingleFileAction(TARGET, 'publish')).rejects.toThrow(
			'File is locked',
		)
	})

	it('fails when the request fails', async () => {
		answer(403, { error: 'Forbidden' })

		await expect(runSingleFileAction(TARGET, 'publish')).rejects.toThrow('403')
	})
})
