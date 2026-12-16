/**
 * Catalogi entity class
 *
 * @module Entities
 * @package
 * @author Ruben Linde
 * @copyright 2024
 * @license EUPL-1.2
 * @version 1.0.0
 * @see {@link https://github.com/opencatalogi/opencatalogi}
 */

import type { ZodSafeParseResult } from 'zod'
import type {
	CatalogStatus,
	CatalogTableLayout,
	TCatalogi,
	TCatalogStaffAccess,
} from './catalogi.types'

import { z } from 'zod'

/**
 * @spec openspec/specs/entity-typescript-models/spec.md
 * @spec openspec/specs/entity-typescript-models/spec.md
 * @spec openspec/specs/entity-typescript-models/spec.md
 */
export class Catalogi implements TCatalogi {
	public id!: string
	public title!: string
	public summary!: string
	public description!: string
	public image!: string
	public listed!: boolean
	public status!: CatalogStatus
	public organization!: string
	public registers!: string[]
	public schemas!: string[]
	public filters!: Record<string, unknown>
	public slug!: string
	public hasWooSitemap!: boolean
	public hasOoapi!: boolean
	public showWithheld!: boolean
	public staffAccess?: TCatalogStaffAccess
	public tableLayout?: CatalogTableLayout
	public published?: string
	public plooiDelivery?: boolean
	public view?: number

	/**
	 * @param data
	 * @spec openspec/specs/entity-typescript-models/spec.md
	 */
	constructor(data: TCatalogi) {
		this.hydrate(data)
	}

	/* istanbul ignore next */ // Jest does not recognize the code coverage of these 2 methods
	private hydrate(data: TCatalogi): void {
		this.id = data?.id?.toString() || ''
		this.title = data?.title || ''
		this.summary = data?.summary || ''
		this.description = data?.description || ''
		this.image = data?.image || ''
		this.listed = data?.listed || false
		this.status = (data?.status as CatalogStatus) || 'development'
		this.organization = data.organization || ''
		this.registers = (Array.isArray(data.registers) && data.registers) || []
		this.schemas = (Array.isArray(data.schemas) && data.schemas) || []
		this.filters = data.filters || {}
		this.slug = data?.slug || ''
		this.hasWooSitemap = data?.hasWooSitemap || false
		this.hasOoapi = data?.hasOoapi || false
		this.showWithheld = data?.showWithheld === true
		if (data?.staffAccess) {
			this.staffAccess = {
				restricted: data.staffAccess.restricted === true,
				readGroups: [...(data.staffAccess.readGroups || [])],
				editGroups: [...(data.staffAccess.editGroups || [])],
			}
		}
		// Unset, the table layout follows the catalogue's schemas.
		if (data?.tableLayout === 'publications' || data?.tableLayout === 'simple') {
			this.tableLayout = data.tableLayout
		}
		// The date from which the public can read the catalogue; left out, a save clears it.
		if (typeof data?.published === 'string' && data.published !== '') {
			this.published = data.published
		}
		// Properties the dialog does not edit but the catalog schema stores; a save that left them out would clear them,
		// switching off the catalogue's PLOOI delivery and dropping its view.
		if (typeof data?.plooiDelivery === 'boolean') {
			this.plooiDelivery = data.plooiDelivery
		}
		if (Number.isInteger(data?.view)) {
			this.view = data.view as number
		}
	}

	/* istanbul ignore next */
	public validate(): ZodSafeParseResult<unknown> {
		// https://conduction.stoplight.io/docs/open-catalogi/l89lv7ocvq848-create-catalog
		const schema = z.object({
			title: z
				.string()
				.min(1, 'is verplicht') // .min(1) on a string functionally works the same as a nonEmpty check (SHOULD NOT BE COMBINED WITH .OPTIONAL())
				.max(255, 'kan niet langer dan 255 zijn'),
			summary: z.string().max(255, 'kan niet langer dan 255 zijn'),
			description: z.string().max(2555, 'kan niet langer dan 2555 zijn'),
			image: z.string().max(255, 'kan niet langer dan 255 zijn'),
			listed: z.boolean(),
			status: z.enum(['development', 'beta', 'stable', 'obsolete']),
			organization: z.number().or(z.string()).or(z.null()),
			registers: z.array(z.number().or(z.string())).min(1, 'is verplicht'),
			schemas: z.array(z.number().or(z.string())).min(1, 'is verplicht'),
			filters: z.record(z.string(), z.unknown()),
			slug: z
				.string()
				.min(1, 'is verplicht')
				.max(255, 'kan niet langer dan 255 zijn')
				.regex(
					/^[a-z0-9-]+$/,
					'moet alleen kleine letters, cijfers en koppeltekens bevatten',
				),
			hasWooSitemap: z.boolean(),
			hasOoapi: z.boolean(),
			showWithheld: z.boolean(),
			staffAccess: z
				.object({
					restricted: z.boolean(),
					readGroups: z.array(z.string()),
					editGroups: z.array(z.string()),
				})
				.optional(),
			tableLayout: z.enum(['publications', 'simple']).optional(),
			published: z.string().optional(),
			plooiDelivery: z.boolean().optional(),
			view: z.number().int().optional(),
		})

		const result = schema.safeParse({
			...this,
		})

		return result
	}
}
