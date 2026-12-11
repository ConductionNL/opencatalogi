/**
 * Type definitions for Catalogi entity
 *
 * @module Entities
 * @package
 * @author Ruben Linde
 * @copyright 2024
 * @license EUPL-1.2
 * @version 1.0.0
 * @see {@link https://github.com/opencatalogi/opencatalogi}
 */
export type CatalogStatus = 'development' | 'beta' | 'stable' | 'obsolete'

/** The columns of a catalogue's publications table; unset, they follow its schemas. */
export type CatalogTableLayout = 'publications' | 'simple'

export type TCatalogi = {
	id: string
	title: string
	summary: string
	description: string
	image: string
	listed: boolean
	organization: string // it is supposed to be TOrganization according to the stoplight, but reality is a bit different
	registers: string[]
	schemas: string[]
	filters: Record<string, unknown>
	status: CatalogStatus
	slug: string
	hasWooSitemap: boolean
	hasOoapi: boolean
	showWithheld?: boolean
	staffAccess?: TCatalogStaffAccess
	tableLayout?: CatalogTableLayout
	/** ISO date-time from which the public can read the catalogue; unset, it is not published. */
	published?: string | null
	/** Whether every publication of the catalogue is delivered to PLOOI when it becomes public. */
	plooiDelivery?: boolean
	/** The OpenRegister view that filters the catalogue further. */
	view?: number | null
}

/** Which staff see and edit a catalogue's publications (catalogue-staff-access). */
export type TCatalogStaffAccess = {
	restricted: boolean
	readGroups: string[]
	editGroups: string[]
}
