/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The local objectLock patch, run against the library's own module: a lock as
 * OpenRegister stores it reads as expired once its `expiration` has passed.
 */

import * as library from '@conduction/nextcloud-vue/dist/esm/utils/objectLock.js'
import {
	isLockedByCurrentUser,
	isObjectLocked,
	lockHolder,
	readLockPayload,
	resolveObjectLock,
	withLockExpiry,
} from './objectLock.js'

jest.mock('@nextcloud/auth', () => ({
	getCurrentUser: () => ({ uid: 'admin' }),
}))

/**
 * A record with a lock in OpenRegister's shape.
 *
 * @param {string} expiration When the lock ends.
 * @return {object} The record.
 */
function lockedRecord(expiration) {
	return {
		id: 'pub-1',
		'@self': {
			id: 'pub-1',
			locked: {
				kind: 'user',
				user: 'admin',
				created: '2026-12-08T15:58:17+00:00',
				process: 'MagicMapper lock',
				duration: 1800,
				expiration,
			},
		},
	}
}

const expired = lockedRecord('2026-12-08T16:38:23+00:00')
const running = lockedRecord('2999-01-01T00:00:00+00:00')

describe('the objectLock patch', () => {
	it('fixes what the library gets wrong: an expired OpenRegister lock still read as locked', () => {
		expect(library.isObjectLocked(expired)).toBe(true)
		expect(isObjectLocked(expired)).toBe(false)
	})

	it('reads an expired lock as no lock in every helper', () => {
		expect(resolveObjectLock(expired)).toEqual({
			locked: false,
			byMe: false,
			holder: null,
			expiresAt: null,
		})
		expect(isLockedByCurrentUser(expired)).toBe(false)
	})

	it('keeps a lock that has not expired', () => {
		expect(isObjectLocked(running)).toBe(true)
		expect(isLockedByCurrentUser(running)).toBe(true)
		expect(resolveObjectLock(running)).toMatchObject({
			locked: true,
			byMe: true,
			holder: 'admin',
		})
		expect(lockHolder(running)).toBe('admin')
		expect(readLockPayload(running).expiresAt).toBe('2999-01-01T00:00:00+00:00')
	})

	it('reads the lock of a flat record too', () => {
		const flat = { id: 'pub-1', ...expired['@self'] }

		expect(isObjectLocked(flat)).toBe(false)
	})

	it('leaves a record without a lock, or with an expiresAt, as it is', () => {
		const unlocked = { id: 'pub-2', '@self': { id: 'pub-2', locked: null } }
		const ownExpiry = {
			'@self': {
				locked: { user: 'admin', expiresAt: '2999-01-01T00:00:00Z' },
			},
		}

		expect(withLockExpiry(unlocked)).toBe(unlocked)
		expect(withLockExpiry(ownExpiry)).toBe(ownExpiry)
		expect(isObjectLocked(unlocked)).toBe(false)
	})
})
