/**
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
const { withLeanBundles } = require('@conduction/nextcloud-vue/webpack')
const path = require('path')
const fs = require('fs')
const MiniCssExtractPlugin = require('mini-css-extract-plugin')
const webpack = require('webpack')
const webpackConfig = require('@nextcloud/webpack-vue-config')
const { VueLoaderPlugin } = require('vue-loader')
const NodePolyfillPlugin = require('node-polyfill-webpack-plugin')

const buildMode = process.env.NODE_ENV
const isDev = buildMode === 'development'
webpackConfig.devtool = isDev ? 'cheap-source-map' : 'source-map'

webpackConfig.stats = {
	colors: true,
	modules: false,
}

// `@nextcloud/webpack-vue-config` hardcodes `publicPath` to `/apps/<appId>/js/`,
// but an app installed under `custom_apps/` is served from
// `/custom_apps/<appId>/js/`. The wrong path does NOT 404: Nextcloud answers
// 200 with `text/html`, so the browser reports a MIME refusal and a
// `ChunkLoadError` instead of a missing file.
//
// Vue 2 never surfaced this here because the old dependency set emitted no
// async chunks. The Vue 3 set (@nextcloud/dialogs@7, @nextcloud/files,
// @nextcloud/paths, @mdi/js) splits into dozens, and the ENTRY bundle is
// unaffected — so the build looks clean and the app loads; only lazily
// visited routes break.
//
// `publicPath: 'auto'` lets webpack derive the path from the script's own URL
// at runtime, which is correct under BOTH /apps and /custom_apps. It also
// covers every entry point; the previous `__webpack_public_path__`
// assignment lived in `src/main.js` only, so `settings.js` and the
// dashboard-widget entry were never covered.
webpackConfig.output = { ...webpackConfig.output, publicPath: 'auto' }

const appId = 'opencatalogi'
webpackConfig.entry = {
	main: {
		import: path.join(__dirname, 'src', 'main.js'),
		filename: appId + '-main.js',
	},
	adminSettings: {
		import: path.join(__dirname, 'src', 'settings.js'),
		filename: appId + '-settings.js',
	},
	// Every OpenCatalogi Dashboard widget's load() adds only this registrar; the
	// widgets, Vue and the nextcloud-vue code are an async chunk it loads on the
	// first drawn widget (src/dashboardWidgets.js).
	dashboardWidgets: {
		import: path.join(__dirname, 'src', 'dashboardWidgets.js'),
		filename: appId + '-dashboardWidgets.js',
	},
	// The public value-lists page: plain DOM, no framework, so it needs none of the shared chunks.
	valueListsPage: {
		import: path.join(__dirname, 'src', 'valueListsPage.js'),
		filename: appId + '-valueListsPage.js',
	},
}

// Drop the base config's ts-loader rule (it type-checks the entire project
// against `tsconfig.json`'s strict mode, surfacing 351 pre-existing TS
// errors that pre-date this change and gate the build for unrelated reasons)
// AND breaks webpack's module-id stability across split chunks (ADR-004 →
// "Build / bundling — known limitation"). Replace with a babel-loader rule
// that uses @babel/preset-typescript to strip types only — same toolchain
// as the .js files. Type-checking moves to `npx tsc --noEmit` (run separately
// or in CI), where it can fail loud without blocking the bundle.
webpackConfig.module.rules = webpackConfig.module.rules.filter(
	(rule) =>
		!(
			rule
			&& rule.use
			&& ((typeof rule.use === 'string' && rule.use === 'ts-loader')
				|| (Array.isArray(rule.use)
					&& rule.use.some((u) => (u?.loader || u) === 'ts-loader'))
				|| (typeof rule.use === 'object' && rule.use.loader === 'ts-loader'))
		) && !(rule && rule.loader === 'ts-loader'),
)
webpackConfig.module.rules.push({
	test: /\.ts$/,
	exclude: /node_modules/,
	use: { loader: 'babel-loader' },
})
webpackConfig.module.rules.push({
	test: /\.scss$/,
	use: ['style-loader', 'css-loader', 'sass-loader'],
})

// `@nextcloud/vue` reads the build-time `appName` / `appVersion` constants
// to identify the host app in console messages and telemetry. The base config
// sets these defines but our `webpackConfig.plugins` replacement below drops
// them, so we re-add explicitly.
webpackConfig.plugins = [
	new VueLoaderPlugin(),
	// Polyfills node builtins. `@conduction/nextcloud-vue` bundles a FilePicker
	// chunk that imports `path`, which needs a real polyfill, not a `false` stub.
	new NodePolyfillPlugin({ additionalAliases: ['process'] }),
	new webpack.DefinePlugin({ appName: JSON.stringify(appId) }),
	new webpack.DefinePlugin({
		appVersion: JSON.stringify(process.env.npm_package_version),
	}),
]

// Use local source when available (monorepo dev), otherwise fall back to the
// npm package.
//
// ⚠️ `USE_LOCAL_LIB` is opt-OUT across the fleet, and the shared
// `apps-extra/nextcloud-vue` checkout sits on the Vue 2 (`beta.*`) line — so a
// default-on local-lib build silently compiles Vue 2 SOURCES into this Vue 3
// app. The guard below refuses that instead of producing a broken bundle.
const localLib = path.resolve(__dirname, '../nextcloud-vue/src')
const localLibPkg = path.resolve(__dirname, '../nextcloud-vue/package.json')
let useLocalLib = process.env.USE_LOCAL_LIB === 'true' && fs.existsSync(localLib)
if (useLocalLib) {
	// The `localMajor < 2` test this replaces could not see the skew it was
	// written for: nc-vue's Vue 2 line and its Vue 3 line are BOTH major 2. The
	// sibling is 2.0.5 (Vue 2) against a declared ^2.3.0 (Vue 3), so `2 < 2` was
	// false and the Vue 2 checkout was accepted. Compare against the declared
	// RANGE, which is what the skew actually violates.
	//
	// Fail CLOSED: if the check cannot run, the sibling is refused.
	let localVersion = 'unreadable'
	let satisfied = false
	try {
		// eslint-disable-next-line n/no-extraneous-require
		const semver = require('semver')
		const required =
			require('./package.json').dependencies['@conduction/nextcloud-vue']
		localVersion = String(
			JSON.parse(fs.readFileSync(localLibPkg, 'utf8')).version || '',
		)
		satisfied = semver.satisfies(localVersion, required, {
			includePrerelease: true,
		})
	} catch (e) {
		satisfied = false
	}

	if (!satisfied) {
		// eslint-disable-next-line no-console
		console.warn(
			`[opencatalogi] IGNORING sibling @conduction/nextcloud-vue@${localVersion} — `
				+ "it does not satisfy this app's declared range. Building against the npm dist.",
		)
		useLocalLib = false
	}
}

webpackConfig.resolve = webpackConfig.resolve || {}
webpackConfig.resolve.extensions = ['.ts', '.js', '.vue', '.json']
webpackConfig.resolve.alias = {
	...(webpackConfig.resolve.alias || {}),
	'@': path.resolve(__dirname, 'src'),
	...(useLocalLib ? { '@conduction/nextcloud-vue': localLib } : {}),
	// Deduplicate the packages that MUST be single instances. A second copy of
	// vue / pinia / vue-router means a second set of module-local injection
	// symbols, so `inject()` / `useRouter()` silently return the fallback
	// instead of the real thing — no error, just a dead feature.
	vue$: path.resolve(__dirname, 'node_modules/vue'),
	pinia$: path.resolve(__dirname, 'node_modules/pinia'),
}

// The Vue 3 lines of `@nextcloud/vue` (v9) and `@nextcloud/dialogs` (v7) are
// ESM-only: their package.json has NO `main` and NO `module`, only an `exports`
// map. A Vue-2-era DIRECTORY alias —
//     '@nextcloud/vue$': path.resolve('node_modules/@nextcloud/vue')
// — therefore resolves to nothing, because webpack applies an exports map to
// package REQUESTS and never to an already-absolutised path. The previous
// bare-directory `@nextcloud/dialogs` alias had the same defect.
//
// Aliasing to the concrete ESM ENTRY FILE sidesteps exports resolution
// entirely. The exact-match (`$`) form keeps deep imports such as
// `@nextcloud/vue/components/NcButton` going through the exports map.
webpackConfig.resolve.alias['@nextcloud/vue$'] = path.resolve(
	__dirname,
	'node_modules/@nextcloud/vue/dist/index.mjs',
)
webpackConfig.resolve.alias['@nextcloud/dialogs$'] = path.resolve(
	__dirname,
	'node_modules/@nextcloud/dialogs/dist/index.mjs',
)
// dialogs v8 imports its CSS from its entry and dropped ./style.css; a stray
// import of it (e.g. from an older nested library) gets dist/assets/index.css.
webpackConfig.resolve.alias['@nextcloud/dialogs/style.css$'] = path.resolve(
	__dirname,
	'node_modules/@nextcloud/dialogs/dist/assets/index.css',
)

// `@nextcloud/vue@9` hard-depends on `vue-router@^5.1.0` while this app is on
// v4, so npm nests a SECOND copy under node_modules/@nextcloud/vue. Two copies
// of vue-router means two `routerKey` symbols: any nc-vue component calling
// `useRouter()` gets `undefined` rather than this app's router, with no error.
// Pin every request to the app's single copy.
webpackConfig.resolve.alias['vue-router$'] = path.resolve(
	__dirname,
	'node_modules/vue-router/dist/vue-router.mjs',
)

// With `@conduction/nextcloud-vue` aliased to ../nextcloud-vue/src, that source's
// bare imports resolve relative to ITS directory — so Node walks up to
// ../nextcloud-vue/node_modules and finds that checkout's OWN framework copies
// (@nextcloud/vue / floating-vue / vue-router), which then coexist with this
// app's. Put this app's node_modules first so one framework copy wins.
// (Same fix openregister carries; see its webpack.config.js.)
webpackConfig.resolve.modules = [
	path.resolve(__dirname, 'node_modules'),
	...(webpackConfig.resolve.modules || ['node_modules']),
]

// Share Vue + @nextcloud/vue + pinia + icons + @conduction/nextcloud-vue
// across every entry-point so each widget bundle no longer inlines its own
// ~3 MB framework copy. Stable filenames (no contenthash in the JS name)
// mean each widget's `Util::addScript` PHP call can reference the chunk
// directly without a manifest. The shared chunks load once on the page and
// stay cached across navigations between opencatalogi's own pages.
webpackConfig.optimization = {
	...(webpackConfig.optimization || {}),
	splitChunks: {
		...(webpackConfig.optimization?.splitChunks || {}),
		chunks: 'all',
		cacheGroups: {
			default: false,
			defaultVendors: false,
			ncVue: {
				name: appId + '-shared-nc-vue',
				// Matches both node_modules entries AND the monorepo-dev alias
				// `../nextcloud-vue/src/...` which webpack resolves outside
				// node_modules when @conduction/nextcloud-vue is aliased to it.
				test: /[\\/]node_modules[\\/](@nextcloud[\\/]vue|@conduction[\\/]nextcloud-vue)[\\/]|[\\/]nextcloud-vue[\\/]src[\\/]/,
				priority: 30,
				reuseExistingChunk: true,
				enforce: true,
				filename: appId + '-shared-nc-vue.js',
			},
			vendor: {
				name: appId + '-shared-vendor',
				test: /[\\/]node_modules[\\/](vue|pinia|vue-material-design-icons|@vueuse|core-js)[\\/]/,
				priority: 20,
				reuseExistingChunk: true,
				enforce: true,
				filename: appId + '-shared-vendor.js',
			},
		},
	},
}

// css-loader maps off (they doubled the 1.4 MB library stylesheet inside the
// JS) and every cache group above narrowed to initial chunks, so the
// library's lazy chunks stay lazy. See nextcloud-vue docs/tooling/lean-bundles.md.
// nextcloud-vue's stylesheet goes to css/nextcloud-vue.css, which every page
// loading the -shared-nc-vue chunk links (templates/index.php,
// templates/settings/admin.php; the dashboard widgets link it themselves when
// one is drawn, src/dashboardWidgetsApp.js) instead of the
// bundle inserting ~1.1 MB of CSS text: a linked sheet stays parsed between
// page loads. The file is what '@conduction/nextcloud-vue/css/index.css' @imports.
class LibraryStylesheetCopy {
	apply(compiler) {
		compiler.hooks.afterEmit.tap('LibraryStylesheetCopy', () => {
			const entry = require.resolve('@conduction/nextcloud-vue/css/index.css')
			const imported = /@import\s+['"]([^'"]+)['"]/.exec(
				fs.readFileSync(entry, 'utf8'),
			)
			const source = imported
				? path.resolve(path.dirname(entry), imported[1])
				: entry
			fs.mkdirSync(path.join(__dirname, 'css'), { recursive: true })
			fs.copyFileSync(source, path.join(__dirname, 'css', 'nextcloud-vue.css'))
		})
	}
}
webpackConfig.plugins.push(new LibraryStylesheetCopy())

// Component styles go to stylesheets instead of the <style> tags that
// style-loader inserted on every page load (opencatalogi-main plus the shared
// chunk: ~210 KB of css carried as JS strings): a linked sheet stays parsed
// between loads. The initial chunks' sheets land in css/ as
// opencatalogi-main.css, opencatalogi-adminSettings.css and
// opencatalogi-shared-nc-vue.css, which templates/index.php and
// templates/settings/admin.php link after nextcloud-vue; an on-demand chunk's
// sheet (the Dashboard widgets) loads with the chunk. The order notes are
// between independent, scoped component sheets lazy chunks share.
for (const rule of webpackConfig.module.rules) {
	if (Array.isArray(rule.use)) {
		rule.use = rule.use.map((loader) =>
			loader === 'style-loader' || loader?.loader === 'style-loader'
				? MiniCssExtractPlugin.loader
				: loader,
		)
	}
}
webpackConfig.plugins.push(
	new MiniCssExtractPlugin({
		filename: ({ chunk }) =>
			'../css/'
			+ (chunk.name.startsWith(appId + '-')
				? chunk.name
				: appId + '-' + chunk.name)
			+ '.css',
		chunkFilename: appId + '-[name].css?v=[contenthash]',
		ignoreOrder: true,
	}),
)

// The sheets the templates link: a build that would leave a page linking a
// missing file fails here instead.
const LINKED_STYLES = ['main', 'adminSettings', 'shared-nc-vue'].map(
	(name) => '../css/' + appId + '-' + name + '.css',
)
webpackConfig.plugins.push({
	apply(compiler) {
		compiler.hooks.afterEmit.tap('LinkedStylesEmitted', (compilation) => {
			for (const file of LINKED_STYLES) {
				if (!compilation.getAsset(file)) {
					compilation.errors.push(
						new Error(
							file + ' was not emitted, but a page template links it.',
						),
					)
				}
			}
		})
	},
})

module.exports = withLeanBundles(webpackConfig)
