/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A Dashboard widget whose content scrolls inside its grid cell must be
 * reachable from the keyboard (axe scrollable-region-focusable, WCAG 2.1.1).
 * The Popular Search Terms list scrolls once enough searches are counted and
 * holds nothing focusable, so its container takes the focus itself: live e2e
 * officer-accessibility.spec.ts Dashboard went red on `.search-terms-content`
 * after repeated runs filled the list (8 Dec 2026).
 *
 * The test reads the compiled template, so it holds whatever the data is.
 *
 * @spec openspec/changes/officer-flow-accessibility/specs/officer-accessibility/spec.md#requirement-every-officer-page-passes-axe-at-wcag-22-aa-req-ofa-001
 */

const { parse } = require('@vue/compiler-sfc')
const fs = require('fs')
const path = require('path')

const source = fs.readFileSync(path.join(__dirname, 'Dashboard.vue'), 'utf8')
const template = parse(source).descriptor.template.ast

/**
 * Every element node of the template, depth first.
 *
 * @param {object} node A template AST node.
 * @return {Array<object>} The element nodes.
 */
function elements(node) {
	const children = (node.children || []).flatMap(elements)
	return node.type === 1 ? [node, ...children] : children
}

/**
 * The element whose static class list holds the given class.
 *
 * @param {string} className The class.
 * @return {object|undefined} The element.
 */
function byClass(className) {
	return elements(template).find((el) =>
		el.props.some(
			(p) =>
				p.type === 6
				&& p.name === 'class'
				&& p.value?.content.split(/\s+/).includes(className),
		),
	)
}

/**
 * A static attribute's value, or the expression of its bound form.
 *
 * @param {object} el The element.
 * @param {string} name The attribute.
 * @return {string|undefined} The value.
 */
function attr(el, name) {
	for (const p of el.props) {
		if (p.type === 6 && p.name === name) return p.value?.content
		if (p.type === 7 && p.name === 'bind' && p.arg?.content === name)
			return p.exp?.content
	}
	return undefined
}

describe('Dashboard scroll regions', () => {
	it('lets the keyboard reach the Popular Search Terms list', () => {
		const region = byClass('search-terms-content')

		expect(region).toBeDefined()
		expect(attr(region, 'tabindex')).toBe('0')
	})

	it('names the Popular Search Terms region for a screen reader', () => {
		const region = byClass('search-terms-content')

		expect(attr(region, 'role')).toBe('region')
		expect(attr(region, 'aria-label')).toContain('Popular Search Terms')
	})
})
