/**
 * Theme-aware chart color palette, resolved from Nextcloud CSS variables at
 * runtime instead of hardcoded hex literals — ApexCharts' `colors` option
 * needs concrete color strings, so this reads `getComputedStyle(documentElement)`
 * once per call rather than baking in a fixed palette that ignores nldesign
 * theme overrides / dark mode (ADR-004 frontend, ADR-010 NL Design).
 *
 * @spec openspec/changes/nc-css-vars-color-cleanup/tasks.md#task-1
 */

/**
 * Read an NC CSS custom property's resolved value, with a fallback for the
 * (test/SSR) case where `document` isn't a real themed Nextcloud page.
 *
 * @param {string} name - The CSS custom property name, e.g. '--color-primary-element'.
 * @param {string} fallback - The value to use when the variable isn't set.
 * @return {string} The resolved color value.
 */
function readCssVar(name, fallback) {
	if (typeof document === 'undefined' || typeof getComputedStyle === 'undefined') {
		return fallback
	}
	const value = getComputedStyle(document.documentElement)
		.getPropertyValue(name)
		?.trim()
	return value || fallback
}

/**
 * The number of categorical chart colours. A chart with more categories folds
 * the rest into one "Other" slice in useOtherChartColor(), rather than invent
 * a colour that was never checked.
 */
export const CATEGORICAL_CHART_SLOTS = 5

/**
 * Resolve the ordered categorical palette for donut/bar-style charts: one
 * colour per category, assigned in this fixed order.
 *
 * Nextcloud has no categorical colours, and its semantic ones do not fit:
 * `--color-success`, `--color-warning`, `--color-error` and `--color-info` are
 * pale background tints (about 1.2:1 on the page, under WCAG 1.4.11's 3:1),
 * and their `--color-element-*` counterparts mean a status, which a category
 * must not borrow. So each slot reads `--color-chart-<n>`, which a theme
 * (nldesign) may set, and falls back to a palette checked with the dataviz
 * validator: every colour at least 3:1 on the light (#ffffff) and the dark
 * (#171717) page, adjacent slots apart for colour-blind readers (worst 7.8,
 * protan, so a chart adds a gap between marks and a legend), the last slot
 * apart from the first for a donut.
 *
 * @return {string[]} An ordered list of resolved color strings.
 * @spec openspec/specs/frontend-theming/spec.md#requirement-all-frontend-colors-come-from-nc-css-variables-thm-001
 * @spec openspec/changes/dashboard-chart-contrast/specs/dashboard/spec.md#requirement-dashboard-charts-and-icons-meet-wcag-contrast-dcc-001
 */
export function useCategoricalChartColors() {
	return [
		readCssVar('--color-chart-1', '#2a78d6'),
		readCssVar('--color-chart-2', '#c75a1c'),
		readCssVar('--color-chart-3', '#14855c'),
		readCssVar('--color-chart-4', '#6250d6'),
		readCssVar('--color-chart-5', '#c43d78'),
	]
}

/**
 * The colour of a chart's "Other" slice: the theme's muted text colour, neutral
 * next to the categorical slots and 3:1 or more on the page.
 *
 * @return {string} The resolved color.
 * @spec openspec/changes/dashboard-chart-contrast/specs/dashboard/spec.md#requirement-dashboard-charts-and-icons-meet-wcag-contrast-dcc-001
 */
export function useOtherChartColor() {
	return readCssVar('--color-text-maxcontrast', '#6b6b6b')
}

/**
 * The colours a chart's text and slice gaps take: the main text and the page background.
 *
 * @return {{text: string, surface: string}} The resolved colours.
 * @spec openspec/changes/dashboard-chart-contrast/specs/dashboard/spec.md#requirement-dashboard-charts-and-icons-meet-wcag-contrast-dcc-001
 */
export function useChartInk() {
	return {
		text: readCssVar('--color-main-text', '#222222'),
		surface: readCssVar('--color-main-background', '#ffffff'),
	}
}

/**
 * Resolve the single accent color used by the traffic (API read-requests) chart.
 *
 * @return {string[]} A single-entry color list, matching ApexCharts' `colors` shape.
 * @spec openspec/specs/frontend-theming/spec.md#requirement-all-frontend-colors-come-from-nc-css-variables-thm-001
 */
export function useAccentChartColor() {
	return [readCssVar('--color-primary-element', '#079cff')]
}
