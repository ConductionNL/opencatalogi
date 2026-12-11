const path = require('path')
const fs = require('fs')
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
// covers all SEVEN entry points; the previous `__webpack_public_path__`
// assignment lived in `src/main.js` only, so `settings.js` and the five
// dashboard-widget entries were never covered.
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
	catalogiWidget: {
		import: path.join(__dirname, 'src', 'catalogiWidget.js'),
		filename: appId + '-catalogiWidget.js',
	},
	unpublishedPublicationsWidget: {
		import: path.join(__dirname, 'src', 'unpublishedPublicationsWidget.js'),
		filename: appId + '-unpublishedPublicationsWidget.js',
	},
	unpublishedAttachmentsWidget: {
		import: path.join(__dirname, 'src', 'unpublishedAttachmentsWidget.js'),
		filename: appId + '-unpublishedAttachmentsWidget.js',
	},
	mostViewedPublicationsWidget: {
		import: path.join(__dirname, 'src', 'mostViewedPublicationsWidget.js'),
		filename: appId + '-mostViewedPublicationsWidget.js',
	},
	retentionWidget: {
		import: path.join(__dirname, 'src', 'retentionWidget.js'),
		filename: appId + '-retentionWidget.js',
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

// Fixes to `@conduction/nextcloud-vue` for this release, without updating the
// package: a newer library would bring every change since 2.129.0 along with
// the fix. Each entry swaps one module of the installed `dist/esm` for a file in
// `src/patches/nextcloud-vue/` at the same path, which wraps the original.
// Only imports made from inside the library are swapped, so a patch's own
// import of the original still reaches it. Drop an entry once the library
// carries the fix and the app updates.
const libraryEsm = path.resolve(
	__dirname,
	'node_modules/@conduction/nextcloud-vue/dist/esm',
)
const libraryPatches = {
	// OpenRegister stores a lock's end as `expiration`; the library read `expiresAt`, so expired locks kept their padlock.
	'utils/objectLock.js': 'src/patches/nextcloud-vue/utils/objectLock.js',
	// Header filters for metadata columns (`filterField: "@self[name]"`) and labelled enum options (`enumLabels`).
	'utils/columnFilters.js': 'src/patches/nextcloud-vue/utils/columnFilters.js',
	// Read the Status filter's `_status` / `_statusDate[…]` back from the address; the library skips every `_` key.
	'utils/routeFilters.js': 'src/patches/nextcloud-vue/utils/routeFilters.js',
	// A date range under an enum filter's options (`filterRange`), for the Status filter.
	'components/CnDataTable/CnColumnFilterPopover.vue.js':
		'src/patches/nextcloud-vue/components/CnDataTable/CnColumnFilterPopover.vue',
	// Dim the rows on screen while a sort, page, filter or search fetches new ones; the library shows nothing then.
	'components/CnIndexPage/CnIndexPage.vue.js':
		'src/patches/nextcloud-vue/components/CnIndexPage/CnIndexPage.vue',
	// The icon of a bulk action in the selection bar; the library draws its label only.
	'components/CnActionsBar/CnActionsBar.vue.js':
		'src/patches/nextcloud-vue/components/CnActionsBar/CnActionsBar.js',
}
// The patches wrap the modules of exactly this release. Nothing else would tell
// that one stopped applying (a newer library, a renamed module), so the build
// fails instead: re-check every patch against the library you move to, then
// change this version.
const PATCHED_LIBRARY_VERSION = '2.129.0'
const installedLibraryVersion = JSON.parse(
	fs.readFileSync(
		path.resolve(
			__dirname,
			'node_modules/@conduction/nextcloud-vue/package.json',
		),
		'utf8',
	),
).version
if (installedLibraryVersion !== PATCHED_LIBRARY_VERSION) {
	throw new Error(
		`[opencatalogi] libraryPatches are written for @conduction/nextcloud-vue ${PATCHED_LIBRARY_VERSION}, `
			+ `but ${installedLibraryVersion} is installed. Check each patch in webpack.config.js against it, then update PATCHED_LIBRARY_VERSION.`,
	)
}
const missingPatchTargets = Object.keys(libraryPatches).filter(
	(target) => !fs.existsSync(path.join(libraryEsm, target)),
)
if (missingPatchTargets.length > 0) {
	throw new Error(
		`[opencatalogi] libraryPatches name modules @conduction/nextcloud-vue no longer has: ${missingPatchTargets.join(', ')}`,
	)
}

// The library as webpack sees it: a symlinked node_modules resolves to its real path.
const libraryEsmPaths = [...new Set([libraryEsm, fs.realpathSync(libraryEsm)])]
const swappedPatchTargets = new Set()
const libraryPatchPlugin = new webpack.NormalModuleReplacementPlugin(
	/\.js$/,
	(resource) => {
		const base = libraryEsmPaths.find((esm) => resource.context?.startsWith(esm))
		if (!base) {
			return
		}
		const target = path
			.relative(base, path.resolve(resource.context, resource.request))
			.split(path.sep)
			.join('/')
		if (libraryPatches[target]) {
			resource.request = path.resolve(__dirname, libraryPatches[target])
			swappedPatchTargets.add(target)
		}
	},
)

// After the first build, every patch has to have been swapped in; a later watch
// build only re-reads what changed, so it is not counted.
const libraryPatchCheck = {
	apply(compiler) {
		let checked = false
		compiler.hooks.done.tap('opencatalogi-library-patches', (stats) => {
			if (checked || stats.hasErrors()) {
				return
			}
			checked = true
			const unused = Object.keys(libraryPatches).filter(
				(target) => !swappedPatchTargets.has(target),
			)
			if (unused.length > 0) {
				stats.compilation.errors.push(
					new webpack.WebpackError(
						`[opencatalogi] libraryPatches never applied: ${unused.join(', ')}. The library no longer imports them, or imports them by another path.`,
					),
				)
			}
		})
	},
}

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
	libraryPatchPlugin,
	libraryPatchCheck,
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

// The local source is not the dist the patches replace modules of, so none of
// them would apply: refuse it rather than build without the fixes.
if (useLocalLib && Object.keys(libraryPatches).length > 0) {
	throw new Error(
		'[opencatalogi] USE_LOCAL_LIB cannot take the libraryPatches, which replace modules of the npm dist. '
			+ 'Build without USE_LOCAL_LIB, or move the patches into the library first.',
	)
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
webpackConfig.resolve.alias['@nextcloud/dialogs/style.css$'] = path.resolve(
	__dirname,
	'node_modules/@nextcloud/dialogs/dist/style.css',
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

module.exports = webpackConfig
